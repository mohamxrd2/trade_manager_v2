<?php

namespace App\Services;

use App\Exceptions\BasketStockException;
use App\Exceptions\BasketValidationException;
use App\Models\Article;
use App\Models\Operation;
use App\Models\Transaction;
use App\Models\Variation;
use Illuminate\Support\Carbon;

/**
 * Étape 2 du chantier "paniers multi-articles" : seul point d'entrée pour
 * créer une Operation (panier) avec ses lignes (Transaction), que ce soit
 * depuis POST /api/operations (panier multi-articles), l'ancien
 * POST /api/transactions (une ligne), ou le paiement d'une facture (une
 * ligne par article facturé) — aucune des trois n'a sa propre copie de la
 * logique de verrouillage/stock/calcul de total ci-dessous.
 *
 * N'est PAS responsable de la détection de rejeu d'idempotence : chaque
 * appelant connaît sa propre convention (table/clé, code HTTP de rejeu) et
 * vérifie l'existence d'une opération AVANT d'appeler create(). create()
 * se contente de stocker l'idempotency_key fournie sur l'Operation créée.
 */
class OperationService
{
    /** Hors ligne : tolérance sur une date « dans le futur » (horloge du téléphone en avance). */
    public const FUTURE_TOLERANCE_MINUTES = 5;

    /** Hors ligne : au-delà, l'opération est « à valider » (décision 4), jamais rejetée. */
    public const MAX_OFFLINE_DAYS = 7;

