<?php

namespace Tests\Feature\Admin;

use App\Mail\AdminMessageMail;
use App\Models\Payment;
use App\Models\User;
use App\Models\UserAdminNote;
use App\Services\Extensions\Registries\ActivityFeedRegistry;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class UserAccountActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        file_put_contents(storage_path('installed.lock'), 'installed');
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('installed.lock'));
        parent::tearDown();
    }

    public function test_verification_email_is_resent_only_to_unverified_users(): void
    {
        Notification::fake();
        $unverified = User::factory()->create(['email_verified_at' => null]);
        $verified = User::factory()->create();

        $this->actingAs($this->admin)->post(route('admin.users.verification', $unverified))->assertSessionHas('success');
        Notification::assertSentTo($unverified, VerifyEmail::class);

        $this->actingAs($this->admin)->post(route('admin.users.verification', $verified))->assertSessionHas('error');
        Notification::assertNotSentTo($verified, VerifyEmail::class);
    }

    public function test_a_password_reset_link_is_emailed(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->actingAs($this->admin)->post(route('admin.users.password-reset', $user))->assertSessionHas('success');

        Notification::assertSentTo($user, ResetPassword::class);
        $this->assertDatabaseHas('activity_log', ['event' => 'user.password_reset_sent']);
    }

    public function test_two_factor_can_be_reset_for_a_user_who_lost_their_device(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => 'SECRET',
            'two_factor_recovery_codes' => ['a-b'],
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($this->admin)->post(route('admin.users.two-factor.reset', $user))->assertSessionHas('success');

        $user->refresh();
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertNull($user->two_factor_confirmed_at);
    }

    public function test_sign_out_everywhere_ends_sessions_remember_me_and_api_tokens(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-token']);
        $other = User::factory()->create();
        foreach ([[$user, 'a'], [$user, 'b'], [$other, 'c']] as [$owner, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        }
        $user->createToken('bot');

        $this->actingAs($this->admin)->post(route('admin.users.logout-everywhere', $user))->assertSessionHas('success');

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
        $this->assertNotSame('old-token', $user->refresh()->remember_token);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_staff_can_email_a_user_and_it_is_kept_as_a_note(): void
    {
        Mail::fake();
        $user = User::factory()->create();

        $this->actingAs($this->admin)->post(route('admin.users.email', $user), ['subject' => 'About your report', 'body' => 'Thanks, it is fixed.'])
            ->assertSessionHas('success');

        Mail::assertQueued(AdminMessageMail::class, fn (AdminMessageMail $m) => $m->hasTo($user->email) && $m->subjectLine === 'About your report');
        $this->assertTrue(UserAdminNote::where('user_id', $user->id)->where('body', 'like', '%About your report%')->exists());

        $this->actingAs($this->admin)->post(route('admin.users.email', $user), ['subject' => '', 'body' => ''])
            ->assertSessionHasErrors(['subject', 'body']);
    }

    public function test_members_cannot_use_the_actions(): void
    {
        $member = User::factory()->create();
        $target = User::factory()->create();

        foreach (['admin.users.verification', 'admin.users.password-reset', 'admin.users.two-factor.reset', 'admin.users.logout-everywhere', 'admin.users.email'] as $name) {
            $this->assertNotSame(200, $this->actingAs($member)->post(route($name, $target))->status());
        }
    }

    public function test_activity_merges_the_audit_log_payments_and_extensions(): void
    {
        $user = User::factory()->create();
        $this->actingAs($this->admin)->post(route('admin.users.notes.store', $user), ['body' => 'Watch this one']);
        Payment::create(['payable_type' => 'Gone\\Order', 'payable_id' => 1, 'user_id' => $user->id, 'gateway' => 'test',
            'amount' => 1250, 'currency' => 'EUR', 'status' => Payment::STATUS_PAID]);
        $feed = app(ActivityFeedRegistry::class);
        $feed->forUser('vote.cast', fn (User $u, int $limit) => [['text' => "Vote by {$u->id}", 'at' => now()->addMinute()]]);
        $feed->forUser('broken.one', fn () => throw new \RuntimeException('down'));

        $this->get(route('admin.users.show', $user))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('recentActivity.0.description', "Vote by {$user->id}")
            ->where('recentActivity.0.source', 'Vote')
            ->where('recentActivity', fn ($rows) => collect($rows)->contains('event', 'user.note_added')
                && collect($rows)->contains('description', 'Payment #1 (12.50 EUR)'))
            ->where('sessionsTracked', false));
    }
}
