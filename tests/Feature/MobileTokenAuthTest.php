<?php

use App\Mail\RegistrationVerificationCode;
use App\Models\Company;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\VerificationCodes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| feat/mobile-token-auth — connexion de l'app mobile par jeton (un par appareil).
|
| A. POST /api/auth/token : identifiants, suspension, e-mail non vérifié,
|    must_change_password, limites — comme le web.
| B. Appareils : même appareil remplacé, 5 maximum (le moins récemment
|    utilisé est déconnecté), liste et révocation.
| C. Renouvellement, déconnexion, durée de vie glissante, purge planifiée.
| D. Le web (cookies) ne change pas.
| E. POST /api/auth/token/google : ID token Google vérifié (clé de test,
|    certificats de Google simulés), compte relié ou créé comme sur le web.
| F. POST /api/auth/token/facebook : jeton classique (Graph API simulée) ou
|    « Limited Login » iOS (JWT, clés simulées), compte relié comme sur le web.
|
| Schéma minimal identique à TeamEquipeV2Test (SQLite ET Postgres).
|--------------------------------------------------------------------------
*/
function createMobileTokenTestSchema(): void
{
    foreach ([
        'revoked_access_tokens', 'activity_logs', 'member_permissions', 'sessions', 'notifications', 'transactions',
        'invoices', 'stock_replenishments', 'personal_access_tokens',
        'operations', 'operation_counters', 'collaborators', 'variations', 'articles',
        'user_settings', 'companies', 'users',
    ] as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('users', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('account_id')->nullable();
        $table->string('role')->nullable();
        $table->string('first_name');
        $table->string('last_name');
        $table->string('username')->unique();
        $table->string('email')->nullable()->unique();
        $table->string('phone')->nullable();
        $table->string('password');
        $table->decimal('company_share', 5, 2)->default(100.00);
        $table->string('profile_image')->nullable();
        $table->string('provider')->default('local');
        $table->string('provider_id')->nullable();
        $table->boolean('must_change_password')->default(false);
        $table->string('status')->default('active');
        $table->timestamp('last_login_at')->nullable();
        $table->timestamp('email_verified_at')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });

    Schema::create('sessions', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->uuid('user_id')->nullable()->index();
        $table->string('ip_address', 45)->nullable();
        $table->text('user_agent')->nullable();
        $table->longText('payload');
        $table->integer('last_activity')->index();
    });

    Schema::create('companies', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id')->unique();
        $table->string('name');
        $table->string('code')->nullable()->unique();
        $table->string('sector')->nullable();
        $table->text('headquarters')->nullable();
        $table->string('email')->nullable();
        $table->string('phone')->nullable();
        $table->string('legal_status')->nullable();
        $table->string('bank_account_number')->nullable();
        $table->string('tax_id')->nullable();
        $table->string('logo')->nullable();
        $table->timestamps();
    });

    Schema::create('user_settings', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id')->unique();
        $table->string('currency')->default('FCFA');
        $table->integer('low_stock_threshold')->default(80);
        $table->string('language')->default('fr');
        $table->boolean('notify_stock_low')->default(true);
        $table->boolean('notify_invoice_paid')->default(true);
        $table->boolean('notify_invoice_overdue')->default(true);
        $table->boolean('notify_team_joined')->default(true);
        $table->timestamps();
    });

    Schema::create('articles', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->string('name');
        $table->decimal('sale_price', 15, 2);
        $table->decimal('price_max', 15, 2)->nullable();
        $table->integer('quantity');
        $table->string('type');
        $table->string('image')->nullable();
        $table->timestamps();
    });

    Schema::create('variations', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('article_id');
        $table->string('name');
        $table->integer('quantity');
        $table->decimal('price', 15, 2)->nullable();
        $table->decimal('cost_price', 15, 2)->nullable();
        $table->unsignedInteger('low_stock_threshold')->nullable();
        $table->string('image')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    Schema::create('collaborators', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->uuid('user_id_member')->nullable();
        $table->string('name');
        $table->string('phone', 20)->nullable();
        $table->string('email')->nullable();
        $table->decimal('part', 5, 2);
        $table->decimal('wallet', 15, 2)->default(0);
        $table->string('image')->nullable();
        $table->timestamps();
    });

    Schema::create('operation_counters', function (Blueprint $table) {
        $table->id();
        $table->uuid('user_id');
        $table->string('prefix', 1);
        $table->date('day');
        $table->unsignedInteger('last_value')->default(0);
        $table->timestamps();
        $table->unique(['user_id', 'prefix', 'day']);
    });

    Schema::create('operations', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->uuid('created_by_user_id')->nullable();
        $table->string('created_by_name')->nullable();
        $table->string('created_by_role', 32)->nullable();
        $table->string('type');
        $table->string('code');
        $table->string('payment_method')->nullable();
        $table->decimal('total_amount', 12, 2);
        $table->decimal('amount_received', 12, 2)->nullable();
        $table->decimal('change_given', 12, 2)->nullable();
        $table->uuid('client_id')->nullable();
        $table->uuid('invoice_id')->nullable();
        $table->text('note')->nullable();
        $table->timestamp('occurred_at');
        $table->string('idempotency_key')->nullable();
        $table->timestamps();
        $table->softDeletes();

        $table->unique(['user_id', 'code']);
        $table->unique(['user_id', 'idempotency_key']);
    });

    Schema::create('transactions', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->uuid('article_id')->nullable();
        $table->uuid('variable_id')->nullable();
        $table->uuid('invoice_id')->nullable();
        $table->string('name');
        $table->integer('quantity')->nullable();
        $table->decimal('amount', 15, 2);
        $table->decimal('sale_price', 15, 2)->nullable();
        $table->string('type');
        $table->string('idempotency_key')->nullable();
        $table->string('funding_source')->nullable();
        $table->uuid('collaborator_id')->nullable();
        $table->string('payment_method')->nullable();
        $table->text('note')->nullable();
        $table->uuid('operation_id')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    Schema::create('notifications', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->string('type')->default('info');
        $table->string('title');
        $table->text('message');
        $table->boolean('read')->default(false);
        $table->uuid('article_id')->nullable();
        $table->string('action_url')->nullable();
        // 2026_11_29_100300_add_audience_to_notifications_table
        $table->string('audience', 20)->nullable();
        $table->timestamps();
    });

    Schema::create('member_permissions', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->string('permission');
        $table->boolean('granted');
        $table->timestamps();
        $table->unique(['user_id', 'permission']);
    });

    Schema::create('activity_logs', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('account_id');
        $table->uuid('user_id')->nullable();
        $table->string('user_name')->nullable();
        $table->string('action');
        $table->string('subject_type')->nullable();
        $table->uuid('subject_id')->nullable();
        $table->json('details')->nullable();
        $table->timestamp('created_at')->useCurrent();
    });
    // Seulement ce que touche la suppression définitive d'un membre
    // (TeamService::deleteMemberPermanently()).
    Schema::create('personal_access_tokens', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->string('tokenable_type');
        $table->uuid('tokenable_id');
        $table->string('name');
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
        // Migration 2026_11_28_090000 (app mobile : un jeton par appareil).
        $table->uuid('device_id')->nullable();
        $table->string('device_name', 100)->nullable();
        $table->string('platform', 20)->nullable();
        $table->string('app_version', 32)->nullable();
        $table->string('last_ip', 45)->nullable();
    });
    // Migration 2026_11_29_090000 (jetons révoqués → 401 TOKEN_REVOKED).
    Schema::create('revoked_access_tokens', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('tokenable_id')->index();
        $table->string('reason', 40);
        $table->timestamp('revoked_at')->index();
    });
    foreach (['invoices', 'stock_replenishments'] as $table) {
        Schema::create($table, function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('created_by_user_id')->nullable();
            $table->string('created_by_name')->nullable();
            $table->timestamps();
        });
    }
}

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    createMobileTokenTestSchema();
    Cache::flush();
});

