<?php

use App\Http\Controllers\API\AnalyticsController;
use App\Http\Controllers\API\ArticleController;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\BarcodeController;
use App\Http\Controllers\API\ClientController;
use App\Http\Controllers\API\CollaboratorController;
use App\Http\Controllers\API\CompanyController;
use App\Http\Controllers\API\HealthController;
use App\Http\Controllers\API\InvoiceController;
use App\Http\Controllers\API\MeController;
use App\Http\Controllers\API\MobileTokenController;
use App\Http\Controllers\API\NotificationController;
use App\Http\Controllers\API\OnboardingController;
use App\Http\Controllers\API\OperationController;
use App\Http\Controllers\API\PasswordResetController;
use App\Http\Controllers\API\SocialAuthController;
use App\Http\Controllers\API\TeamController;
use App\Http\Controllers\API\TransactionController;
use App\Http\Controllers\API\UserProfileController;
use App\Http\Controllers\API\UserSettingController;
use App\Http\Controllers\API\ReceiptSettingController;
use App\Http\Controllers\API\VariationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Identifiants : toutes les ressources utilisent des UUID. Un {id}, {article}
// ou {client} qui n'est pas un UUID ne correspond à AUCUNE route → 404 propre,
// avant toute requête SQL (sinon PostgreSQL rejette la valeur : erreur 500).
// Contrainte globale : s'applique aussi aux routes ajoutées plus tard ici.
// Non concernés : {provider}, {code} (code-barres), {kind}, {ownerId} ("me").
Route::pattern('id', '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}');
Route::pattern('article', '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}');
Route::pattern('client', '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}');

// Public routes (no authentication required)
// Note: La route /sanctum/csrf-cookie est gérée automatiquement par Sanctum

// Core Web Vitals des vrais utilisateurs (sendBeacon depuis le front).
Route::post('/web-vitals', [\App\Http\Controllers\API\WebVitalsController::class, 'store'])->middleware('throttle:60,1');

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:6,1');
Route::post('/register/verify', [AuthController::class, 'verifyRegistration'])->middleware('throttle:10,1');
Route::post('/register/resend-code', [AuthController::class, 'resendRegistrationCode'])->middleware('throttle:3,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:8,1');
// App mobile : connexion par jeton (un jeton par appareil) — voir MobileTokenController.
// Limite par IP plus large que /login (réseaux mobiles : beaucoup d'utilisateurs
// derrière une même IP) ; la limite de 5 échecs par identifiant + IP s'applique en plus.
Route::post('/auth/token', [MobileTokenController::class, 'issue'])->middleware('throttle:30,1')->name('auth.token');
// App mobile : connexion avec Google (ID token de google_sign_in), mêmes règles.
Route::post('/auth/token/google', [MobileTokenController::class, 'google'])->middleware('throttle:30,1')->name('auth.token.google');
// App mobile : connexion avec Facebook (jeton classique ou « Limited Login » d'iOS), mêmes règles.
Route::post('/auth/token/facebook', [MobileTokenController::class, 'facebook'])->middleware('throttle:30,1')->name('auth.token.facebook');
// Mot de passe oublié — limites par e-mail et par IP dans le contrôleur.
Route::post('/password/forgot', [PasswordResetController::class, 'forgot'])->middleware('throttle:10,1');
Route::post('/password/verify', [PasswordResetController::class, 'verify'])->middleware('throttle:10,1');
Route::post('/password/reset', [PasswordResetController::class, 'reset'])->middleware('throttle:10,1');

// Health check route - Pour vérifier que le serveur est actif
// Sans session (le pilote de session est en base) : ne touche jamais la base.
Route::get('/health', [HealthController::class, 'check'])
    ->withoutMiddleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class]);
Route::get('/health/db', [HealthController::class, 'database'])->middleware('throttle:30,1');

// Debug routes (test-db, test-cors) - Uniquement disponibles hors production
// pour éviter d'exposer des informations internes (driver DB, config CORS, etc.)
if (!app()->environment('production')) {
    Route::get('/test-db', [HealthController::class, 'testDb']);
    Route::get('/test-cors', [HealthController::class, 'testCors']);
    Route::post('/test-cors', [HealthController::class, 'testCorsPost']);
}

// Social authentication routes
Route::get('/auth/{provider}/redirect', [SocialAuthController::class, 'redirectToProvider']);
Route::get('/auth/{provider}/callback', [SocialAuthController::class, 'handleProviderCallback']);
// Utilisée quand la redirect URI du provider pointe vers le frontend, qui nous relaie le code
Route::post('/auth/{provider}/exchange', [SocialAuthController::class, 'exchangeCode']);

