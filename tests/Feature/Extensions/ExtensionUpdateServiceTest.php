<?php

namespace Tests\Feature\Extensions;

use App\Models\Extension;
use App\Models\User;
use App\Services\Extensions\ExtensionBootCheck;
use App\Services\Extensions\ExtensionUpdateService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Update discovery decides whether the panel offers to fetch and execute code
 * from a URL, so the rules about what it will and will not accept are the part
 * worth pinning down.
 */
class ExtensionUpdateServiceTest extends TestCase
{
    use RefreshDatabase;

    private function extension(array $metadata = [], string $version = '1.0.0'): Extension
    {
        return Extension::create([
            'name' => 'Demo',
            'slug' => 'demo',
            'version' => $version,
            'author' => 'Someone',
            'description' => '',
            'type' => 'community',
            'path' => 'hybridcore/demo',
            'enabled' => false,
            'metadata' => $metadata,
        ]);
    }

    private function feed(array $overrides = []): array
    {
        return array_merge([
            'version' => '2.0.0',
            'download_url' => 'https://example.test/demo-2.0.0.zip',
            'notes' => 'Fixes things.',
        ], $overrides);
    }

    private function service(): ExtensionUpdateService
    {
        return app(ExtensionUpdateService::class);
    }

    public function test_a_newer_version_in_the_feed_is_reported(): void
    {
        Http::fake(['feed.test/*' => Http::response($this->feed())]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);

        $release = $this->service()->check($ext);

        $this->assertSame('2.0.0', $release['version']);
        $this->assertSame('https://example.test/demo-2.0.0.zip', $release['download_url']);
    }

    public function test_the_same_or_an_older_version_is_not_an_update(): void
    {
        Http::fake(['feed.test/*' => Http::response($this->feed(['version' => '1.0.0']))]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);

        $this->assertNull($this->service()->check($ext));
    }

    public function test_an_extension_without_a_feed_is_never_checked(): void
    {
        Http::fake();
        $this->assertNull($this->service()->check($this->extension()));

        Http::assertNothingSent();
    }

    public function test_a_plain_http_feed_url_is_refused(): void
    {
        Http::fake();
        // Update metadata over http is attacker-controllable in transit.
        $ext = $this->extension(['update_url' => 'http://feed.test/demo.json']);

        $this->assertNull($this->service()->check($ext));
        Http::assertNothingSent();
    }

    public function test_a_feed_offering_a_plain_http_download_is_refused(): void
    {
        Http::fake([
            'feed.test/*' => Http::response($this->feed([
                'download_url' => 'http://example.test/demo-2.0.0.zip',
            ])),
        ]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);

        // The download becomes executable code — it must not be interceptable.
        $this->assertNull($this->service()->check($ext));
    }

    public function test_an_unreachable_or_malformed_feed_yields_no_update(): void
    {
        Http::fake(['feed.test/*' => Http::response('not json at all', 200)]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);

        $this->assertNull($this->service()->check($ext));
    }

    public function test_check_all_only_returns_extensions_with_a_newer_release(): void
    {
        Http::fake([
            'feed.test/current*' => Http::response($this->feed(['version' => '1.0.0'])),
            'feed.test/*' => Http::response($this->feed()),
        ]);

        $this->extension(['update_url' => 'https://feed.test/new.json']);
        Extension::create([
            'name' => 'Current', 'slug' => 'current', 'version' => '1.0.0',
            'author' => 'A', 'description' => '', 'type' => 'community',
            'path' => 'hybridcore/current', 'enabled' => false,
            'metadata' => ['update_url' => 'https://feed.test/current.json'],
        ]);

        $available = $this->service()->checkAll();

        $this->assertArrayHasKey('demo', $available);
        $this->assertArrayNotHasKey('current', $available);
    }