function mtOwner(string $tag, bool $verified = true): User
{
    $owner = User::create([
        'first_name' => 'Propriétaire',
        'last_name' => $tag,
        'username' => 'owner_' . $tag . '_' . Str::random(6),
        'email' => 'owner_' . strtolower($tag) . '_' . Str::random(6) . '@example.test',
        'password' => Hash::make('Password123!'),
    ]);
    if ($verified) {
        $owner->forceFill(['email_verified_at' => now()])->save();
    }

    Company::create([
        'user_id' => $owner->id,
        'name' => 'Entreprise ' . $tag,
        'code' => 'CODE' . strtoupper($tag) . Str::upper(Str::random(4)),
        'email' => 'contact_' . strtolower($tag) . '@example.test',
    ]);

    return $owner;
}

function mtMember(User $owner, array $overrides = []): User
{
    return User::create(array_merge([
        'account_id' => $owner->id,
        'first_name' => 'Membre',
        'last_name' => 'Caissier',
        'username' => 'member_' . Str::random(8),
        'password' => Hash::make('123456'),
        'role' => 'cashier',
        'must_change_password' => false,
        'status' => 'active',
        'company_share' => 0,
    ], $overrides));
}

/** Corps de POST /api/auth/token pour un appareil. */
function mtDevice(string $login, string $password, array $overrides = []): array
{
    return array_merge([
        'login' => $login,
        'password' => $password,
        'device_id' => (string) Str::uuid(),
        'device_name' => 'Téléphone de test',
        'platform' => 'android',
        'app_version' => '1.0.0',
    ], $overrides);
}

function mtTokens(User $user)
{
    return PersonalAccessToken::where('tokenable_id', $user->id);
}

function mtFresh(): void
{
    app('auth')->forgetGuards();
}

/*
|--------------------------------------------------------------------------
| A. POST /api/auth/token
|--------------------------------------------------------------------------
*/

test('propriétaire : e-mail + mot de passe → jeton pour cet appareil, utilisable en Bearer', function () {
    $owner = mtOwner('A');
    $body = mtDevice($owner->email, 'Password123!', ['device_name' => 'iPhone de Awa', 'platform' => 'ios', 'app_version' => '1.2.3']);

    $response = $this->postJson('/api/auth/token', $body)->assertCreated();

    expect($response->json('data.token_type'))->toBe('Bearer');
    expect($response->json('data.user.id'))->toBe($owner->id);
    expect($response->json('data.user.is_owner'))->toBeTrue();
    expect($response->json('data.device'))->toMatchArray([
        'device_id' => $body['device_id'], 'device_name' => 'iPhone de Awa', 'platform' => 'ios', 'app_version' => '1.2.3', 'is_current' => true,
    ]);
    expect($response->json('data.revoked_devices'))->toBe([]);

    // Échéance à 90 jours, en UTC ISO 8601.
    $expiresAt = \Illuminate\Support\Carbon::parse($response->json('data.expires_at'));
    expect($response->json('data.expires_at'))->toEndWith('+00:00');
    expect(abs($expiresAt->diffInDays(now()->addDays(90))))->toBeLessThan(1);

    $token = mtTokens($owner)->sole();
    expect($token->device_id)->toBe($body['device_id']);
    expect($token->last_ip)->toBe('127.0.0.1');

    $this->withToken($response->json('data.token'))->getJson('/api/user')->assertOk()->assertJsonPath('id', $owner->id);
    // Aucune session web ouverte par la connexion mobile.
    expect(DB::table('sessions')->count())->toBe(0);
});

test('membre : identifiant + code → jeton ; même représentation que le web (champs financiers masqués)', function () {
    $member = mtMember(mtOwner('B'), ['password' => Hash::make('654321')]);

    $response = $this->postJson('/api/auth/token', mtDevice($member->username, '654321'))->assertCreated();

    $user = $response->json('data.user');
    expect($user['id'])->toBe($member->id);
    expect($user['is_owner'])->toBeFalse();
    expect($user['permissions'])->toContain('sales.create')->not->toContain('wallet.view_balance');
    expect($user['my_day'])->toBeArray();
    foreach (['balance', 'total_sale', 'wallet', 'company_share'] as $field) {
        expect($user)->not->toHaveKey($field);
    }
    expect(DB::table('activity_logs')->where('user_id', $member->id)->where('action', 'team.member_login')->count())->toBe(1);
});

test('identifiants invalides → 401, sans jeton ; 5 échecs → 429, compteur partagé avec le web', function () {
    $owner = mtOwner('C');

    $this->postJson('/api/auth/token', mtDevice($owner->email, 'mauvais'))->assertStatus(401);
    $this->postJson('/api/auth/token', mtDevice('inconnu@example.test', 'x'))->assertStatus(401);

    // Le web et le mobile comptent ensemble (même identifiant, même IP).
    for ($i = 0; $i < 2; $i++) {
        $this->withHeader('Referer', 'http://localhost')->postJson('/api/login', ['login' => $owner->email, 'password' => 'mauvais'])->assertStatus(401);
    }
    $this->postJson('/api/auth/token', mtDevice($owner->email, 'mauvais'))->assertStatus(401);
    $this->postJson('/api/auth/token', mtDevice($owner->email, 'mauvais'))->assertStatus(401);

    $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_ATTEMPTS');

    expect(mtTokens($owner)->count())->toBe(0);
});

test('membre suspendu → 403 ACCOUNT_SUSPENDED, sans jeton', function () {
    $member = mtMember(mtOwner('D'), ['password' => Hash::make('222222'), 'status' => 'suspended']);

    $this->postJson('/api/auth/token', mtDevice($member->username, '222222'))
        ->assertStatus(403)
        ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

    expect(mtTokens($member)->count())->toBe(0);
});

test('e-mail non vérifié → 403 EMAIL_NOT_VERIFIED + code envoyé ; après /register/verify (sans session), le jeton est délivré', function () {
    Mail::fake();
    $owner = mtOwner('E', verified: false);

    $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))
        ->assertStatus(403)
        ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED')
        ->assertJsonPath('data.email', $owner->email)
        ->assertJsonPath('data.expires_in', 600);

    expect(mtTokens($owner)->count())->toBe(0);
    Mail::assertSent(RegistrationVerificationCode::class);

    $code = Cache::get(VerificationCodes::key(strtolower($owner->email)))['code'];

    // L'app n'a pas de session (pas de Referer) : avant, 500 ici.
    $this->postJson('/api/register/verify', ['email' => $owner->email, 'code' => $code])->assertCreated();
    expect($owner->fresh()->email_verified_at)->not->toBeNull();

    $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->assertCreated();
});

