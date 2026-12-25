<?php

namespace App\Services\Extensions;

use App\Models\Extension;
use App\Services\SettingsService;
use App\Support\HostSafety;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Discovers newer releases of installed extensions.
 *
 * Applying an update already worked — the ZIP import path validates the
 * manifest, rejects zip-slip and downgrades, runs migrations and republishes
 * assets. What was missing is finding out that a release exists at all, which
 * meant an operator had to follow every author themselves.
 *
 * An extension opts in by declaring an "update_url" in its extension.json. Two
 * shapes are understood.
 *
 * A GitHub releases endpoint, which is what most authors will point at:
 *
 *   "update_url": "https://api.github.com/repos/vendor/ext/releases/latest"
 *
 * The release's first .zip asset is the package; GitHub's own zipball is a
 * snapshot of the repository, not a built extension, so it is ignored.
 *
 * Or a feed of the author's own, for anyone running their own licensing server:
 *
 *   { "version": "1.2.0",
 *     "download_url": "https://…/my-ext-1.2.0.zip",
 *     "notes": "optional changelog",
 *     "url": "optional human-readable release page" }
 *
 * Paid extensions live in private repositories. When the administrator has
 * stored a license key for one, it travels as a bearer token on both the feed
 * request and the download — which is what a private GitHub repo expects of a
 * personal access token, and what an author's own endpoint can validate as a
 * purchase. Without a key nothing extra is sent, so free extensions are
 * unaffected.
 *
 * An administrator can also store one GitHub token for all private extensions
 * of the core's own organisation. It is only ever sent to that organisation's
 * repositories on api.github.com, so another author's update_url cannot
 * collect it. An extension's own key takes precedence.
 *
 * Every URL must be HTTPS: the download ends up as executable code, so it must
 * not be interceptable in transit, and a license key must never travel in the
 * clear.
 *
 * HTTPS only proves the bytes weren't altered *in transit* from whatever the
 * feed host currently serves — it says nothing if that host, the author's
 * GitHub account, or their DNS is compromised after install. An author can
 * close that gap by declaring "update_public_key" (a base64 Ed25519 public
 * key) once in extension.json; every release after that must carry a
 * matching "signature" (base64, detached, over the raw ZIP bytes) in their
 * own feed, checked against the key from the *currently installed* manifest —
 * not anything the new release claims — so a compromised feed can serve a
 * new key all it wants and still can't sign with the old private one. This
 * only covers an author's own feed shape; a plain GitHub-releases URL has no
 * field to carry a signature in, so a pinned key with that feed shape always
 * fails closed rather than silently skipping the check.
 */
class ExtensionUpdateService
{
    private const CACHE_PREFIX = 'hybridcore.extension_release.';

    private const CACHE_TTL = 3600;

    /** A manifest is metadata, not a payload — a large body means a wrong URL. */
    private const MAX_FEED_BYTES = 64 * 1024;

    private const MAX_ARCHIVE_BYTES = 64 * 1024 * 1024;

    public const TOKEN_SETTING = 'extensions_github_token';

    public const CURRENT = 'current';

    public const AVAILABLE = 'available';

    /** The manifest declares no usable update_url. */
    public const NO_FEED = 'no_feed';

    /** The repository is private or missing, or the key does not cover it. */
    public const DENIED = 'denied';

    /** GitHub no longer accepts the key: expired, revoked or mistyped. */
    public const BAD_TOKEN = 'bad_token';

    public const RATE_LIMITED = 'rate_limited';

    /** The repository is readable but offers nothing installable. */
    public const NO_RELEASE = 'no_release';

    public const ERROR = 'error';

    public function __construct(
        private readonly ExtensionManager $manager,
        private readonly SettingsService $settings,
    ) {}

    /**
     * Where one extension stands against its feed. The release is present only
     * when it is newer than what is installed.
     *
     * @return array{state: string, release: array{version: string, download_url: string, notes: string, url: string, signature: ?string}|null}
     */
    public function status(Extension $extension, bool $fresh = false): array
    {
        $feedUrl = $this->feedUrl($extension);

        if ($feedUrl === null) {
            return ['state' => self::NO_FEED, 'release' => null];
        }

        $key = self::CACHE_PREFIX.$extension->slug;

        if ($fresh) {
            Cache::forget($key);
        }

        // Failures are cached too, so the page does not retry them on every view.
        $result = Cache::remember($key, self::CACHE_TTL, fn () => $this->fetchFeed($extension, $feedUrl));

        if ($result['release'] === null) {
            return $result;
        }

        return version_compare($result['release']['version'], (string) $extension->version, '<=')
            ? ['state' => self::CURRENT, 'release' => null]
            : ['state' => self::AVAILABLE, 'release' => $result['release']];
    }

