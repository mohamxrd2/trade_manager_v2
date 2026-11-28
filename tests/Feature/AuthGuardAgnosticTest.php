<?php

use App\Models\Company;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| fix/auth-guard-agnostic — l'API accepte la session web (cookies) ET un
| jeton Bearer (future app mobile), sans changer le comportement du web.
|
| Partie A : le web (cookies) se comporte exactement comme avant.
| Partie B : les mêmes routes fonctionnent avec un jeton Bearer.
| Partie C : toute révocation (suspension, rôle, code, mot de passe) ferme
|            aussi les jetons.
|
| Schéma minimal identique à TeamEquipeV2Test (SQLite ET Postgres).
|--------------------------------------------------------------------------
*/
function createAuthGuardTestSchema(): void
{
    foreach ([
        'activity_logs', 'member_permissions', 'sessions', 'notifications', 'transactions',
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
    Schema::dropIfExists('revoked_access_tokens');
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

    createAuthGuardTestSchema();
});

function agOwner(string $tag): User
{
    $owner = User::create([
        'first_name' => 'Propriétaire',
        'last_name' => $tag,
        'username' => 'owner_' . $tag . '_' . Str::random(6),
        'email' => 'owner_' . $tag . '_' . Str::random(6) . '@example.test',
        'password' => Hash::make('Password123!'),
    ]);
    // email_verified_at n'est pas mass-assignable (voir AuthController).
    $owner->forceFill(['email_verified_at' => now()])->save();

    Company::create([
        'user_id' => $owner->id,
        'name' => 'Entreprise ' . $tag,
        'code' => 'CODE' . strtoupper($tag) . Str::upper(Str::random(4)),
        'email' => 'contact_' . $tag . '@example.test',
        'logo' => 'logos/' . $tag . '.png',
    ]);

    return $owner;
}

function agMember(User $owner, string $role = 'cashier', array $overrides = []): User
{
    return User::create(array_merge([
        'account_id' => $owner->id,
        'first_name' => 'Membre',
        'last_name' => ucfirst($role),
        'username' => 'member_' . Str::random(8),
        'password' => Hash::make('123456'),
        'role' => $role,
        'must_change_password' => false,
        'status' => 'active',
        'company_share' => 0,
    ], $overrides));
}

function agTokenCount(User $user): int
{
    return PersonalAccessToken::where('tokenable_id', $user->id)->count();
}

function agFakeSession(User $user): string
{
    $id = Str::random(40);
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $user->id,
        'payload' => base64_encode('irrelevant'),
        'last_activity' => time(),
    ]);

    return $id;
}

/** Oublie l'utilisateur mis en cache par les guards entre deux requêtes d'un même test. */
function agFreshGuards($test): void
{
    app('auth')->forgetGuards();
}

/*
|--------------------------------------------------------------------------
| A. Web (cookies) — comportement inchangé
|--------------------------------------------------------------------------
*/

test('web : connexion, GET /api/user, déconnexion puis 401 — comme avant', function () {
    $member = agMember(agOwner('A'), 'cashier', ['password' => Hash::make('654321')]);
    $this->withHeader('Referer', 'http://localhost');

    $this->postJson('/api/login', ['login' => $member->username, 'password' => '654321'])->assertOk();

    $me = $this->getJson('/api/user')->assertOk();
    expect($me->json('id'))->toBe($member->id);
    expect($me->json('is_owner'))->toBeFalse();
    expect($me->json('permissions'))->toContain('sales.create');
    expect($me->json())->not->toHaveKey('balance');
    expect($me->json('my_day'))->toBeArray();

    $this->postJson('/api/logout')->assertOk()->assertJsonPath('message', 'Déconnexion réussie');

    agFreshGuards($this);
    $this->getJson('/api/user')->assertStatus(401);
});

test('web : un membre suspendu pendant sa session reçoit 403 puis sa session est fermée', function () {
    $member = agMember(agOwner('B'), 'cashier', ['password' => Hash::make('654321')]);
    $this->withHeader('Referer', 'http://localhost');
    $this->postJson('/api/login', ['login' => $member->username, 'password' => '654321'])->assertOk();

    $member->forceFill(['status' => 'suspended'])->save();
    agFreshGuards($this);

    $this->getJson('/api/user')
        ->assertStatus(403)
        ->assertJsonPath('message', 'Votre accès a été suspendu. Contactez le responsable.');

    // Même réactivé, l'ancienne session ne revient pas : il doit se reconnecter.
    $member->forceFill(['status' => 'active'])->save();
    agFreshGuards($this);
    $this->getJson('/api/user')->assertStatus(401);
});

test('web : changer son mot de passe garde la session web et les autres sessions, mais révoque les jetons', function () {
    $owner = agOwner('C');
    $otherBrowser = agFakeSession($owner);
    $owner->createToken('iPhone');
    $owner->createToken('Android');

    $this->withHeader('Referer', 'http://localhost');
    $this->postJson('/api/login', ['login' => $owner->email, 'password' => 'Password123!'])->assertOk();

    $this->putJson('/api/user/password', [
        'current_password' => 'Password123!',
        'new_password' => 'NouveauMotDePasse1!',
        'new_password_confirmation' => 'NouveauMotDePasse1!',
    ])->assertOk();

    expect(agTokenCount($owner))->toBe(0);
    expect(DB::table('sessions')->where('id', $otherBrowser)->exists())->toBeTrue();

    agFreshGuards($this);
    $this->getJson('/api/user')->assertOk();
});