test('must_change_password : jeton délivré, tout est bloqué sauf changer son code, /user, renouveler et se déconnecter', function () {
    $member = mtMember(mtOwner('F'), ['password' => Hash::make('111111'), 'must_change_password' => true]);

    $response = $this->postJson('/api/auth/token', mtDevice($member->username, '111111'))->assertCreated();
    expect($response->json('data.user.must_change_password'))->toBeTrue();
    $token = $response->json('data.token');

    $this->withToken($token)->getJson('/api/articles')->assertStatus(403)->assertJsonPath('code', 'MUST_CHANGE_PASSWORD');
    $this->withToken($token)->getJson('/api/auth/devices')->assertStatus(403)->assertJsonPath('code', 'MUST_CHANGE_PASSWORD');
    $this->withToken($token)->getJson('/api/user')->assertOk();

    $refreshed = $this->withToken($token)->postJson('/api/auth/token/refresh')->assertOk()->json('data.token');
    mtFresh();

    $this->withToken($refreshed)->postJson('/api/me/change-code', [
        'current_password' => '111111',
        'new_password' => 'un-code-plus-long',
        'new_password_confirmation' => 'un-code-plus-long',
    ])->assertOk();
    mtFresh();

    // Le jeton de l'appareil qui a changé le code reste valide.
    $this->withToken($refreshed)->getJson('/api/articles')->assertOk();
});

test('validation : appareil obligatoire, plateforme et version contrôlées', function (array $override, string $field) {
    $owner = mtOwner('G');

    $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', $override))
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);
})->with([
    'sans device_id' => [['device_id' => null], 'device_id'],
    'device_id non UUID' => [['device_id' => 'abc'], 'device_id'],
    'sans nom' => [['device_name' => ''], 'device_name'],
    'plateforme inconnue' => [['platform' => 'windows'], 'platform'],
    'version invalide' => [['app_version' => 'v1'], 'app_version'],
    'sans identifiant' => [['login' => null], 'login'],
]);

/*
|--------------------------------------------------------------------------
| B. Appareils
|--------------------------------------------------------------------------
*/

test('se reconnecter depuis le même appareil remplace son jeton', function () {
    $owner = mtOwner('H');
    $body = mtDevice($owner->email, 'Password123!');

    $first = $this->postJson('/api/auth/token', $body)->assertCreated()->json('data.token');
    $this->postJson('/api/auth/token', $body)->assertCreated();

    expect(mtTokens($owner)->count())->toBe(1);
    mtFresh();
    $this->withToken($first)->getJson('/api/user')->assertStatus(401);
});

test('6e appareil : celui utilisé le moins récemment est déconnecté, et signalé dans la réponse', function () {
    $owner = mtOwner('I');
    $tokens = [];
    foreach (range(1, 5) as $n) {
        $this->travelTo(now()->subDays(10 - $n));
        $tokens[$n] = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', ['device_name' => "Téléphone {$n}"]))
            ->assertCreated()->json('data.token');
        $this->travelBack();
    }

    // Le n°1 est utilisé récemment : c'est le n°2 qui est le moins récent.
    $this->withToken($tokens[1])->getJson('/api/user')->assertOk();
    mtFresh();

    $response = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', ['device_name' => 'Téléphone 6']))->assertCreated();

    expect(collect($response->json('data.revoked_devices'))->pluck('device_name')->all())->toBe(['Téléphone 2']);
    expect(mtTokens($owner)->count())->toBe(5);
    expect(mtTokens($owner)->pluck('device_name')->sort()->values()->all())
        ->toBe(['Téléphone 1', 'Téléphone 3', 'Téléphone 4', 'Téléphone 5', 'Téléphone 6']);

    mtFresh();
    $this->withToken($tokens[2])->getJson('/api/user')->assertStatus(401);
});

test('mes appareils : liste (appareil courant signalé), révocation des miens uniquement', function () {
    $owner = mtOwner('J');
    $other = mtOwner('K');
    $phone = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', ['device_name' => 'Android']))->json('data.token');
    $tablet = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', ['device_name' => 'Tablette', 'platform' => 'ios']))->json('data');
    $this->postJson('/api/auth/token', mtDevice($other->email, 'Password123!'))->assertCreated();
    $otherTokenId = mtTokens($other)->value('id');

    $list = $this->withToken($phone)->getJson('/api/auth/devices')->assertOk()->json('data');
    expect(collect($list)->pluck('device_name')->sort()->values()->all())->toBe(['Android', 'Tablette']);
    expect(collect($list)->firstWhere('device_name', 'Android')['is_current'])->toBeTrue();
    expect(collect($list)->firstWhere('device_name', 'Tablette')['is_current'])->toBeFalse();
    expect(collect($list)->first())->not->toHaveKey('token');

    // L'appareil d'un autre compte : introuvable.
    $this->withToken($phone)->deleteJson("/api/auth/devices/{$otherTokenId}")->assertNotFound();
    expect(mtTokens($other)->count())->toBe(1);

    $this->withToken($phone)->deleteJson("/api/auth/devices/{$tablet['device']['id']}")->assertOk();
    mtFresh();
    $this->withToken($tablet['token'])->getJson('/api/user')->assertStatus(401);
});