// Protected routes (authentication required)
Route::middleware(['auth:sanctum', 'active_member', 'must_change_password', 'account.guard'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // App mobile : jeton de CET appareil (renouvellement, déconnexion) et mes appareils.
    Route::post('/auth/token/refresh', [MobileTokenController::class, 'refresh'])->name('auth.token.refresh');

    // Synchronisation de l'app mobile (étape D2) — permise même à une app trop
    // ancienne (décision 7, EnsureMinimumAppVersion).
    Route::post('/sync/operations', [\App\Http\Controllers\API\SyncController::class, 'operations'])
        ->middleware('throttle:60,1')
        ->name('sync.operations');
    // Étape D4 : changements depuis le dernier passage, et stock complet.
    Route::get('/sync/changes', [\App\Http\Controllers\API\SyncController::class, 'changes'])
        ->middleware('throttle:120,1')
        ->name('sync.changes');
    Route::get('/sync/stock', [\App\Http\Controllers\API\SyncController::class, 'stock'])
        ->middleware('throttle:60,1')
        ->name('sync.stock');
    Route::post('/auth/token/logout', [MobileTokenController::class, 'logout'])->name('auth.token.logout');
    Route::get('/auth/devices', [MobileTokenController::class, 'devices'])->name('auth.devices');
    Route::delete('/auth/devices/{id}', [MobileTokenController::class, 'revokeDevice'])->name('auth.devices.revoke');
    Route::get('/user', [AuthController::class, 'user'])->name('user');
    
    // Articles routes
    Route::apiResource('articles', ArticleController::class);
    
    // Stock replenishment routes
    Route::post('/articles/{id}/add-stock', [ArticleController::class, 'addStock']);
    Route::get('/articles/{id}/stock-history', [ArticleController::class, 'stockHistory']);
    
    // Variations routes
    Route::get('/variations', [VariationController::class, 'index']);
    Route::get('/variations/{id}', [VariationController::class, 'show']);
    Route::post('/variations', [VariationController::class, 'store']);
    Route::put('/variations/{id}', [VariationController::class, 'update']);
    Route::delete('/variations/{id}', [VariationController::class, 'destroy']);

    // Codes-barres — droits vérifiés dans BarcodeController (vendre ou voir le stock pour chercher, stock.edit pour générer).
    Route::post('/barcodes/generate-missing', [BarcodeController::class, 'generateMissing']);
    Route::get('/barcodes/{code}', [BarcodeController::class, 'show'])->where('code', '.+')->middleware('throttle:240,1');
    Route::post('/articles/{id}/barcode', [BarcodeController::class, 'generateForArticle']);
    Route::post('/variations/{id}/barcode', [BarcodeController::class, 'generateForVariation']);
    
    // Transactions routes
    Route::get('/transactions', [TransactionController::class, 'index']);
    Route::get('/transactions/{id}', [TransactionController::class, 'show']);
    Route::post('/transactions', [TransactionController::class, 'store']);
    Route::put('/transactions/{id}', [TransactionController::class, 'update']);
    Route::delete('/transactions/{id}', [TransactionController::class, 'destroy']);
    Route::post('/transactions/{id}/restore', [TransactionController::class, 'restore']);

    // Operations routes (paniers multi-articles — étape 2)
    Route::get('/operations', [OperationController::class, 'index']);
    // Étape D5 : ventes reçues hors ligne « à valider » (déclarée avant {id}).
    Route::get('/operations/review-summary', [OperationController::class, 'reviewSummary']);
    Route::post('/operations/{id}/validate', [OperationController::class, 'validateReview']);
    Route::post('/operations/{id}/cancel', [OperationController::class, 'cancelReview']);
    Route::get('/operations/{id}', [OperationController::class, 'show']);
    Route::post('/operations', [OperationController::class, 'store']);
    Route::delete('/operations/{id}', [OperationController::class, 'destroy']);
    Route::post('/operations/{id}/restore', [OperationController::class, 'restore']);
    
    // Collaborators routes
    Route::get('/collaborators', [CollaboratorController::class, 'index']);
    Route::get('/collaborators/{id}', [CollaboratorController::class, 'show']);
    Route::post('/collaborators', [CollaboratorController::class, 'store']);
    Route::put('/collaborators/{id}', [CollaboratorController::class, 'update']);
    Route::delete('/collaborators/{id}', [CollaboratorController::class, 'destroy']);
    
    // User profile routes
    Route::put('/user/profile', [UserProfileController::class, 'updateProfile']);
    // Images (articles, variations, logo, photos) — voir MediaController.
    Route::post('/media', [\App\Http\Controllers\API\MediaController::class, 'store'])->middleware('throttle:30,1');
    Route::delete('/media/{kind}/{ownerId}', [\App\Http\Controllers\API\MediaController::class, 'destroy']);
    Route::put('/user/password', [UserProfileController::class, 'updatePassword']);

    // =========================================================================
    // MOI — libre-service pour l'utilisateur connecté (propriétaire ou membre)
    // =========================================================================
    Route::post('/me/change-code', [UserProfileController::class, 'updatePassword'])->name('team.change-password');
    Route::get('/me/permissions', [MeController::class, 'permissions']);

    // =========================================================================
    // ÉQUIPE — associés ET membres unifiés (chantier "Équipe" étape 2) —
    // /api/collaborators reste disponible par ailleurs pour compatibilité.
    // =========================================================================
    Route::middleware('permission:' . \App\Support\Permissions::TEAM_MANAGE)->group(function () {
        Route::get('/team', [TeamController::class, 'index']);
        Route::post('/team', [TeamController::class, 'store']);
        Route::patch('/team/{id}', [TeamController::class, 'update']);
        Route::post('/team/{id}/access', [TeamController::class, 'grantAccess']);
        Route::post('/team/{id}/suspend', [TeamController::class, 'suspend']);
        Route::post('/team/{id}/reactivate', [TeamController::class, 'reactivate']);
        Route::post('/team/{id}/reset-code', [TeamController::class, 'resetCode']);
        Route::delete('/team/{id}', [TeamController::class, 'destroy']);
        Route::get('/team/roles', [TeamController::class, 'roles']);
        Route::get('/team/activity', [TeamController::class, 'activity']);
    });
    
    // Onboarding routes (legacy)
    Route::get('/onboarding/check', [OnboardingController::class, 'check']);
    Route::post('/onboarding/complete', [OnboardingController::class, 'complete']);
    Route::post('/onboarding/skip', [OnboardingController::class, 'skip']);
    
    // =========================================================================
    // COMPANY / ENTREPRISE
    // =========================================================================
    
    // Company onboarding routes
    Route::get('/company/onboarding-status', [CompanyController::class, 'onboardingStatus']);
    Route::post('/company/complete-onboarding', [CompanyController::class, 'completeOnboarding']);
    
    // Company management routes
    Route::get('/company', [CompanyController::class, 'show']);
    Route::put('/company', [CompanyController::class, 'update']);
    Route::post('/company/logo', [CompanyController::class, 'uploadLogo']);
    Route::delete('/company/logo', [CompanyController::class, 'deleteLogo']);
    
    // User settings routes
    Route::get('/user/settings', [UserSettingController::class, 'index']);
    Route::put('/user/settings', [UserSettingController::class, 'update']);

    // Receipt (ticket de caisse) display settings routes
    Route::get('/receipt-settings', [ReceiptSettingController::class, 'index']);
    Route::put('/receipt-settings', [ReceiptSettingController::class, 'update']);

    // Notifications routes
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::put('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::put('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);
    
    // Analytics routes
    Route::get('/analytics/overview', [AnalyticsController::class, 'overview']);
    Route::get('/analytics/trends', [AnalyticsController::class, 'trends']);
    Route::get('/analytics/category-analysis', [AnalyticsController::class, 'categoryAnalysis']);
    Route::get('/analytics/comparisons', [AnalyticsController::class, 'comparisons']);
    Route::get('/analytics/kpis', [AnalyticsController::class, 'kpis']);
    Route::get('/analytics/transactions', [AnalyticsController::class, 'transactions']);
    Route::get('/analytics/predictions', [AnalyticsController::class, 'predictions']);
    Route::get('/analytics/summary', [AnalyticsController::class, 'summary']);
    
    // =========================================================================
    // CLIENTS & FACTURATION
    // =========================================================================
    
    // Clients routes (CRUD)
    Route::get('/clients/dropdown', [ClientController::class, 'dropdown']);
    Route::apiResource('clients', ClientController::class);
    
    // Invoices routes (protégées par le middleware company.ready)
    Route::middleware('company.ready')->group(function () {
        // Dashboard facturation
        Route::get('/invoices/dashboard', [InvoiceController::class, 'dashboard']);
        
        // Thèmes disponibles
        Route::get('/invoices/themes', [InvoiceController::class, 'themes']);
        
        // CRUD Factures
        Route::get('/invoices', [InvoiceController::class, 'index']);
        Route::post('/invoices', [InvoiceController::class, 'store']);
        Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
        Route::delete('/invoices/{id}', [InvoiceController::class, 'destroy']);
        
        // Actions spéciales
        Route::patch('/invoices/{id}/status', [InvoiceController::class, 'updateStatus']);
        Route::post('/invoices/{id}/duplicate', [InvoiceController::class, 'duplicate']);

        // PDF : aperçu (affichage inline) et téléchargement (forcé)
        Route::get('/invoices/{id}/preview', [InvoiceController::class, 'preview']);
        Route::get('/invoices/{id}/download', [InvoiceController::class, 'download']);
    });
});