    public function test_results_are_cached_so_the_page_does_not_poll_every_author(): void
    {
        Http::fake(['feed.test/*' => Http::response($this->feed())]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);

        $this->service()->check($ext);
        $this->service()->check($ext);

        Http::assertSentCount(1);
    }

    public function test_a_fresh_check_bypasses_the_cache(): void
    {
        Http::fake(['feed.test/*' => Http::response($this->feed())]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);

        $this->service()->check($ext);
        $this->service()->check($ext, fresh: true);

        Http::assertSentCount(2);
    }

    public function test_applying_without_an_available_update_fails_loudly(): void
    {
        Http::fake(['feed.test/*' => Http::response($this->feed(['version' => '1.0.0']))]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);

        $this->expectException(\RuntimeException::class);

        $this->service()->apply($ext);
    }

    public function test_a_failed_download_does_not_leave_a_staged_archive_behind(): void
    {
        Http::fake([
            'feed.test/*' => Http::response($this->feed()),
            'example.test/*' => Http::response('nope', 404),
        ]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);

        try {
            $this->service()->apply($ext);
            $this->fail('A 404 download should not be treated as a successful update.');
        } catch (\RuntimeException) {
            // expected
        }

        $staged = glob(storage_path('app/extension-imports/*.zip')) ?: [];
        $this->assertSame([], $staged);
    }

    /**
     * @param  array<int, array<string, string>>  $assets
     * @return array<string, mixed>
     */
    private function githubRelease(array $assets, string $tag = 'v2.0.0'): array
    {
        return [
            'tag_name' => $tag,
            'body' => 'Fixes things.',
            'html_url' => 'https://github.test/vendor/demo/releases/tag/'.$tag,
            'assets' => $assets,
        ];
    }

    public function test_a_github_release_is_understood_without_a_feed_of_its_own(): void
    {
        Http::fake([
            'api.github.com/*' => Http::response($this->githubRelease([[
                'name' => 'demo-2.0.0.zip',
                'url' => 'https://api.github.com/repos/vendor/demo/releases/assets/9',
                'browser_download_url' => 'https://github.test/vendor/demo/releases/download/v2.0.0/demo-2.0.0.zip',
            ]])),
        ]);
        $ext = $this->extension(['update_url' => 'https://api.github.com/repos/vendor/demo/releases/latest']);

        $release = $this->service()->check($ext);

        // The tag is a version, not a name: the leading "v" must come off or
        // version_compare would read it as older than the installed 1.0.0.
        $this->assertSame('2.0.0', $release['version']);
        $this->assertSame('https://github.test/vendor/demo/releases/tag/v2.0.0', $release['url']);
    }

    public function test_a_public_release_is_taken_from_the_browser_download_url(): void
    {
        Http::fake([
            'api.github.com/*' => Http::response($this->githubRelease([[
                'name' => 'demo-2.0.0.zip',
                'url' => 'https://api.github.com/repos/vendor/demo/releases/assets/9',
                'browser_download_url' => 'https://github.test/vendor/demo/releases/download/v2.0.0/demo-2.0.0.zip',
            ]])),
        ]);
        $ext = $this->extension(['update_url' => 'https://api.github.com/repos/vendor/demo/releases/latest']);

        $release = $this->service()->check($ext);

        $this->assertSame(
            'https://github.test/vendor/demo/releases/download/v2.0.0/demo-2.0.0.zip',
            $release['download_url'],
        );
    }

    public function test_a_licensed_release_is_taken_from_the_asset_api_url(): void
    {
        Http::fake([
            'api.github.com/*' => Http::response($this->githubRelease([[
                'name' => 'demo-2.0.0.zip',
                'url' => 'https://api.github.com/repos/vendor/demo/releases/assets/9',
                'browser_download_url' => 'https://github.test/vendor/demo/releases/download/v2.0.0/demo-2.0.0.zip',
            ]])),
        ]);
        $ext = $this->extension(['update_url' => 'https://api.github.com/repos/vendor/demo/releases/latest']);
        $ext->license_key = 'ghp_secret';
        $ext->save();

        $release = $this->service()->check($ext);

        // On a private repository the browser URL redirects to a signed CDN
        // address that ignores the token and answers 404.
        $this->assertSame(
            'https://api.github.com/repos/vendor/demo/releases/assets/9',
            $release['download_url'],
        );
    }