test('le web (session) voit et révoque aussi les appareils du compte connecté', function () {
    $owner = mtOwner('L');
    $phone = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data');

    $this->withHeader('Referer', 'http://localhost');
    $this->postJson('/api/login', ['login' => $owner->email, 'password' => 'Password123!'])->assertOk();

    $list = $this->getJson('/api/auth/devices')->assertOk()->json('data');
    expect($list)->toHaveCount(1);
    expect($list[0]['is_current'])->toBeFalse();

    $this->deleteJson("/api/auth/devices/{$phone['device']['id']}")->assertOk();
    expect(mtTokens($owner)->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| C. Renouvellement, déconnexion, durée de vie, purge
|--------------------------------------------------------------------------
*/

test('renouvellement : nouveau jeton pour le même appareil, l’ancien ne marche plus', function () {
    $owner = mtOwner('M');
    $issued = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', ['device_name' => 'Pixel', 'app_version' => '1.0.0']))->json('data');

    $refreshed = $this->withToken($issued['token'])->postJson('/api/auth/token/refresh', ['app_version' => '1.1.0'])->assertOk()->json('data');

    expect($refreshed['token'])->not->toBe($issued['token']);
    expect($refreshed['device'])->toMatchArray(['device_id' => $issued['device']['device_id'], 'device_name' => 'Pixel', 'app_version' => '1.1.0', 'is_current' => true]);
    expect(mtTokens($owner)->count())->toBe(1);

    mtFresh();
    $this->withToken($issued['token'])->getJson('/api/user')->assertStatus(401);
    mtFresh();
    $this->withToken($refreshed['token'])->getJson('/api/user')->assertOk();
});

test('déconnexion de l’appareil : seul son jeton est supprimé', function () {
    $owner = mtOwner('N');
    $a = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', ['device_name' => 'A']))->json('data.token');
    $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', ['device_name' => 'B']))->assertCreated();

    $this->withToken($a)->postJson('/api/auth/token/logout')->assertOk();

    expect(mtTokens($owner)->pluck('device_name')->all())->toBe(['B']);
    mtFresh();
    $this->withToken($a)->getJson('/api/user')->assertStatus(401);
});

test('renouveler ou se déconnecter « par jeton » depuis une session web → 400 NOT_A_TOKEN_SESSION', function () {
    $owner = mtOwner('O');
    $this->withHeader('Referer', 'http://localhost');
    $this->postJson('/api/login', ['login' => $owner->email, 'password' => 'Password123!'])->assertOk();

    $this->postJson('/api/auth/token/refresh')->assertStatus(400)->assertJsonPath('code', 'NOT_A_TOKEN_SESSION');
    $this->postJson('/api/auth/token/logout')->assertStatus(400)->assertJsonPath('code', 'NOT_A_TOKEN_SESSION');
    $this->getJson('/api/user')->assertOk();
});

test('90 jours prolongés à l’usage : l’échéance repart à chaque utilisation (au plus une fois par jour)', function () {
    $owner = mtOwner('P');
    $token = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data.token');
    $model = mtTokens($owner)->sole();

    // 80 jours plus tard (reste 10 jours) : une requête repousse l'échéance à +90 jours.
    $this->travel(80)->days();
    mtFresh();
    $this->withToken($token)->withHeader('X-App-Version', '1.4.0')->getJson('/api/user')->assertOk();

    $model->refresh();
    expect(abs($model->expires_at->diffInHours(now()->addDays(90))))->toBeLessThan(1);
    expect($model->app_version)->toBe('1.4.0');
    expect($model->last_used_at)->not->toBeNull();

    // Une heure après : pas de nouvelle prolongation (une écriture par jour au plus).
    $before = $model->expires_at->copy();
    $this->travel(1)->hours();
    mtFresh();
    $this->withToken($token)->getJson('/api/user')->assertOk();
    expect($model->refresh()->expires_at->equalTo($before))->toBeTrue();

    // Plus de 90 jours sans l'utiliser : expiré → 401.
    $this->travel(91)->days();
    mtFresh();
    $this->withToken($token)->getJson('/api/user')->assertStatus(401);
});

test('jeton jamais utilisé : accepté jusqu’à 90 jours, refusé (401) juste après — sanctum.expiration est null', function () {
    expect(config('sanctum.expiration'))->toBeNull();

    $owner = mtOwner('T');
    $unused = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', ['device_name' => 'Jamais utilisé']))->json('data.token');
    $atLimit = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', ['device_name' => 'Utilisé à 89 jours']))->json('data.token');

    // 89 jours sans aucune requête : encore valide, et cette utilisation le prolonge.
    $this->travel(89)->days();
    mtFresh();
    $this->withToken($atLimit)->getJson('/api/user')->assertOk();

    // 90 jours + 1 minute sans aucune requête : refusé.
    $this->travel(1)->days();
    $this->travel(1)->minutes();
    mtFresh();
    $this->withToken($unused)->getJson('/api/user')->assertStatus(401);

    // L'autre, prolongé au 89e jour, reste valide.
    mtFresh();
    $this->withToken($atLimit)->getJson('/api/user')->assertOk();
});

test('aucune limite globale depuis la création : un jeton de 200 jours encore valide reste accepté', function () {
    expect(config('sanctum.expiration'))->toBeNull();

    $owner = mtOwner('Q');
    $token = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data.token');
    mtTokens($owner)->update(['created_at' => now()->subDays(200), 'expires_at' => now()->addDays(30)]);

    $this->withToken($token)->getJson('/api/user')->assertOk();
});

test('purge planifiée : chaque jour, sanctum:prune-expired supprime les jetons expirés depuis plus de 24 h', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'sanctum:prune-expired --hours=24'));
    expect($events)->toHaveCount(1);
    expect($events->first()->expression)->toBe('0 0 * * *');

    $owner = mtOwner('R');
    foreach (['valide' => now()->addDays(10), 'expiré hier' => now()->subHours(12), 'expiré depuis longtemps' => now()->subDays(3)] as $name => $expiresAt) {
        $owner->createToken($name, ['*'], $expiresAt);
    }

    Artisan::call('sanctum:prune-expired', ['--hours' => 24]);

    expect(mtTokens($owner)->pluck('name')->sort()->values()->all())->toBe(['expiré hier', 'valide']);
});

/*
|--------------------------------------------------------------------------
| D. Le web (cookies) ne change pas
|--------------------------------------------------------------------------
*/

test('web : connexion, /user, déconnexion par cookies — aucun jeton créé, aucune échéance touchée', function () {
    $owner = mtOwner('S');
    $phone = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data');
    $expiresBefore = mtTokens($owner)->value('expires_at');

    $this->withHeader('Referer', 'http://localhost');
    $this->postJson('/api/login', ['login' => $owner->email, 'password' => 'Password123!'])->assertOk()->assertJsonPath('id', $owner->id);
    $this->getJson('/api/user')->assertOk()->assertJsonPath('is_owner', true);
    $this->postJson('/api/logout')->assertOk();
    mtFresh();
    $this->getJson('/api/user')->assertStatus(401);

    // Le jeton du téléphone n'a pas bougé.
    expect(mtTokens($owner)->count())->toBe(1);
    expect((string) mtTokens($owner)->value('expires_at'))->toBe((string) $expiresBefore);
    expect(mtTokens($owner)->value('id'))->toBe($phone['device']['id']);
});

/*
|--------------------------------------------------------------------------
| E. 401 de l'app : appareil déconnecté (TOKEN_REVOKED) ≠ session expirée (TOKEN_EXPIRED)
|--------------------------------------------------------------------------
*/

function mtExpect401(string $code): Closure
{
    return fn ($response) => $response->assertStatus(401)->assertJson(['success' => false, 'code' => $code]);
}

test('6e appareil : l’appareil déconnecté reçoit 401 TOKEN_REVOKED', function () {
    $owner = mtOwner('RV1');
    $tokens = [];
    foreach (range(1, 5) as $n) {
        $this->travelTo(now()->subDays(10 - $n));
        $tokens[$n] = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data.token');
        $this->travelBack();
    }
    $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->assertCreated();

    mtFresh();
    mtExpect401('TOKEN_REVOKED')($this->withToken($tokens[1])->getJson('/api/user'));
    expect(DB::table('revoked_access_tokens')->value('reason'))->toBe('device_limit');
    // Les autres appareils fonctionnent toujours.
    mtFresh();
    $this->withToken($tokens[2])->getJson('/api/user')->assertOk();
});

test('« Mes appareils » (depuis l’app ou le web) : l’appareil retiré reçoit 401 TOKEN_REVOKED', function () {
    $owner = mtOwner('RV2');
    $phone = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data');
    $tablet = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data');

    $this->withToken($phone['token'])->deleteJson("/api/auth/devices/{$tablet['device']['id']}")->assertOk();
    mtFresh();
    mtExpect401('TOKEN_REVOKED')($this->withToken($tablet['token'])->getJson('/api/user'));
    expect(DB::table('revoked_access_tokens')->where('id', $tablet['device']['id'])->value('reason'))->toBe('device_revoked');

    // Depuis le web (session) : même code pour le téléphone retiré.
    mtFresh();
    $this->withHeader('Referer', 'http://localhost');
    $this->postJson('/api/login', ['login' => $owner->email, 'password' => 'Password123!'])->assertOk();
    $this->deleteJson("/api/auth/devices/{$phone['device']['id']}")->assertOk();
    // Fin de la session web du test : seul le jeton du téléphone parle ensuite.
    auth()->guard('web')->logout();
    $this->flushSession();
    $this->flushHeaders();
    app('auth')->forgetGuards();
    mtExpect401('TOKEN_REVOKED')($this->withToken($phone['token'])->getJson('/api/user'));
});