    /**
     * @param array{
     *   user_id: string,
     *   created_by_user_id?: ?string,
     *   type: string,
     *   payment_method?: ?string,
     *   occurred_at?: mixed,
     *   client_id?: ?string,
     *   invoice_id?: ?string,
     *   note?: ?string,
     *   amount_received?: mixed,
     *   idempotency_key?: ?string,
     *   id?: ?string,
     *   offline?: bool,
     *   offline_code?: ?string,
     *   review_reasons?: array<int, string>,
     *   lines: array<int, array<string, mixed>>,
     * } $data
     *
     * `id` : identifiant UUID choisi par le téléphone (sinon généré).
     * `offline` : opération enregistrée hors ligne puis synchronisée (étape D1) —
     * date bornée (« à valider » au-delà de 7 jours ou dans le futur), prix du
     * téléphone gardé avec l'écart catalogue signalé, stock insuffisant accepté
     * (option C) et signalé. Sans `offline`, comportement inchangé (web).
     *
     * @throws BasketValidationException|BasketStockException
     */
    public static function create(array $data): Operation
    {
        $userId = $data['user_id'];
        $type = $data['type'];
        $lines = $data['lines'] ?? [];

        if (empty($lines)) {
            throw new BasketValidationException('Au moins une ligne est requise.');
        }

        if (count($lines) > 100) {
            throw new BasketValidationException('100 lignes maximum par opération.');
        }

        $occurredAt = isset($data['occurred_at']) && $data['occurred_at'] !== null
            ? self::parseOccurredAt($data['occurred_at'])
            : Carbon::now(OperationCodeGenerator::TIMEZONE);

        $offline = !empty($data['offline']);
        $offlineAttributes = [];
        $reviewReasons = [];
        if ($offline) {
            [$occurredAt, $offlineAttributes, $reviewReasons] = self::boundOfflineDate($occurredAt);
            $offlineAttributes['offline_code'] = $data['offline_code'] ?? null;
            // Raisons venues de l'appelant (ex. vendeur suspendu depuis la vente).
            $reviewReasons = array_merge($reviewReasons, $data['review_reasons'] ?? []);
        }

        // payment_method obligatoire pour une vente : imposé par le VALIDATEUR
        // de POST /api/operations (le panier multi-articles), pas ici — le
        // service reste appelable par l'ancien POST /api/transactions, qui
        // n'a jamais exigé de moyen de paiement pour une vente simple et doit
        // continuer de fonctionner à l'identique.
        $normalizedLines = $type === 'sale'
            ? self::normalizeSaleLines($lines, $userId, $offline)
            : self::normalizeFlatLines($lines);

        $shortfalls = [];
        if ($type === 'sale') {
            // Hors ligne (option C) : la vente a déjà eu lieu — on verrouille
            // et on mesure le manque, sans refuser.
            $shortfalls = self::lockAndVerifyStock($normalizedLines, allowShortfall: $offline);
        }

        if ($offline && $type === 'sale') {
            $offlineAttributes['stock_conflict'] = $shortfalls !== [];
            $offlineAttributes['price_mismatch'] = collect($normalizedLines)->contains(fn ($l) => $l['price_differs']);
            foreach ($normalizedLines as $line) {
                if ($line['snapshot_reason'] !== null) {
                    $reviewReasons[] = $line['snapshot_reason'];
                }
            }
        }

        if ($reviewReasons !== []) {
            $offlineAttributes['review_status'] = Operation::REVIEW_PENDING;
            $offlineAttributes['review_reason'] = implode(',', array_values(array_unique($reviewReasons)));
        }

        $totalAmount = round(array_sum(array_column($normalizedLines, 'amount')), 2);

        [$amountReceived, $changeGiven] = self::resolveCashAmounts(
            $type,
            $data['payment_method'] ?? null,
            $data['amount_received'] ?? null,
            $totalAmount
        );

        $operation = new Operation([
            'user_id' => $userId,
            // Auteur réel (propriétaire ou membre) : par défaut l'utilisateur
            // connecté. Sans ce défaut, POST /api/transactions (vente,
            // dépense, apport/retrait) créait des opérations SANS auteur —
            // invisibles dans « Mes ventes » et le solde du jour d'un caissier.
            'created_by_user_id' => $data['created_by_user_id'] ?? \App\Support\CurrentAccount::actorId(),
            'type' => $type,
            'code' => OperationCodeGenerator::next($userId, $type, $occurredAt),
            'payment_method' => $data['payment_method'] ?? null,
            'total_amount' => $totalAmount,
            'amount_received' => $amountReceived,
            'change_given' => $changeGiven,
            'client_id' => $data['client_id'] ?? null,
            'invoice_id' => $data['invoice_id'] ?? null,
            'note' => $data['note'] ?? null,
            'occurred_at' => $occurredAt,
            'idempotency_key' => $data['idempotency_key'] ?? null,
            ...$offlineAttributes,
        ]);
        if (!empty($data['id'])) {
            // HasUuids ne génère un identifiant que s'il est vide.
            $operation->id = $data['id'];
        }
        $operation->save();

        $createdTransactions = collect();
        $touchedArticleIds = [];
        $touchedVariationIds = [];

        foreach ($normalizedLines as $line) {
            // Colonnes hors ligne écrites seulement pour une vente hors ligne :
            // une ligne créée par le web reste exactement la même qu'avant.
            $offlineLine = $offline && $type === 'sale'
                ? [
                    'catalog_price' => $line['catalog_price'],
                    'stock_shortfall' => $shortfalls[$line['index']]['missing'] ?? null,
                    'original_article_id' => $line['original_article_id'],
                    'original_variation_id' => $line['original_variation_id'],
                ]
                : [];

            $transaction = new Transaction([
                'user_id' => $userId,
                'operation_id' => $operation->id,
                'article_id' => $line['article_id'] ?? null,
                'variable_id' => $line['variation_id'] ?? null,
                'invoice_id' => $data['invoice_id'] ?? null,
                'name' => $line['name'],
                'quantity' => $line['quantity'] ?? null,
                'amount' => $line['amount'],
                'sale_price' => $line['unit_price'] ?? null,
                'type' => $type,
                'funding_source' => $line['funding_source'] ?? null,
                'collaborator_id' => $line['collaborator_id'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
                'note' => $line['note'] ?? ($data['note'] ?? null),
                // Seul l'ancien POST /api/transactions (toujours une seule
                // ligne) fournit ceci — reproduit SA PROPRE détection de
                // rejeu (transactions.idempotency_key), gardée inchangée
                // pour compatibilité. Un panier multi-lignes ne doit JAMAIS
                // le faire : la même clé sur plusieurs lignes violerait la
                // contrainte unique (user_id, idempotency_key) dès la 2e.
                'idempotency_key' => $line['idempotency_key'] ?? null,
                ...$offlineLine,
            ]);
            if ($offline) {
                // Vente hors ligne : la ligne est datée du jour RÉEL de la vente
                // (Portefeuille et analyses datent les lignes par created_at),
                // pas du jour de la synchro. updated_at reste la réception :
                // GET /api/sync/changes la voit bien comme un changement.
                $transaction->created_at = $occurredAt;
            }
            $transaction->save();

            $createdTransactions->push($transaction);

            if (!empty($line['article_id'])) {
                $touchedArticleIds[$line['article_id']] = true;
            }
            if (!empty($line['variation_id'])) {
                $touchedVariationIds[$line['variation_id']] = true;
            }
        }

        self::resyncStockAndNotify(array_keys($touchedArticleIds), array_keys($touchedVariationIds));

        if ($shortfalls !== []) {
            NotificationService::notifyStockConflict($operation, array_values($shortfalls));
        }

        if ($operation->review_status === Operation::REVIEW_PENDING) {
            NotificationService::notifyReviewPending($operation);
        }

        return $operation->setRelation('transactions', $createdTransactions);
    }

    /**
     * Supprime (soft delete) l'opération ET toutes ses lignes, puis
     * resynchronise les articles variables concernés. Le stock remonte
     * automatiquement : remaining_quantity est un SUM() sur les transactions
     * non supprimées, jamais un compteur stocké à remettre à jour à la main.
     */
    public static function delete(Operation $operation): void
    {
        $transactions = Transaction::where('operation_id', $operation->id)->get();

        $variationIds = $transactions->pluck('variable_id')->filter()->unique()->values()->all();

        foreach ($transactions as $transaction) {
            $transaction->delete();
        }

        $operation->delete();

        self::resyncVariableArticles($variationIds);
    }

    /**
     * Restaure l'opération ET toutes ses lignes (miroir exact de delete()).
     */
    public static function restore(Operation $operation): void
    {
        $transactions = Transaction::onlyTrashed()->where('operation_id', $operation->id)->get();

        $variationIds = $transactions->pluck('variable_id')->filter()->unique()->values()->all();

        foreach ($transactions as $transaction) {
            $transaction->restore();
        }

        $operation->restore();

        self::resyncVariableArticles($variationIds);
    }

    private static function resyncVariableArticles(array $variationIds): void
    {
        if (empty($variationIds)) {
            return;
        }

        $articleIds = Variation::withTrashed()
            ->whereIn('id', $variationIds)
            ->pluck('article_id')
            ->unique();

        foreach ($articleIds as $articleId) {
            $article = Article::find($articleId);
            if ($article) {
                ArticleStockService::syncVariableTotals($article);
            }
        }
    }

    private static function parseOccurredAt(mixed $value): Carbon
    {
        return $value instanceof \DateTimeInterface
            ? Carbon::instance($value)
            : Carbon::parse((string) $value, OperationCodeGenerator::TIMEZONE);
    }

    /**
     * Date réelle d'une opération hors ligne, bornée à sa réception :
     * - dans le futur (au-delà de quelques minutes) : horloge du téléphone en
     *   avance — ramenée à la date de réception, la date reçue est gardée dans
     *   client_occurred_at, opération « à valider » ;
     * - plus de 7 jours avant : date gardée, opération « à valider ».
     * Jamais rejetée (décision 4).
     *
     * @return array{0: Carbon, 1: array<string, mixed>, 2: list<string>} date retenue, attributs, raisons « à valider »
     */
    private static function boundOfflineDate(Carbon $occurredAt): array
    {
        $receivedAt = Carbon::now(OperationCodeGenerator::TIMEZONE);

        if ($occurredAt->greaterThan($receivedAt->copy()->addMinutes(self::FUTURE_TOLERANCE_MINUTES))) {
            return [$receivedAt, ['client_occurred_at' => $occurredAt], [Operation::REVIEW_REASON_FUTURE_DATE]];
        }

        if ($occurredAt->lessThan($receivedAt->copy()->subDays(self::MAX_OFFLINE_DAYS))) {
            return [$occurredAt, [], [Operation::REVIEW_REASON_TOO_OLD]];
        }

        return [$occurredAt, [], []];
    }

    /**
     * Lignes non liées au stock (dépense/apport/retrait) : pas de fusion, pas
     * de verrouillage — chaque ligne devient une Transaction telle quelle.
     */
    private static function normalizeFlatLines(array $lines): array
    {
        $normalized = [];

        foreach (array_values($lines) as $i => $line) {
            $amount = (float) ($line['amount'] ?? 0);
            if ($amount <= 0) {
                throw new BasketValidationException(sprintf('Montant invalide (ligne %d).', $i + 1));
            }

            $normalized[] = [
                'index' => $i,
                'article_id' => null,
                'variation_id' => null,
                'quantity' => null,
                'unit_price' => null,
                'amount' => round($amount, 2),
                'name' => (string) ($line['name'] ?? ''),
                'funding_source' => $line['funding_source'] ?? null,
                'collaborator_id' => $line['collaborator_id'] ?? null,
                'note' => $line['note'] ?? null,
                'idempotency_key' => $line['idempotency_key'] ?? null,
            ];
        }

        return $normalized;
    }

    /**
     * Lignes de vente : vérifie que chaque article/variation existe et
     * appartient au compte, qu'un article variable a bien une variation
     * (et un article simple n'en a pas), PUIS fusionne les lignes qui
     * partagent le même (article_id, variation_id) — quantités additionnées,
     * prix unitaire recalculé comme une MOYENNE PONDÉRÉE du montant total
     * (amount = somme exacte des lignes d'origine, jamais recalculée depuis
     * le prix moyen arrondi) : un panier scanné deux fois le même article au
     * même prix se fusionne proprement, et même deux prix négociés
     * différents sur le même article ne perdent pas un centime au total —
     * seul le prix unitaire affiché sur la ligne fusionnée devient une
     * moyenne, jamais le total facturé.
     */
    private static function normalizeSaleLines(array $lines, string $userId, bool $offline = false): array
    {
        $articleIds = collect($lines)->pluck('article_id')->filter()->unique()->values();
        $articles = Article::where('user_id', $userId)->whereIn('id', $articleIds)->get()->keyBy('id');

        $variationIds = collect($lines)->pluck('variation_id')->filter()->unique()->values();
        // Hors ligne, une variation archivée depuis reste vendable : la vente a
        // déjà eu lieu (un article supprimé, lui, n'existe plus — refusé).
        $variations = $variationIds->isEmpty()
            ? collect()
            : Variation::query()->when($offline, fn ($q) => $q->withTrashed())
                ->whereIn('id', $variationIds)->get()->keyBy('id');

        $groups = [];

        foreach (array_values($lines) as $i => $line) {
            $articleId = $line['article_id'] ?? null;
            $variationId = $line['variation_id'] ?? null;
            $quantity = (int) ($line['quantity'] ?? 0);
            $unitPrice = (float) ($line['unit_price'] ?? 0);

            if (!$articleId) {
                throw new BasketValidationException(sprintf('article_id est obligatoire pour une vente (ligne %d).', $i + 1));
            }

            $article = $articles->get($articleId);
            if (!$article && $offline) {
                // Vente encaissée hors ligne, article supprimé depuis : jamais perdue.
                $groups['snapshot|' . $i] = self::snapshotLine($line, $i, $quantity, $unitPrice, Operation::REVIEW_REASON_ARTICLE_DELETED, $articleId, $variationId);
                continue;
            }
            if (!$article) {
                throw new BasketValidationException(sprintf("Article introuvable ou n'appartenant pas à ce compte (ligne %d).", $i + 1));
            }

            if ($quantity < 1) {
                throw new BasketValidationException(sprintf('Quantité invalide pour %s (ligne %d).', $article->name, $i + 1));
            }

            $variation = null;
            if ($article->type === 'variable') {
                if (!$variationId) {
                    throw new BasketValidationException(sprintf('Variation obligatoire pour l\'article variable "%s" (ligne %d).', $article->name, $i + 1));
                }
                $variation = $variations->get($variationId);
                if (!$variation && $offline) {
                    // Variation supprimée définitivement depuis la vente (une variation
                    // archivée, elle, existe encore et reste vendue normalement).
                    $groups['snapshot|' . $i] = self::snapshotLine($line, $i, $quantity, $unitPrice, Operation::REVIEW_REASON_VARIATION_DELETED, $articleId, $variationId);
                    continue;
                }
                if (!$variation || $variation->article_id !== $article->id) {
                    throw new BasketValidationException(sprintf('Variation introuvable ou n\'appartenant pas à "%s" (ligne %d).', $article->name, $i + 1));
                }
            } elseif ($variationId) {
                throw new BasketValidationException(sprintf('L\'article "%s" est simple : pas de variation_id (ligne %d).', $article->name, $i + 1));
            }

            $key = $articleId . '|' . ($variationId ?? '');
            // Un appelant qui connaît déjà le montant exact d'une ligne (ex:
            // le paiement d'une facture, où total_line peut différer de
            // quantity*unit_price à cause d'une remise ligne) le fournit
            // directement ; sinon, calculé normalement.
            $amount = isset($line['amount']) ? round((float) $line['amount'], 2) : round($quantity * $unitPrice, 2);
            // Un appelant (ex: l'ancien POST /api/transactions, qui doit
            // continuer à afficher "Vente de N X Y") peut fournir SON PROPRE
            // nom de ligne — sinon, nom par défaut du panier multi-articles.
            $name = $line['name'] ?? ($variation ? "{$article->name} · {$variation->name}" : $article->name);

            // Prix catalogue au moment de la synchro (décision 5) : celui de la
            // variation pour un article variable, sinon celui de l'article.
            $catalogPrice = $variation
                ? ($variation->price !== null ? round((float) $variation->price, 2) : null)
                : round((float) $article->sale_price, 2);
            $priceDiffers = $catalogPrice !== null && abs($unitPrice - $catalogPrice) >= 0.005;

            if (isset($groups[$key])) {
                $groups[$key]['quantity'] += $quantity;
                $groups[$key]['amount'] = round($groups[$key]['amount'] + $amount, 2);
                $groups[$key]['merged_count']++;
                $groups[$key]['price_differs'] = $groups[$key]['price_differs'] || $priceDiffers;
            } else {
                $groups[$key] = [
                    'index' => $i,
                    'article_id' => $articleId,
                    'variation_id' => $variationId,
                    'quantity' => $quantity,
                    'amount' => $amount,
                    'name' => $name,
                    // Conservé TEL QUEL dans le cas usuel (une seule ligne
                    // pour ce couple article/variation) — seule une VRAIE
                    // fusion recalcule une moyenne pondérée ci-dessous, pour
                    // ne jamais altérer le prix unitaire d'une ligne isolée
                    // (ex: sale_price affiché d'une facture avec remise).
                    'unit_price' => $unitPrice,
                    'merged_count' => 1,
                    'idempotency_key' => $line['idempotency_key'] ?? null,
                    'catalog_price' => $catalogPrice,
                    'price_differs' => $priceDiffers,
                    'snapshot_reason' => null,
                    'original_article_id' => null,
                    'original_variation_id' => null,
                ];
            }
        }

        foreach ($groups as &$group) {
            if ($group['merged_count'] > 1) {
                $group['unit_price'] = $group['quantity'] > 0 ? round($group['amount'] / $group['quantity'], 2) : 0.0;
            }
            unset($group['merged_count']);
        }
        unset($group);

        return array_values($groups);
    }

    /**
     * Ligne « instantané » d'une vente hors ligne dont l'article ou la variation
     * ont été supprimés avant la synchro : nom et prix envoyés par le téléphone,
     * article_id et variation_id NULL (aucun mouvement de stock), identifiants
     * d'origine gardés à part. Jamais fusionnée avec une autre ligne.
     */
    private static function snapshotLine(array $line, int $i, int $quantity, float $unitPrice, string $reason, ?string $articleId, ?string $variationId): array
    {
        if ($quantity < 1) {
            throw new BasketValidationException(sprintf('Quantité invalide (ligne %d).', $i + 1));
        }

        $name = trim((string) ($line['name'] ?? ''));

        return [
            'index' => $i,
            'article_id' => null,
            'variation_id' => null,
            'quantity' => $quantity,
            'amount' => round($quantity * $unitPrice, 2),
            'name' => $name !== '' ? $name : 'Article supprimé',
            'unit_price' => $unitPrice,
            'merged_count' => 1,
            'idempotency_key' => null,
            'catalog_price' => null,
            'price_differs' => false,
            'snapshot_reason' => $reason,
            'original_article_id' => $articleId,
            'original_variation_id' => $variationId,
        ];
    }

    /**
     * Verrouille (lockForUpdate) toutes les variations puis tous les
     * articles simples concernés, chaque ensemble TRIÉ PAR ID — ordre
     * déterministe identique quel que soit l'ordre des lignes du panier,
     * condition nécessaire pour que deux paniers concurrents touchant les
     * mêmes articles ne puissent jamais s'attendre en cercle (deadlock).
     * Puis vérifie, APRÈS verrouillage, que le stock restant de chaque
     * cible couvre la quantité totale demandée (déjà sommée par
     * normalizeSaleLines() pour deux lignes sur la même variation).
     *
     * Hors ligne ($allowShortfall) : ne refuse pas, renvoie le manque par
     * ligne (indexé par `index`), avec `missing` = quantité demandée − stock.
     *
     * @return array<int, array{index: int, name: string, available: int, requested: int, missing: int, article_id: ?string}>
     *
     * @throws BasketStockException
     */
    private static function lockAndVerifyStock(array $normalizedLines, bool $allowShortfall = false): array
    {
        $variationLines = array_values(array_filter($normalizedLines, fn ($l) => !empty($l['variation_id'])));
        $simpleLines = array_values(array_filter($normalizedLines, fn ($l) => empty($l['variation_id']) && !empty($l['article_id'])));

        $variationIds = collect($variationLines)->pluck('variation_id')->unique()->sort()->values();
        $lockedVariations = $variationIds->isEmpty()
            ? collect()
            : Variation::withTrashed()->whereIn('id', $variationIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $articleIds = collect($simpleLines)->pluck('article_id')->unique()->sort()->values();
        $lockedArticles = $articleIds->isEmpty()
            ? collect()
            : Article::whereIn('id', $articleIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $errors = [];

        foreach ($variationLines as $line) {
            $variation = $lockedVariations->get($line['variation_id']);
            $sold = (int) Transaction::where('variable_id', $line['variation_id'])->where('type', 'sale')->sum('quantity');
            $available = (int) $variation->quantity - $sold;

            if ($line['quantity'] > $available) {
                $errors[$line['index']] = [
                    'index' => $line['index'],
                    'name' => $line['name'],
                    'available' => $available,
                    'requested' => $line['quantity'],
                    'missing' => $line['quantity'] - max(0, $available),
                    'article_id' => $line['article_id'] ?? null,
                ];
            }
        }

        foreach ($simpleLines as $line) {
            $article = $lockedArticles->get($line['article_id']);
            $sold = (int) Transaction::where('article_id', $line['article_id'])->where('type', 'sale')->sum('quantity');
            $available = (int) $article->quantity - $sold;

            if ($line['quantity'] > $available) {
                $errors[$line['index']] = [
                    'index' => $line['index'],
                    'name' => $line['name'],
                    'available' => $available,
                    'requested' => $line['quantity'],
                    'missing' => $line['quantity'] - max(0, $available),
                    'article_id' => $line['article_id'] ?? null,
                ];
            }
        }

        if (!empty($errors) && !$allowShortfall) {
            // Format de la réponse 422 inchangé pour le web.
            throw new BasketStockException(array_map(
                fn ($e) => array_intersect_key($e, array_flip(['index', 'name', 'available', 'requested'])),
                array_values($errors)
            ));
        }

        return $errors;
    }

    /**
     * Espèces sans amount_received -> payé au montant exact (change_given=0).
     * Espèces avec amount_received -> doit couvrir le total, monnaie
     * calculée SERVEUR (jamais confiée au client). Tout autre moyen de
     * paiement, ou tout type != sale : les deux colonnes restent NULL.
     *
     * @return array{0: ?float, 1: ?float}
     */
    private static function resolveCashAmounts(string $type, ?string $paymentMethod, mixed $amountReceivedInput, float $total): array
    {
        if ($type !== 'sale' || $paymentMethod !== 'especes') {
            return [null, null];
        }

        if ($amountReceivedInput === null) {
            return [$total, 0.0];
        }

        $received = round((float) $amountReceivedInput, 2);

        if ($received < $total) {
            throw new BasketValidationException("Montant reçu ({$received}) inférieur au total ({$total}).");
        }

        return [$received, round($received - $total, 2)];
    }

    private static function resyncStockAndNotify(array $articleIds, array $variationIds): void
    {
        foreach ($variationIds as $variationId) {
            $variation = Variation::find($variationId);
            if (!$variation) {
                continue;
            }

            $variation->load('article');
            if ($variation->article) {
                ArticleStockService::syncVariableTotals($variation->article);
            }

            $variation->refresh();
            $variation->load('article.user.settings');
            $variation->loadSum(['transactions' => function ($q) {
                $q->where('type', 'sale');
            }], 'quantity');

            NotificationService::checkLowStockVariation($variation);
        }

        foreach ($articleIds as $articleId) {
            $article = Article::find($articleId);
            if (!$article || $article->type !== 'simple') {
                continue;
            }

            $article->load('user.settings');
            $article->loadSum(['transactions' => function ($q) {
                $q->where('type', 'sale');
            }], 'quantity');

            NotificationService::checkLowStock($article);
        }
    }
}
