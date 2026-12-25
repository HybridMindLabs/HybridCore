<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Mail\AccountBannedMail;
use App\Mail\AdminMessageMail;
use App\Models\ActivityLog;
use App\Models\ContentReport;
use App\Models\LoginHistory;
use App\Models\NewsComment;
use App\Models\Payment;
use App\Models\Role;
use App\Models\ServerReview;
use App\Models\User;
use App\Models\UserAchievement;
use App\Models\UserAdminNote;
use App\Services\ActivityLogService;
use App\Services\Extensions\Registries\ActivityFeedRegistry;
use App\Services\Extensions\Registries\HookRegistry;
use App\Support\Csv;
use App\Support\Hooks;
use App\Support\UserAgent;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserController extends Controller
{
    public function __construct(
        private readonly ActivityLogService $activity,
        private readonly ActivityFeedRegistry $activityFeed,
        private readonly HookRegistry $hooks,
    ) {}

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $sort = in_array($request->query('sort'), ['name', 'created_at', 'last_seen_at'], true) ? $request->query('sort') : 'created_at';
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';

        $users = User::with('roles')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->orderBy($sort, $dir)
            ->orderBy('id', $dir)
            ->paginate($this->perPage($request, 15))
            ->withQueryString()
            ->through(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'is_admin' => $user->is_admin,
                'banned' => $user->isBanned(),
                'locked_out' => $user->isLockedOut(),
                'verified' => ! is_null($user->email_verified_at),
                'role' => $user->primaryRole()?->only('name', 'slug', 'color', 'icon'),
                'roles_count' => $user->roles->count(),
                'created_at' => $user->created_at?->toDateString(),
                'last_seen_at' => $user->last_seen_at?->diffForHumans(),
            ]);

        $agg = User::query()->selectRaw(
            'COUNT(*) AS total, '
            .'SUM(CASE WHEN banned_at IS NULL THEN 1 ELSE 0 END) AS active, '
            .'SUM(CASE WHEN banned_at IS NOT NULL THEN 1 ELSE 0 END) AS banned, '
            .'SUM(CASE WHEN is_admin = 1 THEN 1 ELSE 0 END) AS admins, '
            .'SUM(CASE WHEN email_verified_at IS NULL THEN 1 ELSE 0 END) AS unverified'
        )->first();

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'filters' => ['search' => $search, 'sort' => $sort, 'dir' => $dir],
            'stats' => [
                'total' => (int) ($agg?->getAttribute('total') ?? 0),
                'active' => (int) ($agg?->getAttribute('active') ?? 0),
                'banned' => (int) ($agg?->getAttribute('banned') ?? 0),
                'admins' => (int) ($agg?->getAttribute('admins') ?? 0),
                'unverified' => (int) ($agg?->getAttribute('unverified') ?? 0),
            ],
        ]);
    }

    /** 360° detail view — everything an admin needs about one user in one place. */
    public function show(User $user): Response
    {
        $user->load('roles', 'connectedAccounts', 'achievements');

        $commentsCount = NewsComment::where('user_id', $user->id)->count();
        $reviewsCount = ServerReview::where('user_id', $user->id)->count();

        $reportsAgainst = ContentReport::where(function ($q) use ($user) {
            $q->where(fn ($sub) => $sub
                ->where('reportable_type', NewsComment::class)
                ->whereIn('reportable_id', NewsComment::where('user_id', $user->id)->select('id')))
                ->orWhere(fn ($sub) => $sub
                    ->where('reportable_type', ServerReview::class)
                    ->whereIn('reportable_id', ServerReview::where('user_id', $user->id)->select('id')));
        });

        return Inertia::render('Admin/Users/Show', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'banner' => $user->banner,
                'bio' => $user->bio,
                'location' => $user->location,
                'is_admin' => $user->is_admin,
                'banned' => $user->isBanned(),
                'verified' => ! is_null($user->email_verified_at),
                'two_factor' => $user->two_factor_confirmed_at !== null,
                'passkeys' => $user->webauthnCredentials()->count(),
                'online' => $user->isOnline(),
                'role' => $user->primaryRole()?->only('name', 'slug', 'color', 'icon'),
                'roles' => $user->roles->map(fn (Role $r) => $r->only('name', 'slug', 'color', 'icon')),
                'created_at' => $user->created_at?->toDayDateTimeString(),
                'last_seen_at' => $user->last_seen_at?->diffForHumans(),
            ],
            'stats' => [
                'comments' => $commentsCount,
                'reviews' => $reviewsCount,
                'followers' => $user->followers()->count(),
                'following' => $user->following()->count(),
                'achievements' => $user->achievements->count(),
                'favourites' => $user->favouriteServers()->count(),
                'reports_against' => $reportsAgainst->count(),
                'reports_filed' => ContentReport::where('reporter_id', $user->id)->count(),
            ],
            'connectedAccounts' => $user->connectedAccounts->map(fn ($a) => [
                'provider' => $a->provider,
                'created_at' => $a->created_at?->toDateString(),
            ]),
            'achievements' => $user->achievements->sortByDesc('awarded_at')->values()->map(fn (UserAchievement $a) => [
                'slug' => $a->slug,
                'earned_at' => $a->awarded_at->toDateString(),
            ]),
            'recentComments' => NewsComment::with('article:id,title,slug')
                ->where('user_id', $user->id)->latest()->limit(5)->get()
                ->map(fn (NewsComment $c) => [
                    'id' => $c->id,
                    'body' => Str::limit($c->body, 120),
                    'article_title' => $c->article?->title,
                    'article_slug' => $c->article?->slug,
                    'created_at' => $c->created_at?->diffForHumans(),
                ]),
            'recentReviews' => ServerReview::with('server:id,name')
                ->where('user_id', $user->id)->latest()->limit(5)->get()
                ->map(fn (ServerReview $r) => [
                    'id' => $r->id,
                    'rating' => $r->rating,
                    'body' => Str::limit((string) $r->body, 120),
                    'server_name' => $r->server?->name,
                    'created_at' => $r->created_at?->diffForHumans(),
                ]),
            'recentActivity' => $this->activityTimeline($user),
            'sessionsTracked' => config('session.driver') === 'database',
            'loginHistory' => $user->loginHistories()->latest()->limit(10)->get()
                ->map(fn (LoginHistory $login) => [
                    'ip' => $login->ip_address,
                    'country' => $login->country,
                    'city' => $login->city,
                    'user_agent' => Str::limit((string) $login->user_agent, 80),
                    'created_at' => $login->created_at?->toDayDateTimeString(),
                ]),
            'sessions' => DB::table('sessions')
                ->where('user_id', $user->id)
                ->orderByDesc('last_activity')
                ->get()
                ->map(fn ($session) => [
                    'id' => $session->id,
                    'ip_address' => $session->ip_address,
                    'last_activity' => $session->last_activity,
                    'device' => UserAgent::parse($session->user_agent ?? ''),
                ]),
            'notes' => UserAdminNote::with('author:id,name')
                ->where('user_id', $user->id)->latest()->get()
                ->map(fn (UserAdminNote $note) => [
                    'id' => $note->id,
                    'body' => $note->body,
                    'author' => $note->author?->name ?? 'Deleted admin',
                    'created_at' => $note->created_at?->toDayDateTimeString(),
                ]),
        ]);
    }

    public function storeNote(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);

        UserAdminNote::create([
            'user_id' => $user->id,
            'author_id' => $request->user()->id,
            'body' => $data['body'],
        ]);

        $this->activity->log('user.note_added', "Added admin note on {$user->email}", $user);

        return back()->with('success', 'Note added.');
    }

    public function destroyNote(User $user, UserAdminNote $note): RedirectResponse
    {
        abort_unless($note->user_id === $user->id, 404);

        $note->delete();

        $this->activity->log('user.note_deleted', "Deleted admin note on {$user->email}", $user);

        return back()->with('success', 'Note deleted.');
    }

    /** Lifts a failed-login lockout early — the lock also expires on its own once locked_until passes. */
    public function unlock(Request $request, User $user): RedirectResponse
    {
        $this->assertCanManageTarget($request->user(), $user);

        $user->forceFill(['failed_login_attempts' => 0, 'locked_until' => null])->save();

        $this->activity->log('user.unlocked', "Lifted the login lockout on {$user->email}", $user);

        return back()->with('success', 'Account unlocked.');
    }

    /**
     * What the user did and what was done to their account, newest first:
     * the audit log (as actor or as subject) merged with payments and whatever
     * enabled extensions report for them (orders, posts, sign-ups...).
     *
     * @return array<int, array{event: string, description: ?string, source: string, url: ?string, created_at: ?string}>
     */
    private function activityTimeline(User $user): array
    {
        $logs = ActivityLog::with('causer')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('causer_type', User::class)->where('causer_id', $user->id))
                ->orWhere(fn ($q) => $q->where('subject_type', User::class)->where('subject_id', $user->id)))
            ->latest()->limit(25)->get()
            ->map(function (ActivityLog $log) use ($user) {
                $byOther = $log->causer_id !== null && ! ($log->causer_type === User::class && (int) $log->causer_id === $user->id);

                return [
                    'event' => $log->event,
                    'description' => $log->description,
                    'source' => $byOther ? 'By '.($log->causer?->getAttribute('username') ?? 'admin') : 'Account',
                    'url' => null,
                    'at' => $log->created_at,
                ];
            });

        $extensions = collect($this->activityFeed->collectForUser($user, 10))
            ->filter(fn (array $row) => ($row['at'] ?? null) instanceof CarbonInterface && is_string($row['text'] ?? null))
            ->map(fn (array $row) => [
                'event' => (string) $row['type'],
                'description' => $row['text'],
                'source' => str((string) $row['type'])->before('.')->headline()->toString(),
                'url' => is_string($row['url'] ?? null) ? $row['url'] : null,
                'at' => $row['at'],
            ]);

        // Covers the shop, donations and subscriptions: they all pay through the
        // core ledger. A payable whose extension is off cannot be loaded.
        $payments = collect();
        if (request()->user()?->can('payments.view')) {
            $paymentRows = Payment::where('user_id', $user->id)->latest()->limit(10)->get();
            $paymentRows
                ->filter(fn (Payment $p) => $p->payable_type !== '' && class_exists($p->payable_type))
                ->load('payable');

            $payments = $paymentRows->map(fn (Payment $payment) => [
                'event' => 'payment.'.$payment->status,
                'description' => rescue(fn () => $payment->description(), "Payment #{$payment->id}", report: false)
                    .' ('.number_format($payment->amount / 100, 2).' '.$payment->currency.')',
                'source' => 'Payments',
                'url' => null,
                'at' => $payment->created_at,
            ]);
        }

        return $logs->concat($extensions)->concat($payments)
            ->sortByDesc(fn (array $r) => $r['at']?->getTimestamp() ?? 0)
            ->take(30)
            ->map(fn (array $r) => [...collect($r)->except('at')->all(), 'created_at' => $r['at']?->diffForHumans()])
            ->values()->all();
    }

    /** Ends one of this user's active sessions — e.g. a compromised account still logged in elsewhere. */
    public function revokeSession(Request $request, User $user, string $session): RedirectResponse
    {
        $this->assertCanManageTarget($request->user(), $user);

        DB::table('sessions')->where('id', $session)->where('user_id', $user->id)->delete();

        $this->activity->log('user.session_revoked', "Revoked an active session for {$user->email}", $user);

        return back()->with('success', 'Session revoked.');
    }

    /** Sends the email-verification link again, for someone who never got or lost it. */
    public function resendVerification(User $user): RedirectResponse
    {
        if ($user->hasVerifiedEmail()) {
            return back()->with('error', 'This email address is already verified.');
        }

        $user->sendEmailVerificationNotification();
        $this->activity->log('user.verification_resent', "Resent the verification email to {$user->email}", $user);

        return back()->with('success', "Verification email sent to {$user->email}.");
    }

    /**
     * Emails the user the same reset link as "Forgot password". Staff never see
     * or choose the new password.
     */
    public function sendPasswordReset(Request $request, User $user): RedirectResponse
    {
        $this->assertCanManageTarget($request->user(), $user);

        $status = Password::broker()->sendResetLink(['email' => $user->email]);

        if ($status !== Password::RESET_LINK_SENT) {
            // RESET_THROTTLED: one was sent moments ago.
            return back()->with('error', __($status));
        }

        $this->activity->log('user.password_reset_sent', "Sent a password reset link to {$user->email}", $user);

        return back()->with('success', "Password reset link sent to {$user->email}.");
    }

    /**
     * For a user who lost the device holding their second factor: removes the
     * authenticator app, its recovery codes and any passkeys. The password
     * still works, and they can set up two-factor again after signing in.
     */
    public function resetTwoFactor(Request $request, User $user): RedirectResponse
    {
        $this->assertCanManageTarget($request->user(), $user);

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
        $passkeys = $user->webauthnCredentials()->delete();

        $this->activity->log('user.two_factor_reset', "Reset two-factor authentication for {$user->email} ({$passkeys} passkey(s) removed)", $user);

        return back()->with('success', 'Two-factor authentication reset.');
    }

    /**
     * Signs the user out on every device: their sessions, the remember-me
     * cookie (a new token makes the old cookie worthless) and API tokens.
     */
    public function logoutEverywhere(Request $request, User $user): RedirectResponse
    {
        $this->assertCanManageTarget($request->user(), $user);

        $sessions = DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->forceFill(['remember_token' => Str::random(60)])->save();
        $tokens = $user->tokens()->delete();

        $this->activity->log('user.logged_out_everywhere', "Signed {$user->email} out everywhere ({$sessions} session(s), {$tokens} API token(s))", $user);

        return back()->with('success', 'Signed out on every device.');
    }

    /** A message from staff to this user, sent through the site's mailer and kept as a note. */
    public function sendEmail(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        Mail::to($user->email, $user->name)->queue(new AdminMessageMail($user, $data['subject'], $data['body']));

        UserAdminNote::create([
            'user_id' => $user->id,
            'author_id' => $request->user()->id,
            'body' => "Emailed \"{$data['subject']}\":\n\n{$data['body']}",
        ]);
        $this->activity->log('user.emailed', "Emailed {$user->email}: {$data['subject']}", $user);

        return back()->with('success', "Email sent to {$user->email}.");
    }

    public function create(): Response
    {
        return Inertia::render('Admin/Users/Create', [
            'roles' => Role::orderBy('sort')->get(['id', 'name', 'slug', 'color', 'icon']),
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $actor = $request->user();
        $data = $request->validated();

        $requestedAdmin = (bool) ($data['is_admin'] ?? false);
        if ($requestedAdmin && ! $actor->is_admin) {
            abort(403, 'Only super administrators can grant super administrator privileges.');
        }

        $requestedRoles = $data['roles'] ?? [];
        if ($requestedRoles !== []) {
            $this->assertCanAssignRoles($actor, $requestedRoles);
        }

        $base = preg_replace('/[^a-z0-9_-]/i', '', strtolower(explode(' ', $data['name'])[0])) ?: 'user';
        $username = $base;
        $i = 2;
        while (User::where('username', $username)->exists()) {
            $username = $base.'_'.$i++;
        }

        $user = User::create([
            'name' => $data['name'],
            'username' => $username,
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'password_set_at' => now(),
            'is_admin' => $requestedAdmin,
        ]);

        $this->syncRoles($user, $requestedRoles, $data['primary_role'] ?? null);

        return redirect()->route('admin.users.index')
            ->with('success', "User {$user->name} created.");
    }

    public function edit(Request $request, User $user): Response
    {
        $this->assertCanManageTarget($request->user(), $user);

        $user->load('roles');

        return Inertia::render('Admin/Users/Edit', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'is_admin' => $user->is_admin,
                'banned' => $user->isBanned(),
                'verified' => ! is_null($user->email_verified_at),
                'roles' => $user->roles->pluck('slug'),
                'primary_role' => $user->primaryRole()?->slug,
                'created_at' => $user->created_at?->toDateString(),
                'last_seen_at' => $user->last_seen_at?->diffForHumans(),
            ],
            'roles' => Role::orderBy('sort')->get(['id', 'name', 'slug', 'color', 'icon']),
        ]);
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        $this->assertCanManageTarget($actor, $user);

        $data = $request->validated();

        $wasBanned = $user->isBanned();
        $requestedAdmin = array_key_exists('is_admin', $data) ? (bool) $data['is_admin'] : $user->is_admin;

        if ($requestedAdmin !== $user->is_admin) {
            if (! $actor->is_admin) {
                abort(403, 'Only super administrators can change super administrator privileges.');
            }
            if (! $requestedAdmin && ($user->id === $actor->id || User::where('is_admin', true)->count() <= 1)) {
                abort(403, 'Cannot remove super administrator privileges from yourself or the last super administrator.');
            }
        }

        $requestedBan = (bool) ($data['banned'] ?? false);
        if ($requestedBan && ! $wasBanned) {
            if ($user->id === $actor->id) {
                abort(403, 'You cannot ban your own account.');
            }
            if ($user->is_admin && User::where('is_admin', true)->whereNull('banned_at')->count() <= 1) {
                abort(403, 'Cannot ban the last active super administrator.');
            }
        }

        if (array_key_exists('roles', $data)) {
            $before = $user->roles()->pluck('slug')->sort()->values()->all();
            /** @var array<int, string> $requestedRoles */
            $requestedRoles = array_values($data['roles'] ?? []);
            sort($requestedRoles);
            if ($before !== $requestedRoles) {
                $this->assertCanAssignRoles($actor, $requestedRoles);
            }
        }

        $user->name = $data['name'];
        $user->email = $data['email'];
        $user->is_admin = $requestedAdmin;
        $user->banned_at = $requestedBan ? ($user->banned_at ?? now()) : null;

        if (! empty($data['password'])) {
            $user->password = Hash::make($data['password']);
            $user->password_set_at = now();
        }

        $user->save();

        if (! $wasBanned && $user->isBanned()) {
            $this->revokeAccessForUser($user);
            $this->notifyBanned($user, $data['ban_reason'] ?? null);
        }

        if (array_key_exists('roles', $data)) {
            $before ??= $user->roles()->pluck('slug')->sort()->values()->all();
            $this->syncRoles($user, $data['roles'] ?? [], $data['primary_role'] ?? null);
            $after = $user->roles()->pluck('slug')->sort()->values()->all();

            // Role assignments live in a pivot table the model audit can't see.
            if ($before !== $after) {
                $this->activity->log('user.roles_changed', "Changed roles of {$user->email}", $user, [
                    'old' => ['roles' => $before],
                    'new' => ['roles' => $after],
                ]);
            }
        }

        return redirect()->route('admin.users.index')
            ->with('success', "User {$user->name} updated.");
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        $this->assertCanManageTarget($actor, $user);

        abort_if($user->id === $actor->id, 403, 'You cannot delete your own account.');
        abort_if($user->is_admin && User::where('is_admin', true)->count() <= 1, 403, 'Cannot delete the last super administrator.');

        $email = $user->email;
        DB::transaction(function () use ($user): void {
            $this->revokeAccessForUser($user);
            $user->webauthnCredentials()->delete();
            $user->delete();
        });

        return redirect()->route('admin.users.index')
            ->with('success', "User {$email} deleted.");
    }

    public function bulkAction(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:ban,unban,verify,delete'],
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'exists:users,id'],
        ]);

        $actor = $request->user();
        $users = User::whereIn('id', $data['user_ids'])
            ->where('id', '!=', $actor->id)
            ->when(! $actor->is_admin, fn ($q) => $q->where('is_admin', false))
            ->get();

        $remainingAdmins = User::where('is_admin', true)->whereNull('banned_at')->count();
        $affected = 0;

        foreach ($users as $user) {
            if ($user->is_admin && in_array($data['action'], ['ban', 'delete'], true) && $remainingAdmins <= 1) {
                continue;
            }

            $wasBanned = $user->isBanned();

            match ($data['action']) {
                'ban' => $user->forceFill(['banned_at' => $user->banned_at ?? now()])->save(),
                'unban' => $user->forceFill(['banned_at' => null])->save(),
                'verify' => $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save(),
                'delete' => DB::transaction(function () use ($user): void {
                    $this->revokeAccessForUser($user);
                    $user->webauthnCredentials()->delete();
                    $user->delete();
                }),
                default => throw new \InvalidArgumentException("Unknown bulk action: {$data['action']}"),
            };

            if ($user->is_admin && in_array($data['action'], ['ban', 'delete'], true) && ! $wasBanned) {
                $remainingAdmins--;
            }

            if ($data['action'] === 'ban' && ! $wasBanned) {
                $this->revokeAccessForUser($user);
                $this->notifyBanned($user);
            }

            $affected++;
        }

        $this->activity->log('user.bulk_action', "Bulk {$data['action']} on {$affected} users");

        return back()->with('success', ucfirst($data['action'])." applied to {$affected} users.");
    }

    private function assertCanManageTarget(User $actor, User $target): void
    {
        if ($target->is_admin && ! $actor->is_admin) {
            abort(403, 'Only super administrators can manage super administrator accounts.');
        }
    }

    /** @param  array<int, string>  $roleSlugs */
    private function assertCanAssignRoles(User $actor, array $roleSlugs): void
    {
        if ($actor->is_admin) {
            return;
        }

        if (! $actor->hasPermission('roles.manage')) {
            abort(403, 'You do not have permission to assign roles.');
        }

        $actorPermissions = $actor->permissionSlugs()->all();
        $roles = Role::with('permissions')->whereIn('slug', $roleSlugs)->get();

        foreach ($roles as $role) {
            $rolePermissions = $role->permissions->pluck('slug')->all();
            if (in_array('*', $rolePermissions, true) || array_diff($rolePermissions, $actorPermissions) !== []) {
                abort(403, 'You cannot assign a role with permissions you do not hold.');
            }
        }
    }

    private function revokeAccessForUser(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->tokens()->delete();
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
    }

    private function notifyBanned(User $user, ?string $reason = null): void
    {
        try {
            Mail::to($user->email)->queue(
                $reason ? new AccountBannedMail($user, $reason) : new AccountBannedMail($user)
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to queue account-banned notification', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->hooks->fire(Hooks::USER_BANNED, $user, $reason);
    }

    public function export(Request $request): StreamedResponse
    {
        $search = trim((string) $request->query('search', ''));

        $users = User::with('roles')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->orderBy('created_at', 'desc')
            ->lazy(500);

        return Csv::download(
            'users-'.now()->format('Y-m-d').'.csv',
            ['id', 'name', 'email', 'username', 'roles', 'registered_at', 'verified', 'banned'],
            $users->map(fn (User $u) => [
                $u->id,
                $u->name,
                $u->email,
                (string) $u->username,
                $u->roles->pluck('name')->implode(', '),
                $u->created_at?->toDateTimeString() ?? '',
                $u->email_verified_at ? 'yes' : 'no',
                $u->banned_at ? 'yes' : 'no',
            ]),
        );
    }

    /**
     * Attach the given role slugs to the user, marking exactly one as primary
     * (the requested one if it's in the set, otherwise the first).
     *
     * @param  array<int, string>  $roleSlugs
     */
    private function syncRoles(User $user, array $roleSlugs, ?string $primarySlug): void
    {
        $roles = Role::whereIn('slug', $roleSlugs)->get();

        if ($roles->isEmpty()) {
            $user->roles()->sync([]);

            return;
        }

        $primary = $primarySlug ? $roles->firstWhere('slug', $primarySlug) : null;
        $primary ??= $roles->first();

        $pivotData = $roles->mapWithKeys(fn (Role $role) => [
            $role->id => ['is_primary' => $role->id === $primary->id],
        ])->all();

        $user->roles()->sync($pivotData);
    }
}