test('sessions révoquées par le responsable (code régénéré) et membre suspendu : 401 TOKEN_REVOKED', function () {
    $owner = mtOwner('RV3');
    $member = mtMember($owner);
    $memberToken = $this->postJson('/api/auth/token', mtDevice($member->username, '123456'))->json('data.token');

    App\Support\SessionRevoker::revoke($member->id);
    mtFresh();
    mtExpect401('TOKEN_REVOKED')($this->withToken($memberToken)->getJson('/api/user'));

    $other = mtMember($owner);
    $otherToken = $this->postJson('/api/auth/token', mtDevice($other->username, '123456'))->json('data.token');
    $other->forceFill(['status' => 'suspended'])->save();
    mtFresh();
    $this->withToken($otherToken)->getJson('/api/user')->assertStatus(403);
    mtFresh();
    mtExpect401('TOKEN_REVOKED')($this->withToken($otherToken)->getJson('/api/user'));
    expect(DB::table('revoked_access_tokens')->where('tokenable_id', $other->id)->value('reason'))->toBe('member_suspended');
});

test('jeton expiré, purgé ou inconnu : 401 TOKEN_EXPIRED', function () {
    $owner = mtOwner('RV4');
    $token = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data.token');

    mtTokens($owner)->update(['expires_at' => now()->subMinute()]);
    mtFresh();
    mtExpect401('TOKEN_EXPIRED')($this->withToken($token)->getJson('/api/user'));

    mtTokens($owner)->delete(); // purge sanctum:prune-expired
    mtFresh();
    mtExpect401('TOKEN_EXPIRED')($this->withToken($token)->getJson('/api/user'));

    mtFresh();
    mtExpect401('TOKEN_EXPIRED')($this->withToken('n-importe-quoi')->getJson('/api/user'));
});

test('déconnexion et renouvellement par l’appareil lui-même : pas une révocation', function () {
    $owner = mtOwner('RV5');
    $issued = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data');
    $refreshed = $this->withToken($issued['token'])->postJson('/api/auth/token/refresh')->assertOk()->json('data');
    mtFresh();
    $this->withToken($refreshed['token'])->postJson('/api/auth/token/logout')->assertOk();

    expect(DB::table('revoked_access_tokens')->count())->toBe(0);
    mtFresh();
    mtExpect401('TOKEN_EXPIRED')($this->withToken($issued['token'])->getJson('/api/user'));
});

test('messages traduits (Accept-Language) ; le web en cookies garde son 401 habituel, sans code', function () {
    $owner = mtOwner('RV6');
    $phone = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data');
    $tablet = $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!'))->json('data');
    $this->withToken($phone['token'])->deleteJson("/api/auth/devices/{$tablet['device']['id']}")->assertOk();

    mtFresh();
    $en = $this->withToken($tablet['token'])->withHeader('Accept-Language', 'en')->getJson('/api/user')->assertStatus(401);
    expect($en->json('message'))->toBe('This device was signed out. Please sign in again.');

    $this->flushHeaders();
    app('auth')->forgetGuards();
    $web = $this->getJson('/api/user')->assertStatus(401);
    expect($web->json())->not->toHaveKey('code');
});

test('purge planifiée : chaque nuit, tokens:prune-revoked supprime les révocations de plus de 90 jours', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'tokens:prune-revoked --days=90'));
    expect($events)->toHaveCount(1);
    expect($events->first()->expression)->toBe('0 0 * * *');

    $owner = mtOwner('RV7');
    foreach (['a' => 120, 'b' => 91, 'c' => 89, 'd' => 0] as $suffix => $daysAgo) {
        DB::table('revoked_access_tokens')->insert([
            'id' => (string) Str::uuid(),
            'tokenable_id' => $owner->id,
            'reason' => 'device_limit',
            'revoked_at' => now()->subDays($daysAgo),
        ]);
    }

    Artisan::call('tokens:prune-revoked', ['--days' => 90]);

    $left = DB::table('revoked_access_tokens')->pluck('revoked_at')->map(fn ($d) => (int) round(now()->diffInDays($d, true)))->sort()->values()->all();
    expect($left)->toBe([0, 89]);
});

test('langue par défaut : français sans Accept-Language, anglais si demandé, français sinon', function (?string $acceptLanguage, string $expected) {
    // Le client de test Symfony envoie « en-us,en;q=0.5 » par défaut : un en-tête
    // vide simule son absence (traitée pareil par SetRequestLocale).
    $request = $this->withHeader('Accept-Language', $acceptLanguage ?? '');
    $message = $request->withToken('faux')->getJson('/api/user')->assertStatus(401)->assertJson(['code' => 'TOKEN_EXPIRED'])->json('message');
    expect($message)->toBe($expected);
})->with([
    'sans en-tête' => [null, 'Votre session a expiré. Reconnectez-vous.'],
    'fr' => ['fr-FR,fr;q=0.9', 'Votre session a expiré. Reconnectez-vous.'],
    'en' => ['en-US,en;q=0.9', 'Your session has expired. Please sign in again.'],
    'langue non prise en charge' => ['de-DE', 'Votre session a expiré. Reconnectez-vous.'],
]);

/*
| fix/bearer-malformed — un jeton Bearer mal formé est un jeton inconnu :
| 401 TOKEN_EXPIRED, jamais 500. Sous PostgreSQL, un identifiant non-UUID
| passé à `find()` (colonne uuid) levait « invalid input syntax for type uuid ».
*/
test('jeton Bearer mal formé → 401 TOKEN_EXPIRED, jamais 500', function (string $bearer) {
    $this->withToken($bearer)->getJson('/api/user')
        ->assertStatus(401)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'TOKEN_EXPIRED');
})->with([
    'identifiant numérique' => ['0|'.str_repeat('a', 40)],
    'identifiant non-UUID' => ['pas-un-uuid|'.str_repeat('b', 40)],
    'identifiant vide' => ['|'.str_repeat('c', 40)],
    'secret vide' => [Str::uuid()->toString().'|'],
    'plusieurs barres' => ['1|2|3'],
    'UUID inconnu' => [Str::uuid()->toString().'|'.str_repeat('d', 40)],
    'texte aléatoire' => [Str::random(80)],
    'caractères spéciaux' => ["é'\";--|%00<script>"],
    'très long' => [str_repeat('x', 5000).'|'.str_repeat('y', 5000)],
]);

test('nouvel appareil : une notification (propriétaire → Appareils connectés, membre → sa fiche) ; même appareil reconnecté : aucune', function () {
    $owner = mtOwner('N');
    $device = mtDevice($owner->email, 'Password123!', ['device_name' => 'iPhone de Awa']);
    $this->postJson('/api/auth/token', $device)->assertCreated();
    mtFresh();
    $this->postJson('/api/auth/token', $device)->assertCreated(); // même téléphone

    $titles = \App\Models\Notification::where('user_id', $owner->id)->where('title', 'Nouvel appareil connecté')->get();
    expect($titles)->toHaveCount(1);
    expect($titles[0]->action_url)->toBe('/settings?section=devices');
    expect($titles[0]->message)->toContain('iPhone de Awa');
    expect($titles[0]->audience)->toBe(\App\Models\Notification::AUDIENCE_MANAGERS);

    $member = mtMember($owner);
    mtFresh();
    $this->postJson('/api/auth/token', mtDevice($member->username, '123456'))->assertCreated();
    expect(\App\Models\Notification::where('user_id', $owner->id)->where('title', 'Nouvel appareil connecté')->where('message', 'like', '%Membre%')->first()->action_url)->toBe("/team/{$member->id}/edit");
});

