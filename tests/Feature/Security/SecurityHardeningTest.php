<?php

namespace Tests\Feature\Security;

use App\Models\ConnectedAccount;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Services\SettingsService;
use Database\Seeders\CorePermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Socialite\Contracts\Provider as SocialiteProvider;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        @mkdir(storage_path(), 0755, true);
        file_put_contents(storage_path('installed.lock'), 'installed');
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('installed.lock'));
        parent::tearDown();
    }

    // ── EnsureNotBanned ───────────────────────────────────────────────────────

    public function test_banned_web_user_is_logged_out_on_next_request(): void
    {
        $user = User::factory()->create(['banned_at' => now()]);

        $this->actingAs($user)
            ->get(route('account.index'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_banned_api_user_receives_403_json(): void
    {
        $user = User::factory()->create(['banned_at' => now()]);
        $token = $user->createToken('test', ['notifications:read'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/notifications')
            ->assertStatus(403)
            ->assertJson(['message' => 'This account has been banned.']);
    }

    public function test_service_account_token_passes_ensure_not_banned_middleware(): void
    {
        $account = ServiceAccount::factory()->create();
        $token = $account->createToken('bot', ['notifications:read'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/notifications')
            ->assertOk();
    }

    // ── Payment webhooks (fail-closed + terminal state guards) ────────────────

    public function test_disabled_payment_gateway_webhooks_return_404(): void
    {
        config()->set('payments.gateways.paypal.enabled', false);
        config()->set('payments.gateways.revolut.enabled', false);
        config()->set('payments.gateways.crypto.enabled', false);

        foreach (['paypal', 'revolut', 'crypto'] as $gateway) {
            $this->postJson("/api/payments/webhook/{$gateway}", ['event' => 'ORDER_COMPLETED'])
                ->assertStatus(404);
        }
    }

    public function test_enabled_revolut_and_crypto_webhooks_fail_closed_without_valid_signature(): void
    {
        config()->set('payments.gateways.revolut.enabled', true);
        config()->set('payments.gateways.revolut.webhook_secret', '');
        config()->set('payments.gateways.crypto.enabled', true);
        config()->set('payments.gateways.crypto.webhook_secret', '');

        $this->postJson('/api/payments/webhook/revolut', ['event' => 'ORDER_COMPLETED', 'order_id' => 'rev_1'])
            ->assertStatus(400);

        $this->postJson('/api/payments/webhook/crypto', ['event' => ['type' => 'charge:confirmed', 'data' => ['id' => 'cc_1']]])
            ->assertStatus(400);

        config()->set('payments.gateways.revolut.webhook_secret', 'whsec_test_revolut');
        $this->postJson('/api/payments/webhook/revolut', ['event' => 'ORDER_COMPLETED', 'order_id' => 'rev_1'], [
            'Revolut-Request-Timestamp' => (string) time(),
            'Revolut-Signature' => 'v1=0000000000000000000000000000000000000000000000000000000000000000',
        ])->assertStatus(400);
    }

    public function test_terminal_payment_states_cannot_be_reverted_by_delayed_webhooks(): void
    {
        Queue::fake();

        $revolutSecret = 'whsec_revolut_secret';
        $stripeSecret = 'whsec_stripe_secret';
        config()->set('payments.gateways.revolut.enabled', true);
        config()->set('payments.gateways.revolut.webhook_secret', $revolutSecret);
        config()->set('payments.gateways.stripe.enabled', true);
        config()->set('payments.gateways.stripe.webhook_secret', $stripeSecret);

        $user = User::factory()->create();
        $refunded = Payment::create([
            'payable_type' => User::class,
            'payable_id' => $user->id,
            'user_id' => $user->id,
            'gateway' => 'revolut',
            'external_id' => 'rev_refunded_1',
            'amount' => 1000,
            'currency' => 'EUR',
            'status' => Payment::STATUS_REFUNDED,
        ]);

        $paid = Payment::create([
            'payable_type' => User::class,
            'payable_id' => $user->id,
            'user_id' => $user->id,
            'gateway' => 'stripe',
            'external_id' => 'pi_paid_1',
            'amount' => 1000,
            'currency' => 'EUR',
            'status' => Payment::STATUS_PAID,
        ]);

        // Signed Revolut ORDER_COMPLETED must not revert an already-refunded payment.
        $revolutRaw = json_encode(['event' => 'ORDER_COMPLETED', 'order' => ['id' => 'rev_refunded_1', 'order_amount' => ['value' => 1000, 'currency' => 'EUR']]], JSON_THROW_ON_ERROR);
        $ts = (string) time();
        $revolutSig = 'v1='.hash_hmac('sha256', "v1.{$ts}.{$revolutRaw}", $revolutSecret);

        $this->call('POST', '/api/payments/webhook/revolut', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_REVOLUT_REQUEST_TIMESTAMP' => $ts,
            'HTTP_REVOLUT_SIGNATURE' => $revolutSig,
        ], $revolutRaw)->assertOk();
        $this->assertSame(Payment::STATUS_REFUNDED, $refunded->fresh()->status);

        // Signed Stripe payment_intent.payment_failed must not overwrite an already-paid payment.
        $stripeRaw = json_encode([
            'id' => 'evt_failed_1',
            'type' => 'payment_intent.payment_failed',
            'data' => ['object' => ['id' => 'pi_paid_1', 'amount' => 1000, 'currency' => 'eur']],
        ], JSON_THROW_ON_ERROR);
        $stripeSig = "t={$ts},v1=".hash_hmac('sha256', "{$ts}.{$stripeRaw}", $stripeSecret);

        $this->call('POST', '/api/payments/webhook/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $stripeSig,
        ], $stripeRaw)->assertOk();
        $this->assertSame(Payment::STATUS_PAID, $paid->fresh()->status);
    }

    // ── RBAC escalation & impersonation guards ────────────────────────────────

    public function test_non_super_admin_cannot_manage_super_admin_or_escalate_roles(): void
    {
        (new CorePermissionsSeeder)->run();

        $staff = User::factory()->create(['is_admin' => false]);
        $staffRole = Role::create(['name' => 'Staff', 'slug' => 'staff-mod', 'color' => '#ffffff', 'icon' => 'Shield']);
        $staffRole->permissions()->sync(
            Permission::whereIn('slug', ['admin.access', 'users.view', 'users.edit', 'users.delete', 'roles.view', 'roles.edit', 'roles.create'])->pluck('id'),
        );
        $staff->roles()->attach($staffRole);

        $superAdmin = User::factory()->create(['is_admin' => true]);

        // Cannot modify or delete a super administrator.
        $this->actingAs($staff)
            ->put(route('admin.users.update', $superAdmin), [
                'name' => 'Hijacked',
                'email' => $superAdmin->email,
                'is_admin' => false,
                'is_banned' => true,
            ])
            ->assertForbidden();

        $this->actingAs($staff)
            ->delete(route('admin.users.destroy', $superAdmin))
            ->assertForbidden();

        // Cannot edit a system role.
        $systemRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner-sys',
            'color' => '#ff0000',
            'icon' => 'Crown',
            'is_system' => true,
        ]);

        $this->actingAs($staff)
            ->put(route('admin.roles.update', $systemRole), [
                'name' => 'Owner',
                'slug' => 'owner-sys',
                'color' => '#ff0000',
                'icon' => 'Crown',
                'permissions' => ['admin.access'],
            ])
            ->assertForbidden();

        // Cannot grant a permission they do not themselves hold.
        $this->actingAs($staff)
            ->post(route('admin.roles.store'), [
                'name' => 'Escalated',
                'slug' => 'escalated-role',
                'color' => '#00ff00',
                'icon' => 'Shield',
                'permissions' => ['settings.edit'],
            ])
            ->assertForbidden();
    }

    public function test_admin_cannot_impersonate_staff_member_with_admin_access(): void
    {
        (new CorePermissionsSeeder)->run();

        $admin = User::factory()->create(['is_admin' => true]);
        $staff = User::factory()->create(['is_admin' => false]);
        $staffRole = Role::create(['name' => 'Moderator', 'slug' => 'mod-impersonate', 'color' => '#ffffff', 'icon' => 'Shield']);
        $staffRole->permissions()->sync(Permission::whereIn('slug', ['admin.access'])->pluck('id'));
        $staff->roles()->attach($staffRole);

        $this->actingAs($admin)
            ->post(route('admin.users.impersonate', $staff))
            ->assertForbidden();
    }

    // ── SocialAuth refuses silent email auto-linking ──────────────────────────

    public function test_oauth_callback_refuses_silent_email_auto_linking(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('oauth_enabled', '1');
        $settings->set('oauth_discord_enabled', '1');
        $settings->set('oauth_discord_client_id', 'client-id');
        $settings->set('oauth_discord_client_secret', 'client-secret');

        $victim = User::factory()->create(['email' => 'victim@example.com']);

        $socialUser = Mockery::mock(SocialiteUser::class);
        $socialUser->shouldReceive('getId')->andReturn('discord-99999');
        $socialUser->shouldReceive('getEmail')->andReturn('victim@example.com');
        $socialUser->shouldReceive('getName')->andReturn('Attacker');
        $socialUser->shouldReceive('getNickname')->andReturn('attacker');
        $socialUser->shouldReceive('getAvatar')->andReturn(null);

        $provider = Mockery::mock(SocialiteProvider::class);
        $provider->shouldReceive('user')->andReturn($socialUser);
        Socialite::shouldReceive('driver')->with('discord')->andReturn($provider);

        $this->get(route('oauth.discord.callback'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->assertGuest();
        $this->assertFalse(
            ConnectedAccount::where('user_id', $victim->id)->where('provider', 'discord')->exists(),
        );
    }

    // ── 2FA TOTP replay protection ────────────────────────────────────────────

    public function test_totp_code_cannot_be_replayed_within_60_seconds(): void
    {
        $user = User::factory()->create([
            'two_factor_secret' => 'BASE32SECRET3232',
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ]);

        $mock = Mockery::mock(Google2FA::class);
        $mock->shouldReceive('verifyKey')->with('BASE32SECRET3232', '654321')->andReturn(true);
        $this->app->instance(Google2FA::class, $mock);

        // First use succeeds.
        $this->withSession(['2fa_user_id' => $user->id])
            ->post(route('auth.2fa.verify'), ['code' => '654321'])
            ->assertRedirect(route('account.index'));
        $this->assertAuthenticatedAs($user);

        // Log out and attempt to replay the exact same code.
        $this->post(route('logout'));
        $this->assertGuest();

        $this->withSession(['2fa_user_id' => $user->id])
            ->post(route('auth.2fa.verify'), ['code' => '654321'])
            ->assertSessionHasErrors('code');
        $this->assertGuest();
    }
}
