# Game-Server Bridge

<p>
  <img src="https://img.shields.io/badge/Protocol-HTTPS%20JSON-0ea5e9" alt="Protocol HTTPS JSON" />
  <img src="https://img.shields.io/badge/Auth-SHA--256%20Bearer-334155" alt="Auth SHA-256 Bearer" />
  <img src="https://img.shields.io/badge/Rate%20Limit-120%20req%2Fmin-2563EB" alt="Rate Limit 120 req/min" />
  <img src="https://img.shields.io/badge/Delivery-Up%20to%205%20retries-16a34a" alt="Up to 5 retries" />
</p>

The Game-Server Bridge lets any in-game plugin (AMXX, SourceMod, Minecraft, FiveM, or anything capable of HTTPS requests) pull commands queued by HybridCore (store purchases, vote rewards, bans) and send gameplay telemetry back (kills, connects, chat) so core and extensions can react.

Implementation:
- `app/Services/Bridge/BridgeService.php`
- `app/Http/Controllers/Api/BridgeController.php`
- `app/Http/Middleware/AuthenticateBridgeServer.php`

## How it works

```mermaid
sequenceDiagram
    participant Ext as Core / Extension
    participant HC as HybridCore Bridge API
    participant Plugin as In-Game Server Plugin

    Ext->>HC: BridgeService::queue($server, $cmd, $source)
    loop Every 2-5 seconds
        Plugin->>HC: POST /api/bridge/poll (Bearer hcb_...)
        HC-->>Plugin: 200 { server, commands: [...] }
        Plugin->>Plugin: Execute console commands
        Plugin->>HC: POST /api/bridge/ack { ids: [...] }
        HC-->>Plugin: 200 { acked: N }
    end
    Plugin->>HC: POST /api/bridge/events { events: [...] }
    HC-->>Plugin: 200 { accepted: [...] }
    HC->>Ext: ProcessBridgeEvents -> App\Support\Hooks
```

## Setup

1. Open **Admin → Servers**, select a server, and click **Generate bridge token**.
2. Copy the token immediately. It is displayed once and stored only as a SHA-256 hash; losing it requires generating a new token, which invalidates the old one.
3. Configure your game plugin with the token and your HybridCore base URL.
4. Clicking **Revoke** on the server disables the bridge immediately until a new token is issued.

Each server row includes a **command log** (terminal icon badged with the pending count) showing the last 10 commands, their status, delivery attempts, and the `source` that queued them (`core`, `hybridcore/store`, or any extension). Still-pending commands can be cancelled from the log before delivery.

## Authentication

Send the token as a Bearer header on every request:

```http
Authorization: Bearer hcb_<40 random chars>
```

`AuthenticateBridgeServer` resolves the server via a `hash('sha256', $token)` lookup. Plaintext tokens are never persisted, so a database leak does not expose live server credentials. An invalid or revoked token returns `401 {"error": "Unauthenticated."}`.

Every authenticated request stamps `bridge_last_seen_at` on the server (`saveQuietly()`, firing no model events), which the admin panel uses to show bridge online/offline status.

All three endpoints are rate-limited to **120 requests/minute** (`BRIDGE_RATE_LIMIT`), keyed per resolved server rather than caller IP, so multiple game servers behind one host or NAT do not share a bucket.

## Endpoints

### `POST /api/bridge/poll`

Fetches the next batch of pending commands and acts as a heartbeat. Call this on an interval (for example every 2 to 5 seconds).

Response:

```json
{
  "server": { "id": 12, "name": "US East #1" },
  "commands": [
    { "id": 501, "command": "hc_give_vip STEAM_0:1:12345 30d" }
  ]
}
```

- Returns up to **25** commands per poll (`BridgeService::PULL_LIMIT`).
- Commands are marked `delivered` on hand-out. Unacknowledged commands are redelivered after a 2-minute grace period, up to **5** attempts (`BridgeService::MAX_ATTEMPTS`), before being abandoned.
- Commands past their TTL expire automatically and are never delivered.

### `POST /api/bridge/ack`

Confirms that one or more commands ran so they are not redelivered:

```json
{ "ids": [501, 502] }
```

Response:

```json
{ "acked": 2 }
```

Returns the count actually matched; already-acked or unknown IDs are ignored silently.

### `POST /api/bridge/events`

Reports gameplay events back to HybridCore for extensions to consume:

```json
{
  "events": [
    {
      "id": "seq-42",
      "type": "player.kill",
      "at": 1699999999,
      "data": { "killer": "...", "victim": "..." }
    }
  ]
}
```

| Field | Rules |
|---|---|
| `id` | Plugin-assigned deduplication ID. Resending an already-seen ID is accepted without storing a duplicate, making timeout retries safe. |
| `type` | Free-form event name, max 64 characters, no control characters. |
| `data` | Arbitrary JSON object; serialized form capped at 8,000 characters. |
| `at` | Optional Unix timestamp; omit to use server receipt time. |

- Accepts up to **100** events per request (`BridgeService::INGEST_LIMIT`).
- Accepted events are dispatched to `App\Support\Hooks` listeners via `App\Jobs\ProcessBridgeEvents`. See [extensions/BUILDING_EXTENSIONS.md](extensions/BUILDING_EXTENSIONS.md) to subscribe from an extension.
- Raw event records are pruned after **30 days**.

Response:

```json
{ "accepted": ["seq-42"] }
```

Drop every returned ID from the plugin's local retry queue.

## Queueing commands (core and extensions)

```php
app(BridgeService::class)->queue($server, "hc_give_vip {$steamId} 30d", 'hybridcore/store');
```

- `$command` must be 1 to 500 characters with no control characters (rejected rather than sanitised, so newlines cannot smuggle a second console command).
- `$source` is a label up to 64 characters displayed in the admin command log (use a clear identifier like `hybridcore/store`).
- Default TTL is 24 hours.

Cancel a queued command before delivery:

```php
app(BridgeService::class)->cancel($server, $command); // returns false if already delivered
```

## Security notes

- Tokens carry 40 bytes of entropy with the `hcb_` prefix; only the SHA-256 hash is stored.
- Scope is strictly one token per server; a plugin can only poll, ack, and report events for its own server.
- Payloads are validated for length and control characters before storage; plugins must still treat `command` as an opaque console string rather than interpolating it further.
- Event `data` is capped and stored as received. Any extension rendering event data in a browser must escape it properly (see [SECURITY.md](SECURITY.md) for the extension trust model).