/*
|--------------------------------------------------------------------------
| E. POST /api/auth/token/google
|--------------------------------------------------------------------------
| Une vraie paire de clés RSA générée pour le test : l'ID token est signé
| avec la clé privée, et la clé publique est servie comme certificat de
| Google (Http::fake). Rien n'est envoyé à Google.
*/

const GT_WEB_CLIENT = 'web-client.apps.googleusercontent.com';
const GT_IOS_CLIENT = 'ios-client.apps.googleusercontent.com';

/** @return array{private: string, jwk: array<string, string>} */
function gtKey(string $kid): array
{
    $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($res, $private);
    $rsa = openssl_pkey_get_details($res)['rsa'];
    $b64 = fn (string $bin) => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

    return ['private' => $private, 'jwk' => ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $kid, 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])]];
}

function gtFakeCerts(array ...$keys): void
{
    \Illuminate\Support\Facades\Http::fake([
        \App\Services\GoogleIdTokenVerifier::CERTS_URL => \Illuminate\Support\Facades\Http::response(
            ['keys' => array_map(fn ($k) => $k['jwk'], $keys)], 200, ['Cache-Control' => 'public, max-age=20000'],
        ),
    ]);
}

function gtToken(array $key, array $claims = []): string
{
    return \Firebase\JWT\JWT::encode(array_merge([
        'iss' => 'https://accounts.google.com',
        'aud' => GT_WEB_CLIENT,
        'sub' => '1098765432101234567890',
        'email' => 'awa.google@example.test',
        'email_verified' => true,
        'name' => 'Awa Koné',
        'picture' => 'https://lh3.googleusercontent.com/a/photo',
        'iat' => time(),
        'exp' => time() + 3600,
    ], $claims), $key['private'], 'RS256', $key['jwk']['kid']);
}

function gtBody(string $idToken, array $overrides = []): array
{
    return array_merge([
        'id_token' => $idToken,
        'device_id' => (string) Str::uuid(),
        'device_name' => 'Pixel de Awa',
        'platform' => 'android',
        'app_version' => '1.0.0',
    ], $overrides);
}

beforeEach(function () {
    config(['services.google.client_id' => GT_WEB_CLIENT, 'services.google.mobile_client_ids' => [GT_IOS_CLIENT]]);
});

test('Google : nouvel e-mail → compte propriétaire créé comme sur le web (vérifié, relié), jeton utilisable', function () {
    $key = gtKey('k1');
    gtFakeCerts($key);

    $response = $this->postJson('/api/auth/token/google', gtBody(gtToken($key)))->assertCreated()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.device.device_name', 'Pixel de Awa');

    $user = User::where('email', 'awa.google@example.test')->firstOrFail();
    expect($user->first_name)->toBe('Awa')
        ->and($user->last_name)->toBe('Koné')
        ->and($user->provider)->toBe('google')
        ->and($user->provider_id)->toBe('1098765432101234567890')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->isOwner())->toBeTrue();

    mtFresh();
    $this->withToken($response->json('data.token'))->getJson('/api/user')->assertOk();
});

test('Google : e-mail d\'un compte existant → ce compte est relié, aucun doublon ; audience iOS acceptée', function () {
    $key = gtKey('k1');
    gtFakeCerts($key);
    $owner = mtOwner('G1');

    $this->postJson('/api/auth/token/google', gtBody(gtToken($key, ['email' => $owner->email, 'aud' => GT_IOS_CLIENT]), ['platform' => 'ios']))
        ->assertCreated()
        ->assertJsonPath('data.user.id', $owner->id);

    expect(User::where('email', $owner->email)->count())->toBe(1)
        ->and($owner->fresh()->provider)->toBe('google')
        ->and($owner->fresh()->provider_id)->toBe('1098765432101234567890')
        ->and(mtTokens($owner)->count())->toBe(1);
});

test('Google : jeton refusé (autre clé, audience, émetteur, expiré, illisible) → 401, aucun compte créé', function () {
    $key = gtKey('k1');
    $other = gtKey('k1'); // même kid, autre clé : signature invalide
    gtFakeCerts($key);

    foreach ([
        gtToken($other),
        gtToken($key, ['aud' => 'autre-app.apps.googleusercontent.com']),
        gtToken($key, ['iss' => 'https://evil.example.test']),
        gtToken($key, ['iat' => time() - 7200, 'exp' => time() - 3600]),
        'pas.un.jeton',
    ] as $idToken) {
        $this->postJson('/api/auth/token/google', gtBody($idToken))
            ->assertStatus(401)
            ->assertJsonPath('code', 'GOOGLE_TOKEN_INVALID');
    }

    expect(User::count())->toBe(0)
        ->and(PersonalAccessToken::count())->toBe(0);
});

test('Google : e-mail NON vérifié par Google, nouvel e-mail → compte non vérifié, code envoyé ; après le code, le même ID token connecte', function () {
    Mail::fake();
    $key = gtKey('k1');
    gtFakeCerts($key);
    $idToken = gtToken($key, ['email_verified' => false]);

    $this->postJson('/api/auth/token/google', gtBody($idToken))
        ->assertStatus(403)
        ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED')
        ->assertJsonPath('data.email', 'awa.google@example.test');
    Mail::assertSent(RegistrationVerificationCode::class);
    $user = User::where('email', 'awa.google@example.test')->firstOrFail();
    expect($user->email_verified_at)->toBeNull()
        ->and($user->provider_id)->toBe('1098765432101234567890');

    $code = Cache::get(VerificationCodes::key('awa.google@example.test'))['code'];
    $this->postJson('/api/register/verify', ['email' => 'awa.google@example.test', 'code' => $code])->assertCreated();
    mtFresh();

    $this->postJson('/api/auth/token/google', gtBody($idToken))->assertCreated();
});

test('Google : e-mail NON vérifié par Google, compte Waelly vérifié non relié → 403 GOOGLE_EMAIL_NOT_VERIFIED, rien de modifié', function () {
    Mail::fake();
    $key = gtKey('k1');
    gtFakeCerts($key);
    $owner = mtOwner('G6');

    $this->postJson('/api/auth/token/google', gtBody(gtToken($key, ['email' => $owner->email, 'email_verified' => false])))
        ->assertStatus(403)
        ->assertJsonPath('code', 'GOOGLE_EMAIL_NOT_VERIFIED');

    expect($owner->fresh()->provider_id)->toBeNull()
        ->and(mtTokens($owner)->count())->toBe(0);
    Mail::assertNothingSent();
});

test('Google : e-mail NON vérifié par Google, compte Waelly non vérifié → code envoyé, compte non relié', function () {
    Mail::fake();
    $key = gtKey('k1');
    gtFakeCerts($key);
    $owner = mtOwner('G7', verified: false);

    $this->postJson('/api/auth/token/google', gtBody(gtToken($key, ['email' => $owner->email, 'email_verified' => false])))
        ->assertStatus(403)
        ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

    Mail::assertSent(RegistrationVerificationCode::class);
    expect($owner->fresh()->provider_id)->toBeNull()
        ->and(mtTokens($owner)->count())->toBe(0);
});

