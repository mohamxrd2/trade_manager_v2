<?php

namespace App\Services;

use App\Models\Client;
use App\Support\CurrentAccount;
use App\Support\Permissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Création d'un client à partir des données reçues — extrait tel quel de
 * ClientController::store() (étape D2), partagé avec l'envoi par lot
 * POST /api/sync/operations : mêmes règles, mêmes messages, mêmes codes HTTP.
 *
 * Renvoie ['status' => code HTTP, 'body' => corps JSON] ; en cas de succès
 * (201 créé, 200 déjà reçu), body['data'] est le Client.
 */
class ClientIntake
{
    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function handle(array $input, ?string $idempotencyKey): array
    {
        if (Auth::user()->cannot(Permissions::CLIENTS_MANAGE)) {
            return self::result(['success' => false, 'message' => 'Non autorisé'], 403);
        }

        try {
            $validator = Validator::make($input, [
                'name' => 'required|string|max:255',
                'email' => 'nullable|email|max:255',
                'phone' => 'nullable|string|max:50',
                'payment_method' => 'nullable|in:cash,credit_card,bank_transfer,cheque,mobile_money,other',
                'billing_address' => 'nullable|string|max:1000',
                'shipping_address' => 'nullable|string|max:1000',
                'notes' => 'nullable|string|max:2000',
                // Téléphone (étape D1) — jamais envoyé par le web.
                'id' => 'nullable|uuid',
            ], [
                'name.required' => 'Le nom du client est obligatoire',
                'name.max' => 'Le nom ne peut pas dépasser 255 caractères',
                'email.email' => 'L\'adresse email n\'est pas valide',
                'payment_method.in' => 'La méthode de paiement n\'est pas valide',
            ]);

            if ($validator->fails()) {
                return self::result([
                    'success' => false,
                    'message' => 'Erreur de validation',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Création depuis le téléphone (étape D1) : clé d'idempotence facultative
            // (le web n'en envoie pas) — le même envoi rejoué rend le même client.
            if ($idempotencyKey !== null && !Str::isUuid($idempotencyKey)) {
                return self::result([
                    'success' => false,
                    'message' => 'En-tête Idempotency-Key invalide (UUID attendu)',
                ], 422);
            }

            $findReplay = fn () => $idempotencyKey === null ? null : Client::where('user_id', CurrentAccount::id())
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            $alreadyReceived = fn (Client $existing) => self::result([
                'success' => true,
                'message' => 'Client déjà enregistré',
                'data' => $existing,
            ], 200);
            $clientId = $input['id'] ?? null;
            $idConflict = fn () => self::result([
                'success' => false,
                'code' => 'CLIENT_ID_CONFLICT',
                'message' => 'Cet identifiant est déjà utilisé par un autre client',
            ], 409);

            if ($existing = $findReplay()) {
                return $alreadyReceived($existing);
            }
            if ($clientId !== null && Client::whereKey($clientId)->exists()) {
                // Même envoi arrivé entre-temps par une requête parallèle : rejeu.
                return ($existing = $findReplay()) ? $alreadyReceived($existing) : $idConflict();
            }

            $client = new Client([
                'user_id' => CurrentAccount::id(),
                'name' => $input['name'] ?? null,
                'email' => $input['email'] ?? null,
                'phone' => $input['phone'] ?? null,
                'payment_method' => $input['payment_method'] ?? 'cash',
                'billing_address' => $input['billing_address'] ?? null,
                'shipping_address' => $input['shipping_address'] ?? null,
                'notes' => $input['notes'] ?? null,
            ]);
            if ($idempotencyKey !== null) {
                $client->idempotency_key = $idempotencyKey;
            }
            if ($clientId !== null) {
                $client->id = $clientId;
            }

            try {
                $client->save();
            } catch (\Illuminate\Database\QueryException $e) {
                // Deux envois simultanés : l'un gagne, l'autre rend son résultat.
                if ($existing = $findReplay()) {
                    return $alreadyReceived($existing);
                }
                if ($clientId !== null && Client::whereKey($clientId)->exists()) {
                    return $idConflict();
                }
                throw $e;
            }

            return self::result([
                'success' => true,
                'message' => 'Client créé avec succès',
                'data' => $client
            ], 201);
        } catch (\Exception $e) {
            return self::result([
                'success' => false,
                'message' => 'Erreur lors de la création du client',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function result(array $body, int $status): array
    {
        return ['status' => $status, 'body' => $body];
    }
}