    /**
     * Every installed extension's status, keyed by slug.
     *
     * @return array<string, array{state: string, release: array{version: string, download_url: string, notes: string, url: string, signature: ?string}|null}>
     */
    public function statuses(bool $fresh = false): array
    {
        return Extension::all()
            ->mapWithKeys(fn (Extension $extension) => [$extension->slug => $this->status($extension, $fresh)])
            ->all();
    }

    /**
     * The newer release for one extension, or null when there is none to offer.
     *
     * @return array{version: string, download_url: string, notes: string, url: string, signature: ?string}|null
     */
    public function check(Extension $extension, bool $fresh = false): ?array
    {
        return $this->status($extension, $fresh)['release'];
    }

    /**
     * Newer releases for every installed extension that declares a feed.
     *
     * @return array<string, array{version: string, download_url: string, notes: string, url: string, signature: ?string}>
     */
    public function checkAll(bool $fresh = false): array
    {
        return array_filter(array_map(fn (array $status) => $status['release'], $this->statuses($fresh)));
    }

    /** Installed with git: swapping the folder would throw away its history and any local work. */
    public function isGitCheckout(Extension $extension): bool
    {
        return file_exists(base_path('extensions/'.$extension->path.'/.git'));
    }

    /** Which key an update check uses: the extension's own, the shared token, or none. */
    public function accessSource(Extension $extension): ?string
    {
        if ($this->licenseKey($extension) !== null) {
            return 'own';
        }

        return $this->sharedTokenFor((string) $this->feedUrl($extension)) !== null ? 'shared' : null;
    }

    /** The organisation the shared token may be used for. */
    public function tokenOwner(): string
    {
        return Str::before((string) config('hybridcore.repository'), '/');
    }

    public function hasSharedToken(): bool
    {
        return filled($this->settings->get(self::TOKEN_SETTING));
    }

    /**
     * Download the available update and install it through the ordinary import
     * pipeline, so it gets the same manifest validation, zip-slip check and
     * downgrade guard as an archive an administrator uploads by hand.
     *
     * @throws RuntimeException when no update is available or the download fails.
     */
    public function apply(Extension $extension): Extension
    {
        if ($this->isGitCheckout($extension)) {
            throw new RuntimeException("{$extension->name} was installed with git. Update it with git pull in extensions/{$extension->path}.");
        }

        $release = $this->check($extension, fresh: true);

        if ($release === null) {
            throw new RuntimeException('No update is available for this extension.');
        }

        $token = (string) Str::uuid();
        $dir = storage_path('app/extension-imports');

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $dir.'/'.$token.'.zip';

        try {
            $this->downloadTo($release['download_url'], $path, $this->credentialFor($extension, $release['download_url']));
        } catch (Throwable $e) {
            @unlink($path);

            throw new RuntimeException('Could not download the update: '.$e->getMessage());
        }

        if (! $this->verifySignature($extension, $release, $path)) {
            @unlink($path);

            throw new RuntimeException('The downloaded update failed signature verification.');
        }

        $this->assertArchiveMatchesExtension($path, $extension);

        // confirmImport consumes the staged file and performs every safety
        // check; it also fires the EXTENSION_UPDATED hook on a version change.
        $updated = $this->manager->confirmImport($token);

        Cache::forget(self::CACHE_PREFIX.$extension->slug);

        return $updated;
    }