test('Google : membre d\'une équipe → 403 MEMBER_SOCIAL_LOGIN_BLOCKED (comme le web), compte non modifié', function () {
    $key = gtKey('k1');
    gtFakeCerts($key);
    $member = mtMember(mtOwner('G2'), ['email' => 'membre.google@example.test']);

    $this->postJson('/api/auth/token/google', gtBody(gtToken($key, ['email' => 'membre.google@example.test'])))
        ->assertStatus(403)
        ->assertJsonPath('code', 'MEMBER_SOCIAL_LOGIN_BLOCKED');

    expect($member->fresh()->provider_id)->toBeNull()
        ->and(mtTokens($member)->count())->toBe(0);
});

test('Google : e-mail vérifié par Google, compte Waelly non vérifié → marqué vérifié, entrée directe sans code (comme le web)', function () {
    Mail::fake();
    $key = gtKey('k1');
    gtFakeCerts($key);
    $owner = mtOwner('G3', verified: false);

    $this->postJson('/api/auth/token/google', gtBody(gtToken($key, ['email' => $owner->email])))
        ->assertCreated()
        ->assertJsonPath('data.user.id', $owner->id);

    Mail::assertNothingSent();
    expect($owner->fresh()->email_verified_at)->not->toBeNull()
        ->and($owner->fresh()->provider_id)->toBe('1098765432101234567890')
        ->and(mtTokens($owner)->count())->toBe(1);
});

test('Google : 6e appareil → le moins récemment utilisé est déconnecté ; même appareil → jeton remplacé', function () {
    $key = gtKey('k1');
    gtFakeCerts($key);
    $owner = mtOwner('G4');
    $idToken = gtToken($key, ['email' => $owner->email]);

    foreach (range(1, 5) as $n) {
        $this->travelTo(now()->subDays(10 - $n));
        $this->postJson('/api/auth/token', mtDevice($owner->email, 'Password123!', ['device_name' => "Téléphone {$n}"]))->assertCreated();
        $this->travelBack();
    }

    $deviceId = (string) Str::uuid();
    $response = $this->postJson('/api/auth/token/google', gtBody($idToken, ['device_id' => $deviceId, 'device_name' => 'Téléphone 6']))->assertCreated();
    expect(collect($response->json('data.revoked_devices'))->pluck('device_name')->all())->toBe(['Téléphone 1'])
        ->and(mtTokens($owner)->count())->toBe(5);

    $this->postJson('/api/auth/token/google', gtBody($idToken, ['device_id' => $deviceId, 'device_name' => 'Téléphone 6']))
        ->assertCreated()
        ->assertJsonPath('data.revoked_devices', []);
    expect(mtTokens($owner)->count())->toBe(5);
});

test('Google : certificats mis en cache, relus une fois si la clé est inconnue (rotation)', function () {
    $old = gtKey('ancienne');
    $new = gtKey('nouvelle');
    \Illuminate\Support\Facades\Http::fakeSequence(\App\Services\GoogleIdTokenVerifier::CERTS_URL)
        ->push(['keys' => [$old['jwk']]], 200, ['Cache-Control' => 'max-age=20000'])
        ->push(['keys' => [$old['jwk'], $new['jwk']]], 200, ['Cache-Control' => 'max-age=20000']);

    $this->postJson('/api/auth/token/google', gtBody(gtToken($old)))->assertCreated();
    mtFresh();
    $this->postJson('/api/auth/token/google', gtBody(gtToken($old)))->assertCreated();
    \Illuminate\Support\Facades\Http::assertSentCount(1);

    mtFresh();
    $this->postJson('/api/auth/token/google', gtBody(gtToken($new)))->assertCreated();
    \Illuminate\Support\Facades\Http::assertSentCount(2);
});

test('Google : non configuré ou certificats injoignables → 503 GOOGLE_UNAVAILABLE', function () {
    $key = gtKey('k1');
    config(['services.google.client_id' => null, 'services.google.mobile_client_ids' => []]);
    $this->postJson('/api/auth/token/google', gtBody(gtToken($key)))
        ->assertStatus(503)->assertJsonPath('code', 'GOOGLE_UNAVAILABLE');

    config(['services.google.client_id' => GT_WEB_CLIENT]);
    \Illuminate\Support\Facades\Http::fake([\App\Services\GoogleIdTokenVerifier::CERTS_URL => \Illuminate\Support\Facades\Http::response('', 500)]);
    $this->postJson('/api/auth/token/google', gtBody(gtToken($key)))
        ->assertStatus(503)->assertJsonPath('code', 'GOOGLE_UNAVAILABLE');
});

test('Google : connexion web (échange du code) — même rattachement via SocialAccounts, membre toujours refusé', function () {
    $owner = mtOwner('G5');
    $member = mtMember($owner, ['email' => 'membre.web@example.test']);

    $linked = \App\Services\SocialAccounts::resolve('google', 'sub-web', $owner->email, 'X Y', null);
    expect($linked->id)->toBe($owner->id)->and($owner->fresh()->provider_id)->toBe('sub-web');

    // Déjà relié : jamais réécrit.
    \App\Services\SocialAccounts::resolve('google', 'autre-sub', $owner->email, 'X Y', null);
    expect($owner->fresh()->provider_id)->toBe('sub-web');

    expect(fn () => \App\Services\SocialAccounts::resolve('google', 's', $member->email, 'M', null))
        ->toThrow(\RuntimeException::class, \App\Services\SocialAccounts::MEMBER_BLOCKED);
});

/*
|--------------------------------------------------------------------------
| F. POST /api/auth/token/facebook
|--------------------------------------------------------------------------
| Graph API de Facebook simulée (debug_token, /me) ; jeton « Limited Login »
| signé avec une clé de test dont la clé publique est servie comme JWKS.
*/

const FB_APP = '1234567890';

beforeEach(function () {
    config(['services.facebook.client_id' => FB_APP, 'services.facebook.client_secret' => 'secret-de-test']);
});

/** Nouvelles réponses simulées (un 2e Http::fake s'ajouterait APRÈS les premières). */
function fbResetHttp(): void
{
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
}

/** Graph API simulée : jeton valide pour [app], utilisateur [me]. */
function fbFakeGraph(array $me, string $app = FB_APP, bool $valid = true): void
{
    fbResetHttp();
    \Illuminate\Support\Facades\Http::fake([
        'graph.facebook.com/*/debug_token*' => \Illuminate\Support\Facades\Http::response(['data' => [
            'app_id' => $app, 'is_valid' => $valid, 'user_id' => $me['id'] ?? null, 'type' => 'USER',
        ]]),
        'graph.facebook.com/*/me*' => \Illuminate\Support\Facades\Http::response($me),
    ]);
}

function fbBody(array $token, array $overrides = []): array
{
    return array_merge($token, [
        'device_id' => (string) Str::uuid(),
        'device_name' => 'Pixel de Awa',
        'platform' => 'android',
        'app_version' => '1.0.0',
    ], $overrides);
}

function fbLimitedToken(array $key, array $claims = []): string
{
    return \Firebase\JWT\JWT::encode(array_merge([
        'iss' => 'https://www.facebook.com',
        'aud' => FB_APP,
        'sub' => '10229876543210',
        'email' => 'awa.fb@example.test',
        'name' => 'Awa Koné',
        'picture' => 'https://platform-lookaside.fbsbx.com/photo',
        'iat' => time(),
        'exp' => time() + 3600,
        'nonce' => 'n',
    ], $claims), $key['private'], 'RS256', $key['jwk']['kid']);
}

