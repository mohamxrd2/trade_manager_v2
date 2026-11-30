<?php

namespace App\Services;

use App\Http\Controllers\API\CompanyController;
use App\Http\Controllers\API\ReceiptSettingController;
use App\Http\Controllers\API\TeamController;
use App\Http\Controllers\API\UserSettingController;
use App\Models\Article;
use App\Models\Client;
use App\Models\User;
use App\Models\Variation;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/sync/changes (étape D4) — tout ce qui a changé pour le compte
 * depuis le dernier passage du téléphone, page par page.
 *
 * Curseur (opaque pour le téléphone, base64url d'un JSON) :
 * - une « passe » lit chaque section dans l'ordre (articles, variations,
 *   clients, suppressions, stock), triée par (date de modification, id) ;
 *   la position (t, id) est gardée dans le curseur : deux modifications dans
 *   la même seconde sont départagées par l'identifiant, rien n'est sauté ;
 * - la borne haute `until` est figée au début de la passe : ce qui change
 *   pendant qu'on pagine est relu à la passe suivante ;
 * - la passe suivante repart de `until − 10 s` (bornes incluses) : une
 *   modification écrite juste avant `until` mais validée après (transaction
 *   en cours) n'est jamais perdue. Les doublons possibles sont sans effet
 *   (le téléphone remplace l'élément par sa version la plus récente).
 *
 * Synchro complète (`reset: true`, le téléphone vide ses tables puis
 * applique) : premier passage, curseur de plus de 90 jours (suppressions
 * purgées), ou sections visibles changées (permission gagnée ou perdue).
 *
 * Permissions : mêmes règles que les routes web — articles, variations et
 * stock avec stock.view ; clients avec clients.view ; entreprise, ticket et
 * réglages pour tout membre ; équipe avec team.manage. Les représentations
 * sont celles des routes web (mêmes champs).
 */
class SyncChangesService
{
    public const VERSION = 1;
    public const DEFAULT_LIMIT = 200;
    public const MAX_LIMIT = 500;
    public const LAG_SECONDS = 10;
    public const RETENTION_DAYS = 90;

    private const STAGES = ['articles', 'variations', 'clients', 'deleted', 'stock'];

    /** @return array<string, mixed> */
    public static function page(User $user, ?string $cursorToken, int $limit): array
    {
        $accountId = $user->accountId();
        $scopes = self::scopesFor($user);
        $fingerprint = implode(',', $scopes);
        $cursor = $cursorToken === null ? null : self::decode($cursorToken);

        $reset = $cursor === null
            || $cursor['s'] !== $fingerprint
            || ($cursor['since'] !== null && Carbon::parse($cursor['since'])->lessThan(Carbon::now('UTC')->subDays(self::RETENTION_DAYS)));

        if ($reset) {
            $cursor = ['v' => self::VERSION, 's' => $fingerprint, 'since' => null, 'until' => null, 'stage' => null, 't' => null, 'id' => null, 'full' => true];
        }

        $startOfPass = $cursor['until'] === null;
        if ($startOfPass) {
            $cursor['until'] = Carbon::now('UTC')->format('Y-m-d H:i:s.u');
            $cursor['stage'] = self::STAGES[0];
            $cursor['t'] = null;
            $cursor['id'] = null;
        }

        $full = (bool) ($cursor['full'] ?? false);
        $stages = array_values(array_filter(self::STAGES, fn ($stage) => in_array($stage, $scopes, true)
            // Synchro complète : l'état actuel suffit (pas de suppressions ni de relecture du stock).
            && !($full && in_array($stage, ['deleted', 'stock'], true))));

        $data = array_fill_keys(['articles', 'variations', 'clients', 'deleted', 'stock'], []);
        $budget = $limit;
        $position = array_search($cursor['stage'], $stages, true);
        $position = $position === false ? 0 : $position;

        while ($position < count($stages) && $budget > 0) {
            $stage = $stages[$position];
            [$items, $last, $exhausted] = self::readStage($stage, $user, $accountId, $cursor, $budget);
            $data[$stage] = array_merge($data[$stage], $items['items']);
            $budget -= $items['consumed'];

            if ($exhausted) {
                $position++;
                $cursor['t'] = null;
                $cursor['id'] = null;
            } else {
                [$cursor['t'], $cursor['id']] = $last;
            }
        }

        $hasMore = $position < count($stages);
        if ($hasMore) {
            $cursor['stage'] = $stages[$position];
            $next = $cursor;
        } else {
            // Passe terminée : la suivante repart de until − 10 s.
            $next = [
                'v' => self::VERSION,
                's' => $fingerprint,
                'since' => Carbon::parse($cursor['until'])->subSeconds(self::LAG_SECONDS)->format('Y-m-d H:i:s.u'),
                'until' => null, 'stage' => null, 't' => null, 'id' => null, 'full' => false,
            ];
        }

        $response = [
            'reset' => $reset,
            'scopes' => $scopes,
            // null : section non visible avec ces permissions (≠ liste vide : rien de changé).
            'articles' => in_array('articles', $scopes, true) ? $data['articles'] : null,
            'variations' => in_array('variations', $scopes, true) ? $data['variations'] : null,
            'clients' => in_array('clients', $scopes, true) ? $data['clients'] : null,
            'deleted' => $data['deleted'],
            'stock' => in_array('stock', $scopes, true) ? $data['stock'] : null,
            'has_more' => $hasMore,
            'next_cursor' => self::encode($next),
            'server_time' => Carbon::now('UTC')->toIso8601ZuluString(),
        ];

        // Petits ensembles sans date fiable (ex. une permission personnalisée
        // retirée ne laisse pas de trace) : renvoyés en entier au début de
        // chaque passe.
        if ($startOfPass) {
            $response += self::accountSnapshot($user, $scopes);
        }

        return $response;
    }

    /** Sections visibles pour cet utilisateur (même règle que les routes web). */
    public static function scopesFor(User $user): array
    {
        $scopes = [];
        if ($user->can(Permissions::STOCK_VIEW)) {
            array_push($scopes, 'articles', 'variations', 'stock');
            // Prix d'achat visibles dans les variations : gagner ou perdre
            // stock.costs change ce que contiennent les fiches déjà reçues →
            // synchro complète (le téléphone les remplace toutes).
            if ($user->can(Permissions::STOCK_COSTS)) {
                $scopes[] = 'costs';
            }
        }
        if ($user->can(Permissions::CLIENTS_VIEW)) {
            $scopes[] = 'clients';
        }
        $scopes[] = 'deleted';
        $scopes[] = 'settings';
        if ($user->can(Permissions::TEAM_MANAGE)) {
            $scopes[] = 'members';
        }

        return $scopes;
    }

    /**
     * Une section, à partir de la position du curseur.
     *
     * @return array{0: array{items: list<mixed>, consumed: int}, 1: array{0: string, 1: string|int}|null, 2: bool}
     */
    private static function readStage(string $stage, User $user, string $accountId, array $cursor, int $budget): array
    {
        $query = match ($stage) {
            'articles' => Article::query()->where('user_id', $accountId)
                ->withSum(['transactions' => fn ($q) => $q->where('type', 'sale')], 'quantity')
                ->with('user.settings'),
            'variations' => Variation::query()
                ->whereIn('article_id', Article::query()->select('id')->where('user_id', $accountId))
                ->withSum('transactions', 'quantity')
                ->with('article.user.settings'),
            'clients' => Client::query()->where('user_id', $accountId),
            'deleted' => DB::table('sync_tombstones')->where('account_id', $accountId)
                ->whereIn('entity_type', self::visibleTombstoneTypes($user)),
            'stock' => DB::table('transactions')->where('user_id', $accountId)->where('type', 'sale')
                ->select('id', 'article_id', 'variable_id', 'updated_at'),
        };

        $column = $stage === 'deleted' ? 'deleted_at' : 'updated_at';
        $table = $query instanceof Builder ? $query->getModel()->getTable() : ($stage === 'deleted' ? 'sync_tombstones' : 'transactions');
        $qualified = "{$table}.{$column}";

        if ($cursor['since'] !== null) {
            $query->where($qualified, '>=', $cursor['since']);
        }
        $query->where($qualified, '<=', $cursor['until']);
        if ($cursor['t'] !== null) {
            $query->where(fn ($q) => $q->where($qualified, '>', $cursor['t'])
                ->orWhere(fn ($q) => $q->where($qualified, '=', $cursor['t'])->where("{$table}.id", '>', $cursor['id'])));
        }

        $rows = $query->orderBy($qualified)->orderBy("{$table}.id")->limit($budget + 1)->get();
        $exhausted = $rows->count() <= $budget;
        $rows = $rows->take($budget);
        $lastRow = $rows->last();
        $last = $lastRow ? [self::raw($lastRow, $column), $lastRow->id] : null;

        $items = match ($stage) {
            'articles' => $rows->each->makeHidden('user')->values()->all(),
            'variations' => $rows->each->makeHidden('article')->values()->all(),
            'clients' => $rows->values()->all(),
            'deleted' => $rows->map(fn ($r) => [
                'type' => $r->entity_type,
                'id' => $r->entity_id,
                'parent_id' => $r->parent_id,
                'deleted_at' => Carbon::parse($r->deleted_at, 'UTC')->format('Y-m-d\TH:i:s.u\Z'),
            ])->values()->all(),
            'stock' => self::stockFor($rows, $accountId),
        };

        return [['items' => $items, 'consumed' => $rows->count()], $last, $exhausted];
    }

    /** Types de suppressions visibles (mêmes permissions que les sections). */
    private static function visibleTombstoneTypes(User $user): array
    {
        $types = [];
        if ($user->can(Permissions::STOCK_VIEW)) {
            array_push($types, 'article', 'variation');
        }
        if ($user->can(Permissions::CLIENTS_VIEW)) {
            $types[] = 'client';
        }
        if ($user->can(Permissions::TEAM_MANAGE)) {
            $types[] = 'member';
        }

        return $types;
    }

    /**
     * Stock actuel des articles simples et des variations touchés par les
     * lignes de vente relues (créées, supprimées ou restaurées).
     *
     * @return list<array{article_id: string, variation_id: ?string, remaining_quantity: int}>
     */
    private static function stockFor($rows, string $accountId): array
    {
        $variationIds = $rows->pluck('variable_id')->filter()->unique()->values();
        $articleIds = $rows->whereNull('variable_id')->pluck('article_id')->filter()->unique()->values();

        return array_merge(
            StockSnapshot::forArticles($articleIds->all(), $accountId),
            StockSnapshot::forVariations($variationIds->all(), $accountId),
        );
    }

    /** Valeur brute de la colonne (chaîne telle qu'en base), pour le curseur. */
    private static function raw(mixed $row, string $column): string
    {
        return $row instanceof \Illuminate\Database\Eloquent\Model
            ? (string) $row->getRawOriginal($column)
            : (string) $row->{$column};
    }

    /**
     * Ce qui est renvoyé en entier au début de chaque passe : l'utilisateur
     * (rôle, permissions effectives), l'entreprise, le ticket, les réglages,
     * les moyens de paiement et, pour qui gère l'équipe, les membres — dans la
     * représentation des routes web correspondantes.
     *
     * @return array<string, mixed>
     */
    private static function accountSnapshot(User $user, array $scopes): array
    {
        $dataOf = fn ($response) => $response->getData(true)['data'] ?? null;

        $snapshot = [
            'me' => AuthUserPayload::for($user),
            'company' => $dataOf(app(CompanyController::class)->show()),
            'receipt_settings' => $dataOf(app(ReceiptSettingController::class)->index()),
            'user_settings' => $dataOf(app(UserSettingController::class)->index()),
            'payment_methods' => OperationIntake::PAYMENT_METHODS,
        ];

        if (in_array('members', $scopes, true)) {
            $snapshot['members'] = $dataOf(app(TeamController::class)->index());
        }

        return $snapshot;
    }

    private static function encode(array $cursor): string
    {
        return rtrim(strtr(base64_encode(json_encode($cursor)), '+/', '-_'), '=');
    }

    /** @throws \InvalidArgumentException */
    private static function decode(string $token): array
    {
        $json = base64_decode(strtr($token, '-_', '+/'), true);
        $cursor = $json === false ? null : json_decode($json, true);

        $valid = is_array($cursor)
            && ($cursor['v'] ?? null) === self::VERSION
            && is_string($cursor['s'] ?? null)
            && (($cursor['since'] ?? null) === null || self::isTimestamp($cursor['since']))
            && (($cursor['until'] ?? null) === null || self::isTimestamp($cursor['until']))
            && (($cursor['stage'] ?? null) === null || in_array($cursor['stage'], self::STAGES, true))
            && (($cursor['t'] ?? null) === null || self::isTimestamp($cursor['t']))
            && (($cursor['id'] ?? null) === null || is_string($cursor['id']) || is_int($cursor['id']));

        if (!$valid) {
            throw new \InvalidArgumentException('Curseur invalide');
        }

        return $cursor + ['full' => false];
    }

    private static function isTimestamp(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/', $value) === 1;
    }
}