    public function test_the_repository_zipball_is_not_mistaken_for_a_package(): void
    {
        Http::fake([
            'api.github.com/*' => Http::response($this->githubRelease([[
                'name' => 'checksums.txt',
                'browser_download_url' => 'https://github.test/checksums.txt',
            ]])),
        ]);
        $ext = $this->extension(['update_url' => 'https://api.github.com/repos/vendor/demo/releases/latest']);

        // A release with no .zip asset offers nothing installable, and the
        // source zipball is not a built extension.
        $this->assertNull($this->service()->check($ext));
    }

    public function test_the_license_key_is_sent_to_the_feed(): void
    {
        Http::fake(['feed.test/*' => Http::response($this->feed())]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);
        $ext->license_key = 'lic_abc123';
        $ext->save();

        $this->service()->check($ext);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer lic_abc123'));
    }

    public function test_no_credential_is_sent_for_a_free_extension(): void
    {
        Http::fake(['feed.test/*' => Http::response($this->feed())]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);

        $this->service()->check($ext);

        Http::assertSent(fn ($request) => ! $request->hasHeader('Authorization'));
    }

    public function test_the_license_key_travels_with_the_download_too(): void
    {
        Http::fake([
            'feed.test/*' => Http::response($this->feed()),
            'example.test/*' => Http::response('nope', 404),
        ]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);
        $ext->license_key = 'lic_abc123';
        $ext->save();

        try {
            $this->service()->apply($ext);
        } catch (\RuntimeException) {
            // The download is meant to fail here; only the request matters.
        }

        Http::assertSent(fn ($request) => str_contains($request->url(), 'example.test')
            && $request->hasHeader('Authorization', 'Bearer lic_abc123')
            && $request->hasHeader('Accept', 'application/octet-stream'));
    }

    public function test_the_license_key_is_encrypted_at_rest(): void
    {
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);
        $ext->license_key = 'lic_abc123';
        $ext->save();

        $stored = (string) DB::table('extensions')->where('id', $ext->id)->value('license_key');