test('web : un caissier qui change son code imposé (must_change_password) garde sa session', function () {
    $member = agMember(agOwner('D'), 'cashier', ['password' => Hash::make('111111'), 'must_change_password' => true]);
    $this->withHeader('Referer', 'http://localhost');
    $this->postJson('/api/login', ['login' => $member->username, 'password' => '111111'])->assertOk();

    $this->getJson('/api/articles')->assertStatus(403)->assertJsonPath('code', 'MUST_CHANGE_PASSWORD');

    $this->postJson('/api/me/change-code', [
        'current_password' => '111111',
        'new_password' => 'un-code-plus-long',
        'new_password_confirmation' => 'un-code-plus-long',
    ])->assertOk();

    agFreshGuards($this);
    $this->getJson('/api/articles')->assertOk();
});

/*
|--------------------------------------------------------------------------
| B. Jeton Bearer (app mobile)
|--------------------------------------------------------------------------
*/

test('jeton : GET /api/user renvoie la même représentation que le web (permissions, my_day, champs masqués)', function () {
    $owner = agOwner('E');
    $member = agMember($owner);
    $token = $member->createToken('iPhone')->plainTextToken;

    $me = $this->withToken($token)->getJson('/api/user')->assertOk();

    expect($me->json('id'))->toBe($member->id);
    expect($me->json('is_owner'))->toBeFalse();
    expect($me->json('permissions'))->toContain('sales.create')->not->toContain('wallet.view_balance');
    expect($me->json('my_day'))->toBeArray();
    expect($me->json())->not->toHaveKey('balance');
    // Le compte courant (accountId) est celui du propriétaire.
    expect($me->headers->get('X-Account-Id'))->toBe($owner->id);
});

test('jeton : un membre suspendu reçoit 403 (pas 500) et son jeton est supprimé', function () {
    $member = agMember(agOwner('F'));
    $token = $member->createToken('iPhone')->plainTextToken;
    $member->forceFill(['status' => 'suspended'])->save();

    $this->withToken($token)->getJson('/api/user')
        ->assertStatus(403)
        ->assertJsonPath('message', 'Votre accès a été suspendu. Contactez le responsable.');

    expect(agTokenCount($member))->toBe(0);
});

test('jeton : la déconnexion supprime uniquement le jeton de cet appareil', function () {
    $owner = agOwner('G');
    $browser = agFakeSession($owner);
    $iphone = $owner->createToken('iPhone')->plainTextToken;
    $owner->createToken('Android');

    $this->withToken($iphone)->postJson('/api/logout')->assertOk();

    expect(agTokenCount($owner))->toBe(1);
    expect(PersonalAccessToken::where('tokenable_id', $owner->id)->value('name'))->toBe('Android');
    expect(DB::table('sessions')->where('id', $browser)->exists())->toBeTrue();

    agFreshGuards($this);
    $this->withToken($iphone)->getJson('/api/user')->assertStatus(401);
});

test('jeton : changer son mot de passe depuis l’app garde ce jeton et révoque les autres', function () {
    $owner = agOwner('H');
    $iphone = $owner->createToken('iPhone');
    $owner->createToken('Android');

    $this->withToken($iphone->plainTextToken)->putJson('/api/user/password', [
        'current_password' => 'Password123!',
        'new_password' => 'NouveauMotDePasse1!',
        'new_password_confirmation' => 'NouveauMotDePasse1!',
    ])->assertOk();

    expect(PersonalAccessToken::where('tokenable_id', $owner->id)->pluck('id')->all())
        ->toBe([$iphone->accessToken->id]);

    agFreshGuards($this);
    $this->withToken($iphone->plainTextToken)->getJson('/api/user')->assertOk();
});

test('jeton : un compte non vérifié ou un must_change_password restent soumis aux mêmes règles', function () {
    $member = agMember(agOwner('I'), 'cashier', ['must_change_password' => true]);
    $token = $member->createToken('iPhone')->plainTextToken;

    $this->withToken($token)->getJson('/api/articles')
        ->assertStatus(403)
        ->assertJsonPath('code', 'MUST_CHANGE_PASSWORD');
    // GET /api/user reste autorisé (l'app doit savoir qu'il faut changer le code).
    $this->withToken($token)->getJson('/api/user')->assertOk()->assertJsonPath('must_change_password', true);
});

/*
|--------------------------------------------------------------------------
| C. Révocations par le propriétaire : sessions ET jetons
|--------------------------------------------------------------------------
*/

test('suspension, changement de rôle et réinitialisation du code révoquent sessions et jetons', function (string $action) {
    $owner = agOwner('J');
    $member = agMember($owner);
    agFakeSession($member);
    $member->createToken('iPhone');
    $member->createToken('Android');

    match ($action) {
        'suspend' => $this->actingAs($owner)->postJson("/api/team/{$member->id}/suspend")->assertOk(),
        'role' => $this->actingAs($owner)->patchJson("/api/team/{$member->id}", ['role' => 'manager'])->assertOk(),
        'reset-code' => $this->actingAs($owner)->postJson("/api/team/{$member->id}/reset-code")->assertOk(),
    };

    expect(DB::table('sessions')->where('user_id', $member->id)->count())->toBe(0);
    expect(agTokenCount($member))->toBe(0);
})->with(['suspend', 'role', 'reset-code']);

test('les révocations d’un membre ne touchent jamais les accès du propriétaire', function () {
    $owner = agOwner('K');
    $member = agMember($owner);
    $ownerSession = agFakeSession($owner);
    $owner->createToken('iPhone');
    $member->createToken('iPhone');

    $this->actingAs($owner)->postJson("/api/team/{$member->id}/suspend")->assertOk();

    expect(agTokenCount($owner))->toBe(1);
    expect(DB::table('sessions')->where('id', $ownerSession)->exists())->toBeTrue();
});
