<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Operation;
use App\Services\ClientIntake;
use App\Services\OperationIntake;
use App\Services\StockSnapshot;
use App\Services\SyncChangesService;
use App\Support\Permissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Synchronisation de l'app mobile (étape D2, décisions 1 à 5 et 7).
 */
class SyncController extends Controller
{
    public const MAX_ITEMS = 100;

    /**
     * POST /api/sync/operations — envoi par lot de ce qui a été fait hors ligne
     * (ventes, dépenses, apports/retraits, créations de clients), dans l'ordre
     * de création sur le téléphone.
     *
     * Chaque élément est traité seul, dans sa propre transaction, par le même
     * chemin que les routes unitaires (OperationIntake / ClientIntake) : une
     * ligne refusée n'annule pas les autres, et le lot entier peut être rejoué
     * sans doublon (clé d'idempotence de chaque élément).
     *
     * Résultat ligne par ligne : created | duplicate | pending_review | rejected
     * (avec la raison). Réponse 200 dès que l'enveloppe est valide.
     */
    public function operations(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'items' => 'required|array|min:1|max:' . self::MAX_ITEMS,
            'items.*.kind' => 'required|in:operation,client',
            'items.*.idempotency_key' => 'required|uuid',
            'items.*.data' => 'required|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur de validation',
                'errors' => $validator->errors(),
            ], 422);
        }

        $results = [];
        foreach (array_values($request->input('items')) as $index => $item) {
            $results[] = ['index' => $index, 'kind' => $item['kind'], 'idempotency_key' => $item['idempotency_key']]
                + $this->processItem($item);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'results' => $results,
                'summary' => collect($results)->countBy('status')->all(),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function processItem(array $item): array
    {
        try {
            if ($item['kind'] === 'client') {
                $result = ClientIntake::handle($item['data'], $item['idempotency_key']);
            } else {
                // Tout ce qui passe par la synchro a été fait hors ligne.
                // `author_id` : qui a fait l'opération sur le téléphone (gardé
                // s'il est du même compte, voir OperationIntake::resolveAuthor).
                $data = $item['data'];
                $authorId = is_string($data['author_id'] ?? null) ? $data['author_id'] : null;
                unset($data['author_id']);
                $result = OperationIntake::handle(['offline' => true] + $data, $item['idempotency_key'], $authorId);
            }
        } catch (\Throwable $e) {
            // Ne doit pas arriver (les Intake rendent déjà une réponse 500) ;
            // jamais de 500 pour le lot : la ligne est refusée, les autres passent.
            Log::error('Synchro : élément en erreur', ['kind' => $item['kind'], 'message' => $e->getMessage()]);
            $result = ['status' => 500, 'body' => []];
        } finally {
            // Aucune transaction ne doit survivre à un élément.
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        return $this->describe($result);
    }

    /**
     * @param  array{status: int, body: array<string, mixed>}  $result
     * @return array<string, mixed>
     */
    private function describe(array $result): array
    {
        $status = $result['status'];
        $body = $result['body'];
        $model = $body['data'] ?? null;

        if ($status === 201 || $status === 200) {
            $line = ['status' => $status === 200 ? 'duplicate' : 'created'];

            if ($model instanceof Operation) {
                if ($status === 201 && $model->review_status === Operation::REVIEW_PENDING) {
                    $line['status'] = 'pending_review';
                }

                return $line + [
                    'id' => $model->id,
                    'code' => $model->code,
                    'offline_code' => $model->offline_code,
                    'occurred_at' => $model->occurred_at?->toIso8601ZuluString(),
                    'review_status' => $model->review_status,
                    'review_reason' => $model->review_reason,
                    'price_mismatch' => (bool) $model->price_mismatch,
                    'stock_conflict' => (bool) $model->stock_conflict,
                ];
            }

            if ($model instanceof Client) {
                return $line + ['id' => $model->id];
            }
        }

        $reason = match (true) {
            $status === 403 => 'forbidden',
            $status === 409 => 'id_conflict',
            $status === 422 => 'validation',
            default => 'server_error',
        };

        return array_filter([
            'status' => 'rejected',
            'reason' => $reason,
            'message' => $status >= 500 ? 'Erreur du serveur — renvoyer plus tard' : ($body['message'] ?? null),
            'errors' => $status === 422 ? ($body['errors'] ?? null) : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * GET /api/sync/changes?cursor=…&limit=… — tout ce qui a changé depuis le
     * dernier passage (voir SyncChangesService pour le curseur). Sans curseur :
     * synchro complète (reset: true). Le téléphone redemande tant que
     * has_more est vrai, puis garde next_cursor pour la prochaine fois.
     */
    public function changes(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'cursor' => 'nullable|string|max:2000',
            'limit' => 'nullable|integer|min:1|max:' . SyncChangesService::MAX_LIMIT,
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Erreur de validation', 'errors' => $validator->errors()], 422);
        }

        try {
            $page = SyncChangesService::page(
                Auth::user(),
                $request->query('cursor'),
                (int) $request->query('limit', SyncChangesService::DEFAULT_LIMIT),
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'code' => 'INVALID_CURSOR',
                'message' => 'Curseur de synchronisation invalide : recommencer sans curseur',
            ], 422);
        }

        return response()->json(['success' => true, 'data' => $page]);
    }

    /**
     * GET /api/sync/stock — stock restant de tous les articles simples et de
     * toutes les variations non archivées du compte, sans le reste des
     * fiches : pour remettre la base locale à niveau. Même permission que la
     * liste des articles (stock.view).
     */
    public function stock(): JsonResponse
    {
        if (Auth::user()->cannot(Permissions::STOCK_VIEW)) {
            return response()->json(['success' => false, 'message' => 'Non autorisé'], 403);
        }

        $accountId = Auth::user()->accountId();
        $asOf = Carbon::now('UTC')->toIso8601ZuluString();

        return response()->json([
            'success' => true,
            'data' => [
                'as_of' => $asOf,
                'items' => array_merge(
                    StockSnapshot::forArticles(null, $accountId),
                    StockSnapshot::forVariations(null, $accountId),
                ),
            ],
        ]);
    }
}