        // A database dump must not hand out access to the author's repository.
        $this->assertNotSame('lic_abc123', $stored);
        $this->assertStringNotContainsString('lic_abc123', $stored);
        $this->assertSame('lic_abc123', $ext->fresh()->license_key);
    }

    // ── Signature verification ────────────────────────────────────────────

    public function test_apply_rejects_a_pinned_extension_with_no_signature(): void
    {
        $publicKey = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));

        Http::fake([
            'feed.test/*' => Http::response($this->feed()), // no signature field
            'example.test/*' => Http::response('zip-bytes'),
        ]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json', 'update_public_key' => $publicKey]);

        try {
            $this->service()->apply($ext);
            $this->fail('Expected a signature verification failure.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('signature', $e->getMessage());
        }

        $staged = glob(storage_path('app/extension-imports/*.zip')) ?: [];
        $this->assertSame([], $staged);
    }

    public function test_apply_rejects_a_pinned_extension_with_an_invalid_signature(): void
    {
        $publicKey = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));

        Http::fake([
            'feed.test/*' => Http::response($this->feed(['signature' => base64_encode('not-a-genuine-signature')])),
            'example.test/*' => Http::response('zip-bytes'),
        ]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json', 'update_public_key' => $publicKey]);

        try {
            $this->service()->apply($ext);
            $this->fail('Expected a signature verification failure.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('signature', $e->getMessage());
        }
    }

    public function test_apply_accepts_a_valid_signature_from_the_pinned_key(): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        $publicKey = base64_encode(sodium_crypto_sign_publickey($keyPair));
        $zipBytes = 'not-a-real-zip-but-genuinely-signed';
        $signature = base64_encode(sodium_crypto_sign_detached($zipBytes, sodium_crypto_sign_secretkey($keyPair)));

        Http::fake([
            'feed.test/*' => Http::response($this->feed(['signature' => $signature])),
            'example.test/*' => Http::response($zipBytes),
        ]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json', 'update_public_key' => $publicKey]);

        // A valid signature clears the check and reaches confirmImport, which
        // then fails for an unrelated reason (this isn't a real ZIP) — proving
        // the failure is no longer about the signature.
        try {
            $this->service()->apply($ext);
            $this->fail('Expected a downstream ZIP-open failure.');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('signature', $e->getMessage());
        }
    }

    public function test_apply_skips_the_signature_check_when_no_key_is_pinned(): void
    {
        Http::fake([
            'feed.test/*' => Http::response($this->feed()),
            'example.test/*' => Http::response('not-a-real-zip'),
        ]);
        $ext = $this->extension(['update_url' => 'https://feed.test/demo.json']);

        try {
            $this->service()->apply($ext);
            $this->fail('Expected a downstream ZIP-open failure.');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('signature', $e->getMessage());
        }
    }

    // ── Shared GitHub token and statuses ──────────────────────────────────

    private const TOKEN = 'github_pat_abcdefghijklmnopqrstuvwxyz';

    private function ownExtension(string $url = 'https://api.github.com/repos/HybridMindLabs/demo/releases/latest'): Extension
    {
        app(SettingsService::class)->set(ExtensionUpdateService::TOKEN_SETTING, self::TOKEN);

        return $this->extension(['update_url' => $url]);
    }

    private function privateRelease(): array
    {
        return $this->githubRelease([[
            'name' => 'demo.zip',
            'url' => 'https://api.github.com/repos/HybridMindLabs/demo/releases/assets/9',
            'browser_download_url' => 'https://github.com/HybridMindLabs/demo/releases/download/v2.0.0/demo.zip',
        ]]);
    }

    public function test_the_shared_token_opens_our_own_private_releases(): void
    {
        Http::fake([
            '*/releases/latest' => Http::response($this->privateRelease()),
            '*/releases/assets/9' => Http::response('nope', 404),
        ]);
        $ext = $this->ownExtension();

        $this->assertSame('available', $this->service()->status($ext)['state']);
        $this->assertSame('shared', $this->service()->accessSource($ext));

        try {
            $this->service()->apply($ext);
        } catch (\RuntimeException) {
            // Only the download request matters.
        }

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/assets/9') && $r->hasHeader('Authorization', 'Bearer '.self::TOKEN));
    }

    #[DataProvider('foreignUrls')]
    public function test_the_shared_token_never_leaves_our_own_repositories(string $url): void
    {
        Http::fake(['*' => Http::response([], 404)]);
        $ext = $this->ownExtension($url);

        $this->service()->status($ext);

        $this->assertNull($this->service()->accessSource($ext));
        Http::assertSent(fn () => true);
        Http::assertNotSent(fn ($r) => $r->hasHeader('Authorization'));
    }

    /** @return array<string, array{string}> */
    public static function foreignUrls(): array
    {
        return [
            'other owner' => ['https://api.github.com/repos/evil/demo/releases/latest'],
            'owner prefix' => ['https://api.github.com/repos/HybridMindLabsEvil/demo/releases/latest'],
            'other host' => ['https://api.github.com.evil.test/repos/HybridMindLabs/demo/releases/latest'],
            'userinfo' => ['https://api.github.com@evil.test/repos/HybridMindLabs/demo/releases/latest'],
            'traversal' => ['https://api.github.com/repos/HybridMindLabs/../evil/releases/latest'],
            'newline' => ["https://api.github.com/repos/HybridMindLabs/demo/releases/latest\n"],
        ];
    }

    public function test_an_own_key_wins_over_the_shared_token(): void
    {
        Http::fake(['*' => Http::response($this->privateRelease())]);
        $ext = $this->ownExtension();
        $ext->forceFill(['license_key' => 'lic_own'])->save();

        $this->service()->status($ext);

        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer lic_own'));
        $this->assertSame('own', $this->service()->accessSource($ext));
    }

    public function test_each_failure_is_told_apart(): void
    {
        $ext = $this->ownExtension();
        $state = function (array $fake) use ($ext): string {
            Http::swap(new Factory);
            Http::fake($fake);

            return $this->service()->status($ext, fresh: true)['state'];
        };

        $this->assertSame('denied', $state(['*' => Http::response([], 404)]));
        $this->assertSame('no_release', $state(['*/releases/latest' => Http::response([], 404), '*' => Http::response(['id' => 1])]));
        $this->assertSame('bad_token', $state(['*' => Http::sequence()->push([], 401)->push([], 404)]));
        $this->assertSame('rate_limited', $state(['*' => Http::response([], 403, ['X-RateLimit-Remaining' => '0'])]));
        $this->assertSame('error', $state(['*' => Http::response([], 500)]));
        $this->assertSame('no_release', $state(['*' => Http::response($this->githubRelease([]))]));
        $this->assertSame('current', $state(['*' => Http::response(['tag_name' => 'v1.0.0'] + $this->privateRelease())]));
    }

    public function test_an_expired_token_does_not_block_a_public_release(): void
    {
        Http::fake(['*' => Http::sequence()->push([], 401)->push($this->privateRelease())]);

        $status = $this->service()->status($this->ownExtension());

        $this->assertSame('available', $status['state']);
        $this->assertStringStartsWith('https://github.com/', $status['release']['download_url']);
    }

    public function test_admin_saves_and_removes_the_token_without_it_coming_back(): void
    {
        Http::fake(['*' => Http::response([], 404)]);
        $this->extension(['update_url' => 'https://api.github.com/repos/HybridMindLabs/demo/releases/latest']);
        file_put_contents(storage_path('installed.lock'), 'installed');
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        $this->post(route('admin.extensions.github-token'), ['token' => 'not a token'])->assertSessionHasErrors('token');
        $this->post(route('admin.extensions.github-token'), ['token' => self::TOKEN])->assertRedirect(route('admin.extensions.index'));

        $this->assertStringNotContainsString(self::TOKEN, (string) DB::table('settings')->where('key', ExtensionUpdateService::TOKEN_SETTING)->value('value'));
        $this->assertStringNotContainsString(self::TOKEN, (string) DB::table('activity_log')->get()->toJson());
        $this->get(route('admin.extensions.index'))->assertOk()->assertDontSee(self::TOKEN)
            ->assertInertia(fn ($page) => $page->where('githubToken.saved', true)->where('githubToken.owner', 'HybridMindLabs'));

        $this->post(route('admin.extensions.github-token'), ['token' => ''])->assertRedirect();
        $this->assertFalse($this->service()->hasSharedToken());
        @unlink(storage_path('installed.lock'));
    }

    public function test_boot_check_only_trusts_evidence_against_the_extension(): void
    {
        $ext = $this->extension();
        $check = new ExtensionBootCheck;

        $this->assertSame('Error: boom', $check->interpret($ext, 1, "x\nBOOT_FAILED: Error: boom\n"));
        $this->assertNotNull($check->interpret($ext, 255, 'PHP Fatal error: Cannot redeclare x() in /app/extensions/hybridcore/demo/src/a.php on line 3'));
        $this->assertNull($check->interpret($ext, 255, 'PHP Fatal error: Composer requires PHP >= 8.3 in /app/vendor/x.php'));
        $this->assertNull($check->interpret($ext, 0, 'BOOT_OK'));
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }
}