function fbFakeJwks(array $key): void
{
    \Illuminate\Support\Facades\Http::fake([
        \App\Services\FacebookTokenVerifier::LIMITED_JWKS_URL => \Illuminate\Support\Facades\Http::response(['keys' => [$key['jwk']]]),
    ]);
}

test('Facebook (Android) : jeton vérifié auprès de Facebook (notre App ID), compte créé comme sur le web', function () {
    fbFakeGraph(['id' => '10229876543210', 'name' => 'Awa Koné', 'email' => 'awa.fb@example.test', 'picture' => ['data' => ['url' => 'https://x.test/p.jpg']]]);

    $response = $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 'EAAB-jeton']))->assertCreated();

    $user = User::where('email', 'awa.fb@example.test')->firstOrFail();
    expect($user->provider)->toBe('facebook')
        ->and($user->provider_id)->toBe('10229876543210')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->first_name)->toBe('Awa');

    // L'App Secret ne sert qu'au serveur : jeton d'app pour debug_token, preuve pour /me.
    \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), '/debug_token')
        && $r['access_token'] === FB_APP.'|secret-de-test' && $r['input_token'] === 'EAAB-jeton');
    \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), '/me')
        && $r['appsecret_proof'] === hash_hmac('sha256', 'EAAB-jeton', 'secret-de-test'));

    mtFresh();
    $this->withToken($response->json('data.token'))->getJson('/api/user')->assertOk();
});

test('Facebook (Android) : jeton d\'une autre app, invalide ou refusé par Facebook → 401, aucun compte', function () {
    fbFakeGraph(['id' => '1', 'email' => 'x@example.test'], app: '999');
    $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 'autre-app']))
        ->assertStatus(401)->assertJsonPath('code', 'FACEBOOK_TOKEN_INVALID');

    fbFakeGraph(['id' => '1', 'email' => 'x@example.test'], valid: false);
    $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 'expire']))
        ->assertStatus(401)->assertJsonPath('code', 'FACEBOOK_TOKEN_INVALID');

    fbResetHttp();
    \Illuminate\Support\Facades\Http::fake(['graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['error' => ['message' => 'Invalid OAuth access token']], 400)]);
    $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 'faux']))
        ->assertStatus(401)->assertJsonPath('code', 'FACEBOOK_TOKEN_INVALID');

    expect(User::count())->toBe(0);
});

test('Facebook (iOS, Limited Login) : JWT vérifié (signature, audience, émetteur) → compte existant relié par e-mail', function () {
    $key = gtKey('fb1');
    fbFakeJwks($key);
    $owner = mtOwner('F1');

    $this->postJson('/api/auth/token/facebook', fbBody(['authentication_token' => fbLimitedToken($key, ['email' => $owner->email])], ['platform' => 'ios']))
        ->assertCreated()
        ->assertJsonPath('data.user.id', $owner->id);

    expect($owner->fresh()->provider)->toBe('facebook')
        ->and($owner->fresh()->provider_id)->toBe('10229876543210')
        ->and(User::count())->toBe(1);
});

test('Facebook (iOS, Limited Login) : autre clé, autre app, autre émetteur, expiré → 401', function () {
    $key = gtKey('fb1');
    $other = gtKey('fb1');
    fbFakeJwks($key);

    foreach ([
        fbLimitedToken($other),
        fbLimitedToken($key, ['aud' => '999']),
        fbLimitedToken($key, ['iss' => 'https://evil.example.test']),
        fbLimitedToken($key, ['iat' => time() - 7200, 'exp' => time() - 3600]),
    ] as $jwt) {
        $this->postJson('/api/auth/token/facebook', fbBody(['authentication_token' => $jwt], ['platform' => 'ios']))
            ->assertStatus(401)->assertJsonPath('code', 'FACEBOOK_TOKEN_INVALID');
    }
    expect(User::count())->toBe(0);
});

test('Facebook : compte déjà relié retrouvé par identifiant Facebook, même sans e-mail ou avec un autre e-mail', function () {
    $owner = mtOwner('F2');
    $owner->update(['provider' => 'facebook', 'provider_id' => '10229876543210']);

    fbFakeGraph(['id' => '10229876543210', 'name' => 'Awa']);
    $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 'sans-email']))
        ->assertCreated()->assertJsonPath('data.user.id', $owner->id);

    mtFresh();
    fbFakeGraph(['id' => '10229876543210', 'name' => 'Awa', 'email' => 'nouvelle.adresse@example.test']);
    $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 'autre-email']))
        ->assertCreated()->assertJsonPath('data.user.id', $owner->id);
    expect(User::count())->toBe(1);
});

test('Facebook : pas d\'e-mail partagé et aucun compte relié → 422 FACEBOOK_EMAIL_REQUIRED', function () {
    fbFakeGraph(['id' => '555', 'name' => 'Sans Email']);
    $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 't']))
        ->assertStatus(422)->assertJsonPath('code', 'FACEBOOK_EMAIL_REQUIRED');
    expect(User::count())->toBe(0);
});

test('Facebook : membre d\'une équipe (par e-mail ou déjà relié) → 403 MEMBER_SOCIAL_LOGIN_BLOCKED', function () {
    $owner = mtOwner('F3');
    $member = mtMember($owner, ['email' => 'membre.fb@example.test']);
    fbFakeGraph(['id' => '777', 'email' => 'membre.fb@example.test']);
    $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 't']))
        ->assertStatus(403)->assertJsonPath('code', 'MEMBER_SOCIAL_LOGIN_BLOCKED');

    $member->forceFill(['provider' => 'facebook', 'provider_id' => '888'])->save();
    fbFakeGraph(['id' => '888']);
    $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 't']))
        ->assertStatus(403)->assertJsonPath('code', 'MEMBER_SOCIAL_LOGIN_BLOCKED');
    expect(mtTokens($member)->count())->toBe(0);
});

test('Facebook : mêmes règles que /auth/token — 6e appareil, e-mail Waelly non vérifié marqué vérifié', function () {
    Mail::fake();
    $owner = mtOwner('F4', verified: false);
    fbFakeGraph(['id' => '4444', 'email' => $owner->email]);

    foreach (range(1, 5) as $n) {
        $this->travelTo(now()->subDays(10 - $n));
        $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 't'], ['device_name' => "Téléphone {$n}"]))->assertCreated();
        $this->travelBack();
        mtFresh();
    }
    expect($owner->fresh()->email_verified_at)->not->toBeNull();
    Mail::assertNothingSent();

    $response = $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 't'], ['device_name' => 'Téléphone 6']))->assertCreated();
    expect(collect($response->json('data.revoked_devices'))->pluck('device_name')->all())->toBe(['Téléphone 1'])
        ->and(mtTokens($owner)->count())->toBe(5);
});

test('Facebook : non configuré ou Facebook injoignable → 503 ; aucun jeton → 422', function () {
    config(['services.facebook.client_secret' => null]);
    $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 't']))
        ->assertStatus(503)->assertJsonPath('code', 'FACEBOOK_UNAVAILABLE');

    config(['services.facebook.client_secret' => 'secret-de-test']);
    fbResetHttp();
    \Illuminate\Support\Facades\Http::fake(['graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response('', 500)]);
    $this->postJson('/api/auth/token/facebook', fbBody(['access_token' => 't']))
        ->assertStatus(503)->assertJsonPath('code', 'FACEBOOK_UNAVAILABLE');

    $this->postJson('/api/auth/token/facebook', fbBody([]))->assertStatus(422);
});