    /** Ensure a compromised update feed for Extension A cannot install or overwrite Extension B. */
    private function assertArchiveMatchesExtension(string $path, Extension $extension): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return; // Let confirmImport surface the standard ZIP-open failure.
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (! is_string($name)) {
                    continue;
                }
                if ($name === 'extension.json' || preg_match('#^[^/]+/extension\.json$#', $name) === 1) {
                    $raw = $zip->getFromIndex($i);
                    $manifest = is_string($raw) ? json_decode($raw, true) : null;
                    if (is_array($manifest)) {
                        $archiveSlug = $manifest['slug'] ?? $manifest['id'] ?? null;
                        if (is_string($archiveSlug) && $archiveSlug !== '' && $archiveSlug !== $extension->slug) {
                            @unlink($path);
                            throw new RuntimeException("Update archive slug \"{$archiveSlug}\" does not match \"{$extension->slug}\".");
                        }
                    }
                    break;
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** Drop the cached release, so the next check goes back to the network. */
    public function forget(Extension $extension): void
    {
        Cache::forget(self::CACHE_PREFIX.$extension->slug);
    }

    /**
     * If the currently installed manifest pins a public key, the release must
     * carry a valid signature over the downloaded bytes — checked against
     * that pinned key, never anything the release itself supplies. An
     * extension that never opted into signing (no pinned key) is unaffected.
     *
     * @param  array{version: string, download_url: string, notes: string, url: string, signature: ?string}  $release
     */
    private function verifySignature(Extension $extension, array $release, string $path): bool
    {
        $publicKey = $extension->metadata['update_public_key'] ?? null;

        if (! is_string($publicKey) || $publicKey === '') {
            return true;
        }

        $signature = $release['signature'] ?? null;

        if (! is_string($signature) || $signature === '') {
            return false;
        }

        try {
            $key = base64_decode($publicKey, true);
            $sig = base64_decode($signature, true);
            $bytes = file_get_contents($path);

            if ($key === false || $sig === false || $bytes === false) {
                return false;
            }

            return sodium_crypto_sign_verify_detached($sig, $bytes, $key);
        } catch (\SodiumException) {
            return false;
        }
    }

    /** The declared feed URL, if it is present and safe to call. */
    private function feedUrl(Extension $extension): ?string
    {
        $url = $extension->metadata['update_url'] ?? null;

        return is_string($url) && HostSafety::isSafePublicUrl($url, requireHttps: true) ? $url : null;
    }

    /** The stored credential for a paid extension, if one has been entered. */
    private function licenseKey(Extension $extension): ?string
    {
        $key = trim((string) $extension->license_key);

        return $key === '' ? null : $key;
    }

    /** The key to send to one URL: the extension's own, else the shared token where it applies. */
    private function credentialFor(Extension $extension, string $url): ?string
    {
        return $this->licenseKey($extension) ?? $this->sharedTokenFor($url);
    }

    /**
     * The shared token, only for release URLs of our own organisation. The
     * pattern is anchored and allows no "..", so a crafted address cannot
     * steer the token to someone else's repository.
     */
    private function sharedTokenFor(string $url): ?string
    {
        $owner = preg_quote($this->tokenOwner(), '#');

        if ($owner === '' || ! preg_match("#\\Ahttps://api\\.github\\.com/repos/{$owner}/(?!\\.)[\\w.-]+/releases/(latest|tags/[\\w-][\\w.-]*|assets/\\d+)\\z#i", $url)) {
            return null;
        }

        $token = trim((string) $this->settings->get(self::TOKEN_SETTING));

        return $token === '' ? null : $token;
    }

    private function request(string $url, ?string $credential): Response
    {
        $request = Http::timeout(8)
            ->accept('application/json')
            ->withOptions(['allow_redirects' => $this->safeRedirectOptions()]);

        return ($credential === null ? $request : $request->withToken($credential))->get($url);
    }

    /** @return array<string, mixed> */
    private function safeRedirectOptions(): array
    {
        return [
            'max' => 5,
            'strict' => true,
            'protocols' => ['https'],
            'on_redirect' => static function (RequestInterface $request, ResponseInterface $response, UriInterface $uri): void {
                if (! HostSafety::isSafePublicUrl((string) $uri, requireHttps: true)) {
                    throw new RuntimeException('Blocked redirect to unsafe host.');
                }
            },
        ];
    }

    /**
     * @return array{state: string, release: array{version: string, download_url: string, notes: string, url: string, signature: ?string}|null}
     */
    private function fetchFeed(Extension $extension, string $url): array
    {
        $failed = fn (string $state) => ['state' => $state, 'release' => null];
        $credential = $this->credentialFor($extension, $url);

        try {
            $response = $this->request($url, $credential);

            // GitHub answers 401 to an expired token even for a public
            // repository, which needs no token at all.
            if ($response->status() === 401 && $credential !== null && $this->licenseKey($extension) === null) {
                $credential = null;
                $response = $this->request($url, null);

                if (! $response->ok()) {
                    return $failed(self::BAD_TOKEN);
                }
            }

            if (! $response->ok()) {
                return $failed($this->failureState($response, $url, $credential));
            }
        } catch (Throwable) {
            return $failed(self::ERROR);
        }

        $data = strlen($response->body()) > self::MAX_FEED_BYTES ? null : $response->json();

        if (! is_array($data)) {
            return $failed(self::ERROR);
        }

        // A GitHub releases endpoint can be pointed at directly, so an author
        // publishing there needs no feed of their own.
        if (isset($data['tag_name'])) {
            $data = $this->fromGitHubRelease($data, $credential !== null);
        }

        $version = $data['version'] ?? null;
        $download = $data['download_url'] ?? null;

        // An update we cannot fetch over HTTPS from a public host is not an update we can trust.
        if (! is_string($version) || $version === ''
            || ! is_string($download) || ! HostSafety::isSafePublicUrl($download, requireHttps: true)) {
            return $failed(self::NO_RELEASE);
        }

        $releasePageUrl = is_string($data['url'] ?? null) && preg_match('#^https?://#i', $data['url']) === 1
            ? $data['url']
            : $download;

        return ['state' => self::AVAILABLE, 'release' => [
            'version' => ltrim($version, 'v'),
            'download_url' => $download,
            'notes' => mb_substr((string) ($data['notes'] ?? ''), 0, 4000),
            'url' => $releasePageUrl,
            'signature' => is_string($data['signature'] ?? null) ? $data['signature'] : null,
        ]];
    }

    /** Why a feed gave no release. GitHub answers 404 both for "no access" and "no release yet". */
    private function failureState(Response $response, string $url, ?string $credential): string
    {
        $status = $response->status();

        if ($status === 429 || ($status === 403 && $response->header('X-RateLimit-Remaining') === '0')) {
            return self::RATE_LIMITED;
        }

        if ($status === 401) {
            return $credential === null ? self::DENIED : self::BAD_TOKEN;
        }

        if ($status === 403) {
            return self::DENIED;
        }

        if ($status !== 404) {
            return self::ERROR;
        }

        if (! preg_match('#\Ahttps://api\.github\.com/repos/[\w.-]+/[\w.-]+(?=/releases/)#', $url, $m)) {
            return self::NO_RELEASE;
        }

        return $this->request($m[0], $credential)->ok() ? self::NO_RELEASE : self::DENIED;
    }

    /**
     * Map a GitHub release payload onto the shape the rest of this service
     * speaks. The archive is the first .zip asset — GitHub's own zipball is a
     * snapshot of the repository, not the packaged extension, so it is skipped.
     *
     * With a license key we take the asset's API URL rather than its
     * browser_download_url: on a private repository the browser URL redirects
     * to a signed CDN address that ignores the token and answers 404, while the
     * API URL serves the bytes to an authorised caller.
     *
     * @param  array<string, mixed>  $release
     * @return array<string, mixed>
     */
    private function fromGitHubRelease(array $release, bool $authenticated = false): array
    {
        $zip = null;

        foreach ($release['assets'] ?? [] as $asset) {
            if (! is_array($asset) || ! str_ends_with((string) ($asset['name'] ?? ''), '.zip')) {
                continue;
            }

            $zip = (string) ($authenticated
                ? ($asset['url'] ?? $asset['browser_download_url'] ?? '')
                : ($asset['browser_download_url'] ?? ''));
            break;
        }

        return [
            'version' => $release['tag_name'] ?? null,
            'download_url' => $zip,
            'notes' => $release['body'] ?? '',
            'url' => $release['html_url'] ?? $zip,
        ];
    }

    private function downloadTo(string $url, string $path, ?string $license = null): void
    {
        if (! HostSafety::isSafePublicUrl($url, requireHttps: true)) {
            throw new RuntimeException('the download URL is not a safe public HTTPS host');
        }

        $request = Http::timeout(60)->withOptions([
            'stream' => true,
            'allow_redirects' => $this->safeRedirectOptions(),
        ]);

        if ($license !== null) {
            // GitHub serves a release asset's bytes only when asked for them
            // explicitly; the default Accept returns the asset's JSON metadata.
            $request = $request->withToken($license)->accept('application/octet-stream');
        }

        $response = $request->get($url);

        if (! $response->ok()) {
            throw new RuntimeException("the server answered {$response->status()}");
        }

        $contentLength = $response->header('Content-Length');
        if (ctype_digit($contentLength) && (int) $contentLength > self::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('the archive is larger than the 64 MB limit');
        }

        $stream = $response->toPsrResponse()->getBody();
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new RuntimeException('the archive could not be written to disk');
        }

        $written = 0;
        try {
            while (! $stream->eof()) {
                $chunk = $stream->read(65536);
                if ($chunk === '') {
                    break;
                }
                $written += strlen($chunk);
                if ($written > self::MAX_ARCHIVE_BYTES) {
                    throw new RuntimeException('the archive is larger than the 64 MB limit');
                }
                if (fwrite($out, $chunk) === false) {
                    throw new RuntimeException('the archive could not be written to disk');
                }
            }
        } finally {
            fclose($out);
        }
    }
}
