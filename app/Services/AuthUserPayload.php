<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use App\Models\UserSetting;
use App\Support\Permissions;

/**
 * Représentation UNIQUE de l'utilisateur connecté, partagée par la connexion
 * web (POST /api/login, GET /api/user, inscription, mot de passe oublié) et
 * par la connexion de l'app mobile (POST /api/auth/token) — déplacée telle
 * quelle depuis AuthController.
 */
class AuthUserPayload
{
    /**
     * Champs financiers GLOBAUX du compte masqués dans GET /api/user pour
     * un membre sans wallet.view_balance — voir user() plus bas.
     */
    private const HIDDEN_FINANCIAL_FIELDS = [
        'balance',
        'total_sale',
        'total_expense',
        'calculated_wallet',
        'wallet',
        'total_deposit',
        'total_withdrawal',
        'company_share',
    ];

    /**
     * Représentation UNIQUE de l'utilisateur connecté — renvoyée par
     * GET /api/user ET par POST /api/login. Avant, la connexion renvoyait
     * le modèle brut : sans permissions ni my_day (le front affichait le
     * tableau de bord du gérant à un caissier jusqu'au rechargement) et AVEC
     * les champs financiers globaux qu'un caissier ne doit jamais recevoir.
     */
    public static function for(User $user): array
    {
        // Charger l'entreprise/les paramètres DU COMPTE — un membre n'a pas
        // sa propre entreprise ni ses propres paramètres, il utilise ceux du
        // propriétaire (voir User::accountId()).
        $accountId = $user->accountId();
        $user->setRelation('company', Company::where('user_id', $accountId)->first());
        $user->setRelation('settings', UserSetting::where('user_id', $accountId)->first());

        $payload = $user->toArray();

        // Totaux du COMPTE (articles, stock, ventes, solde…) : les accesseurs
        // de User se calculent sur SES propres lignes (user_id = son id) —
        // pour un membre, ce serait toujours 0 (valeur du stock à 0 pour le
        // gestionnaire de stock, solde à 0 pour le gérant). On reprend ceux
        // du propriétaire ; les champs financiers restent masqués plus bas
        // pour qui n'a pas wallet.view_balance.
        if ($user->isMember()) {
            $account = User::find($accountId);
            if ($account) {
                $account->setRelation('settings', $user->settings);
                foreach ($account->getAppends() as $field) {
                    $payload[$field] = $account->{$field};
                }
            }
        }

        $payload['is_owner'] = $user->isOwner();
        $payload['permissions'] = Permissions::effectivePermissions($user);

        // Un membre sans wallet.view_balance (ex. caissier) ne doit jamais
        // voir la position financière GLOBALE du compte — à la place, SA
        // caisse du jour (chantier "Équipe" étape 2 — voir myDay()). Le
        // propriétaire et tout membre ayant la permission (manager,
        // comptable) gardent les champs financiers globaux inchangés et
        // n'ont pas besoin de my_day (toujours null pour eux).
        if (! Permissions::userHas($user, Permissions::WALLET_VIEW_BALANCE)) {
            foreach (self::HIDDEN_FINANCIAL_FIELDS as $field) {
                unset($payload[$field]);
            }
            $payload['my_day'] = self::myDay($user);
        } else {
            $payload['my_day'] = null;
        }

        return $payload;
    }

    /**
     * "Caisse du jour" d'UN membre — ses propres ventes d'aujourd'hui
     * (heure d'Abidjan), remplace les champs financiers globaux masqués
     * ci-dessus pour qui n'a pas wallet.view_balance.
     */
    private static function myDay(User $user): array
    {
        $timezone = 'Africa/Abidjan';
        $start = \Illuminate\Support\Carbon::now($timezone)->startOfDay();
        $end = \Illuminate\Support\Carbon::now($timezone)->endOfDay();

        $query = fn () => \App\Models\Operation::where('user_id', $user->accountId())
            ->where('created_by_user_id', $user->id)
            ->where('type', 'sale')
            ->whereBetween('occurred_at', [$start, $end]);

        $salesCount = $query()->count();
        $total = (float) $query()->sum('total_amount');

        $byPaymentMethod = $query()
            ->selectRaw("COALESCE(payment_method, 'non_precise') as payment_method, SUM(total_amount) as amount, COUNT(*) as count")
            ->groupBy('payment_method')
            ->get()
            ->map(fn ($row) => [
                'payment_method' => $row->payment_method,
                'amount' => round((float) $row->amount, 2),
                'count' => (int) $row->count,
            ])
            ->values();

        $lastSales = $query()
            ->orderByDesc('occurred_at')
            ->limit(5)
            ->get(['id', 'code', 'total_amount', 'payment_method', 'occurred_at'])
            ->map(fn ($operation) => [
                'id' => $operation->id,
                'code' => $operation->code,
                'total_amount' => (float) $operation->total_amount,
                'payment_method' => $operation->payment_method,
                'occurred_at' => $operation->occurred_at,
            ])
            ->values();

        // Ses dépenses du jour (payées depuis sa caisse) → solde du jour =
        // ce qu'il a encaissé − ce qu'il a dépensé. Jamais le solde global.
        $expenses = \App\Models\Operation::where('user_id', $user->accountId())
            ->where('created_by_user_id', $user->id)
            ->where('type', 'expense')
            ->whereBetween('occurred_at', [$start, $end]);
        $expensesTotal = (float) (clone $expenses)->sum('total_amount');

        return [
            'sales_count' => $salesCount,
            'total' => round($total, 2),
            'expenses_count' => (clone $expenses)->count(),
            'expenses_total' => round($expensesTotal, 2),
            'balance' => round($total - $expensesTotal, 2),
            'by_payment_method' => $byPaymentMethod,
            'last_sales' => $lastSales,
        ];
    }
}
