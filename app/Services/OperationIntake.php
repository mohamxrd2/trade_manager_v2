<?php

namespace App\Services;

use App\Exceptions\BasketStockException;
use App\Exceptions\BasketValidationException;
use App\Models\Operation;
use App\Models\User;
use App\Support\CurrentAccount;
use App\Support\Permissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Création d'une opération (vente, dépense, apport, retrait) à partir des
 * données reçues : permission (droits ACTUELS de l'utilisateur), validation,
 * rejeu (clé d'idempotence, code provisoire hors ligne), identifiant choisi
 * par le téléphone, puis OperationService::create() dans une transaction.
 *
 * Extrait tel quel de OperationController::store() (étape D2) pour être
 * partagé avec l'envoi par lot POST /api/sync/operations : un seul chemin de
 * création — mêmes règles, mêmes messages, mêmes codes HTTP.
 *
 * Renvoie ['status' => code HTTP, 'body' => corps JSON]. En cas de succès
 * (201 créée, 200 déjà reçue), body['data'] est l'Operation.
 */
class OperationIntake
{
    public const PAYMENT_METHODS = ['especes', 'orange_money', 'moov_money', 'wave', 'mtn_money', 'virement', 'autre'];

    /** Code provisoire d'un ticket hors ligne : « H-<appareil>-0007 » (décision 2). */
    public const OFFLINE_CODE_PATTERN = '/^H-[A-Z0-9]{1,16}-\d{1,8}$/i';

    /** Raisons « à valider » liées au vendeur d'origine (voir resolveAuthor). */
    public const REVIEW_SELLER_SUSPENDED = 'seller_suspended';
    public const REVIEW_SELLER_PERMISSION_REVOKED = 'seller_permission_revoked';

    /**
     * Auteur enregistré (`created_by_user_id`) d'une opération reçue par la
     * synchro, et raison « à valider » éventuelle.
     *
     * Une opération faite hors ligne peut être envoyée plus tard par un AUTRE
     * utilisateur du même compte (appareil déconnecté, session expirée, puis
     * reconnexion d'un collègue). Le vendeur d'origine est TOUJOURS gardé s'il
     * appartient au même compte — c'est lui qui a encaissé (sa caisse du jour,
     * ses ventes) —, même s'il a été suspendu ou a perdu la permission
     * depuis. Ses permissions au moment de la vente ne sont pas connues du
     * serveur : dans ces deux cas l'opération est acceptée et marquée « à
     * valider » (vendeur suspendu / permission retirée), pour que le
     * propriétaire décide. Auteur inconnu ou d'un autre compte : l'utilisateur
     * du jeton. L'expéditeur, lui, doit toujours avoir le droit (vérifié avant).
     *
     * @return array{0: ?string, 1: ?string} [auteur, raison « à valider »]
     */
    private static function resolveAuthor(?string $authorId, ?string $requiredPermission): array
    {
        $actorId = CurrentAccount::actorId();
        if ($authorId === null || $authorId === $actorId || ! Str::isUuid($authorId)) {
            return [$actorId, null];
        }

        $author = User::find($authorId);
        if (! $author || $author->accountId() !== CurrentAccount::id()) {
            return [$actorId, null];
        }
        if ($author->isMember() && $author->status === 'suspended') {
            return [$author->id, self::REVIEW_SELLER_SUSPENDED];
        }
        if ($requiredPermission && $author->cannot($requiredPermission)) {
            return [$author->id, self::REVIEW_SELLER_PERMISSION_REVOKED];
        }

        return [$author->id, null];
    }

    /**
     * @param  array<string, mixed>  $input  corps de la requête
     * @param  string|null  $authorId  synchro hors ligne seulement : l'utilisateur
     *   qui a réellement fait l'opération sur le téléphone (voir resolveAuthor)
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function handle(array $input, ?string $idempotencyKey, ?string $authorId = null): array
    {
        try {
            $type = $input['type'] ?? null;
            $offline = filter_var($input['offline'] ?? null, FILTER_VALIDATE_BOOLEAN);

            // Une permission par type d'opération — jamais de création
            // "générique" : un caissier sans expenses.create ne peut pas
            // enregistrer une dépense même s'il sait créer une vente.
            $requiredPermission = match ($type) {
                'sale' => Permissions::SALES_CREATE,
                'expense' => Permissions::EXPENSES_CREATE,
                'apport', 'retrait' => Permissions::DEPOSITS_MANAGE,
                default => null,
            };
            if ($requiredPermission && Auth::user()->cannot($requiredPermission)) {
                return self::result([
                    'success' => false,
                    'message' => 'Non autorisé',
                ], 403);
            }

            $validator = Validator::make($input, [
                'type' => 'required|in:sale,expense,apport,retrait',
                'payment_method' => [
                    $type === 'sale' || $type === 'apport' || $type === 'retrait' ? 'required' : 'nullable',
                    'in:' . implode(',', self::PAYMENT_METHODS),
                ],
                'occurred_at' => 'nullable|date',
                'client_id' => 'nullable|string|exists:clients,id,user_id,' . CurrentAccount::id(),
                'note' => 'nullable|string|max:2000',
                'amount_received' => 'nullable|numeric|min:0',
                'lines' => 'required|array|min:1|max:100',
                // Hors ligne, l'article ou la variation ont pu être supprimés depuis
                // la vente : la ligne est gardée en instantané (OperationService).
                'lines.*.article_id' => $type !== 'sale' ? 'prohibited' : ($offline ? 'required|uuid' : 'required|string|exists:articles,id'),
                'lines.*.variation_id' => $offline ? 'nullable|uuid' : 'nullable|string|exists:variations,id',
                'lines.*.quantity' => $type === 'sale' ? 'required|integer|min:1' : 'prohibited',
                'lines.*.unit_price' => $type === 'sale' ? 'required|numeric|min:0' : 'prohibited',
                'lines.*.amount' => $type === 'sale' ? 'prohibited' : 'required|numeric|gt:0',
                'lines.*.name' => $type === 'expense' ? 'required|string|max:255' : 'nullable|string|max:255',
                'lines.*.funding_source' => $type === 'apport' ? 'required|in:apport_personnel,collaborateur,pret,autre' : 'prohibited',
                'lines.*.collaborator_id' => 'nullable|string|exists:collaborators,id,user_id,' . CurrentAccount::id(),
                'lines.*.note' => 'nullable|string|max:2000',
                // Téléphone (étape D1) — jamais envoyés par le web.
                'id' => 'nullable|uuid',
                'offline' => 'nullable|boolean',
                'offline_code' => [
                    $type === 'sale' && $offline ? 'required' : 'nullable',
                    'string',
                    'max:40',
                    'regex:' . self::OFFLINE_CODE_PATTERN,
                ],
            ]);

            if ($validator->fails()) {
                return self::result([
                    'success' => false,
                    'message' => 'Erreur de validation',
                    'errors' => $validator->errors(),
                ], 422);
            }

            if ($type === 'apport') {
                foreach ($input['lines'] as $i => $line) {
                    if (($line['funding_source'] ?? null) === 'collaborateur' && empty($line['collaborator_id'])) {
                        return self::result([
                            'success' => false,
                            'message' => "collaborator_id est obligatoire quand funding_source=collaborateur (ligne " . ($i + 1) . ')',
                        ], 422);
                    }
                }
            }

            if (!$idempotencyKey) {
                return self::result([
                    'success' => false,
                    'message' => "L'en-tête Idempotency-Key est obligatoire",
                ], 422);
            }

            if (!Str::isUuid($idempotencyKey)) {
                return self::result([
                    'success' => false,
                    'message' => 'En-tête Idempotency-Key invalide (UUID attendu)',
                ], 422);
            }

            self::rollbackAnyOpenTransaction();

            $existing = self::findByIdempotencyKey($idempotencyKey);
            if ($existing) {
                return self::alreadyReceived($existing);
            }

            $offlineCode = $input['offline_code'] ?? null;
            $operationId = $input['id'] ?? null;

            // Même ticket hors ligne renvoyé sous une autre clé : c'est la même vente.
            if ($existing = self::findByOfflineCode($offlineCode)) {
                return self::alreadyReceived($existing);
            }

            // Identifiant choisi par le téléphone déjà pris (ce compte ou un autre) :
            // jamais d'écrasement, jamais de fuite de l'opération d'un autre compte.
            if ($operationId !== null && Operation::withTrashed()->whereKey($operationId)->exists()) {
                return self::idTaken($idempotencyKey, $offlineCode);
            }

            $lines = array_map(function ($line) use ($type) {
                if ($type === 'apport') {
                    $line['collaborator_id'] = ($line['funding_source'] ?? null) === 'collaborateur'
                        ? ($line['collaborator_id'] ?? null)
                        : null;
                } elseif ($type === 'retrait') {
                    $line['name'] = $line['name'] ?? 'Retrait';
                } elseif ($type !== 'sale' && empty($line['name'])) {
                    $line['name'] = $type === 'apport' ? 'Apport de fonds' : ($line['name'] ?? '');
                }

                return $line;
            }, $input['lines']);

            try {
                [$createdBy, $sellerReview] = self::resolveAuthor($authorId, $requiredPermission);
                $operation = DB::transaction(function () use ($input, $type, $lines, $idempotencyKey, $offline, $offlineCode, $operationId, $createdBy, $sellerReview) {
                    return OperationService::create([
                        'user_id' => CurrentAccount::id(),
                        'created_by_user_id' => $createdBy,
                        'type' => $type,
                        'payment_method' => $input['payment_method'] ?? null,
                        'occurred_at' => $input['occurred_at'] ?? null,
                        'client_id' => $input['client_id'] ?? null,
                        'note' => $input['note'] ?? null,
                        'amount_received' => $input['amount_received'] ?? null,
                        'idempotency_key' => $idempotencyKey,
                        'id' => $operationId,
                        'offline' => $offline,
                        'offline_code' => $offlineCode,
                        'review_reasons' => $sellerReview ? [$sellerReview] : [],
                        'lines' => $lines,
                    ]);
                });

                return self::result([
                    'success' => true,
                    'message' => 'Opération enregistrée avec succès',
                    'data' => self::present($operation),
                ], 201);
            } catch (\Illuminate\Database\QueryException $e) {
                // Deux envois simultanés de la même opération : l'un gagne, l'autre
                // renvoie le résultat du premier.
                self::rollbackAnyOpenTransaction();

                // Quelle que soit la contrainte touchée en premier (identifiant,
                // clé ou code provisoire), si le même envoi a gagné : c'est lui.
                if ($existing = self::findByIdempotencyKey($idempotencyKey)) {
                    return self::alreadyReceived($existing);
                }
                if (self::isUniqueViolationOn($e, 'offline_code') && ($existing = self::findByOfflineCode($offlineCode))) {
                    return self::alreadyReceived($existing);
                }
                if ($operationId !== null && Operation::withTrashed()->whereKey($operationId)->exists()) {
                    return self::idTaken($idempotencyKey, $offlineCode);
                }

                throw $e;
            }
        } catch (BasketStockException $e) {
            return self::result([
                'success' => false,
                'message' => 'Stock insuffisant',
                'lines' => $e->lines,
            ], 422);
        } catch (BasketValidationException $e) {
            return self::result([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            Log::error("Erreur lors de la création de l'opération", [
                'exception_class' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            return self::result([
                'success' => false,
                'message' => "Erreur lors de la création de l'opération",
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Opération chargée pour une réponse (ticket de caisse) : lignes, client,
     * auteur. Utilisé aussi par OperationController::show()/restore().
     */
    public static function present(Operation $operation): Operation
    {
        $operation->load([
            'transactions' => function ($q) {
                $q->orderBy('created_at');
            },
            'transactions.article',
            'transactions.variation',
            'client',
            'createdBy',
        ]);

        $operation->transactions->each(function ($transaction) {
            $transaction->article?->makeHidden('user');
            $transaction->variation?->makeHidden('article');
        });

        // "Caissier : {nom}" sur le ticket de caisse — voir le commentaire de
        // l'accesseur sur le modèle pour pourquoi ce n'est pas dans $appends.
        $operation->append(['author_name', 'created_by']);
        $operation->makeHidden(['createdBy', 'user']);

        return $operation;
    }

    /**
     * Même garde que TransactionController::rollbackAnyOpenTransaction() —
     * voir ce commentaire pour le contexte (état de transaction hérité
     * d'une connexion réutilisée).
     */
    private static function rollbackAnyOpenTransaction(): void
    {
        // Jamais au milieu d'une transaction ouverte par l'appelant (Laravel) :
        // ce ROLLBACK brut l'annulerait à son insu.
        if (DB::transactionLevel() > 0) {
            return;
        }

        try {
            DB::statement('ROLLBACK');
        } catch (\Throwable $e) {
            // Best-effort.
        }
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function result(array $body, int $status): array
    {
        return ['status' => $status, 'body' => $body];
    }

    private static function findByIdempotencyKey(string $idempotencyKey): ?Operation
    {
        return Operation::where('user_id', CurrentAccount::id())
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    private static function findByOfflineCode(?string $offlineCode): ?Operation
    {
        if ($offlineCode === null) {
            return null;
        }

        return Operation::withTrashed()
            ->where('user_id', CurrentAccount::id())
            ->where('offline_code', $offlineCode)
            ->first();
    }

    private static function isUniqueViolationOn(\Illuminate\Database\QueryException $e, string $needle): bool
    {
        return in_array((string) $e->getCode(), ['23505', '23000'], true)
            && str_contains($e->getMessage(), $needle);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function alreadyReceived(Operation $operation): array
    {
        return self::result([
            'success' => true,
            'message' => 'Opération déjà enregistrée',
            'data' => self::present($operation),
        ], 200);
    }

    /**
     * Identifiant déjà pris : si c'est le MÊME envoi (même clé ou même ticket),
     * arrivé entre-temps par une requête parallèle, c'est un rejeu ; sinon,
     * conflit (409).
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function idTaken(string $idempotencyKey, ?string $offlineCode): array
    {
        if ($existing = self::findByIdempotencyKey($idempotencyKey) ?? self::findByOfflineCode($offlineCode)) {
            return self::alreadyReceived($existing);
        }

        return self::idConflict();
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function idConflict(): array
    {
        return self::result([
            'success' => false,
            'code' => 'OPERATION_ID_CONFLICT',
            'message' => 'Cet identifiant est déjà utilisé par une autre opération',
        ], 409);
    }
}
