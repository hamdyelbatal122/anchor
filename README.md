# Mooring

![Mooring - Offline Mode and Background Sync for Laravel](https://github.com/hamdyelbatal122/mooring/releases/download/v0.2.4/mooring-banner.jpg)

[![Tests](https://github.com/hamdyelbatal122/mooring/actions/workflows/tests.yml/badge.svg)](https://github.com/hamdyelbatal122/mooring/actions/workflows/tests.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/hamzi/mooring.svg)](https://packagist.org/packages/hamzi/mooring)
[![PHP Version](https://img.shields.io/packagist/php-v/hamzi/mooring.svg)](https://packagist.org/packages/hamzi/mooring)
[![License](https://img.shields.io/packagist/l/hamzi/mooring.svg)](LICENSE)

Offline mode, background request syncing, and optional local-first model synchronization for Laravel applications. [Watch the 30s offline demo](https://github.com/hamdyelbatal122/mooring/releases/download/v0.2.4/mooring-demo.webm).

Install the package and your application continues working when connectivity drops: visited pages and assets load from cache, offline mutations from forms, `fetch()`, and `XMLHttpRequest` (Axios, Inertia, jQuery) are queued in IndexedDB, and everything replays automatically in order once the connection returns with fresh CSRF tokens and idempotency protection.

## Requirements

- PHP 8.2+
- Laravel 10, 11, 12, or 13
- HTTPS in production (browsers restrict Service Workers to `https://` and `localhost`)

## Installation

```bash
composer require hamzi/mooring
```

Laravel auto-discovers `MooringServiceProvider` and the `Mooring` facade. No controller, model, or view changes are needed to enable offline mode.

If your application uses cached routes or configuration, clear them after installation:

```bash
php artisan optimize:clear
```

To publish the configuration file (and optionally the customizable offline fallback view):

```bash
php artisan mooring:install
php artisan mooring:install --views
```

## How It Works

### 1. Offline Caching (Service Worker)

Mooring serves a root-scoped Service Worker at `/_mooring/sw.js` (`Service-Worker-Allowed: /`):

- **Pages & JSON `GET` requests:** Network-first with cache fallback and automatic eviction (`max_cached_pages`).
- **Static assets (CSS, JS, images, fonts):** Stale-while-revalidate with automatic eviction (`max_cached_assets`).
- **Uncached offline pages:** Serves `/_mooring/offline` (customizable via `resources/views/vendor/mooring/offline.blade.php` or the `offline_page` config key).

### 2. Offline Mutation Queue & Auto-Sync

When offline, mutating requests (`POST`, `PUT`, `PATCH`, `DELETE`) are captured and persisted in IndexedDB:

- Supports native HTML `<form>` submissions (including Laravel `_method` spoofing and file uploads), `fetch()`, and `XMLHttpRequest` (Axios, Inertia.js, jQuery).
- Returns a `202 Accepted` JSON response (`X-Mooring-Queued: true`) to `fetch()` / XHR callers so frontend code does not crash.
- Refreshes the CSRF token via `/_mooring/ping` right before replaying queued requests, updating both `X-CSRF-TOKEN` headers and `_token` fields.
- Sends a unique `X-Mooring-Idempotency-Key` header per queued request. `HandleOfflineIdempotency` uses atomic cache locks to prevent duplicate writes during unstable reconnections.
- Renders a Shadow DOM floating status indicator and Sync Center where users can retry or discard failed requests.

### Form Attributes

Exclude a specific form from offline interception:

```html
<form method="POST" action="/payments" data-mooring-ignore>
```

Set a custom label shown in the Sync Center:

```html
<form method="POST" action="/invoices" data-mooring-label="Save Invoice">
```

## Local-First Model Sync (Optional)

For models that need instant `0ms` offline queries, filtering, and relational creation offline (for example, creating a customer and an invoice for that customer while offline), add the `MooringSync` trait and register the model in `config/mooring.php`:

```php
use Hamzi\Mooring\Sync\MooringSync;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasUlids, MooringSync;

    protected array $syncable = ['name', 'phone'];

    public function scopeForMooringSync($query, $user)
    {
        return $query->where('team_id', $user?->team_id);
    }

    public function mooringSyncRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
        ];
    }
}
```

Register the model in `config/mooring.php` (or via `Mooring::registerModel(Customer::class)`) and run migrations to create the `mooring_changes` changelog table:

```bash
php artisan migrate
```

Query and mutate locally in the browser with automatic push/pull delta syncing and field-level conflict resolution:

```js
await window.Mooring.syncData();

const customers = await window.Mooring.table('customers')
    .where('name', 'contains', 'Ahmed')
    .orderBy('name', 'asc')
    .get();

const customer = await window.Mooring.table('customers').create({
    name: 'Ahmed Ali',
    phone: '01000000000',
});

await window.Mooring.table('invoices').create({
    customer_id: customer.id,
    total: 500,
});
```

## Configuration

Publish `config/mooring.php` with `php artisan mooring:install` to customize any option:

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `true` | Toggle Mooring globally (`MOORING_ENABLED`). |
| `prefix` | `_mooring` | Route prefix for internal endpoints (`sw.js`, `client.js`, `ping`, `offline`, `sync/*`). |
| `cache_version` | `v1` | Cache version string (`MOORING_CACHE_VERSION`). Bump to invalidate old caches. |
| `max_cached_pages` | `100` | Maximum cached pages before oldest entries are evicted. |
| `max_cached_assets` | `150` | Maximum cached static assets before oldest entries are evicted. |
| `offline_page` | `null` | Custom URL for the offline fallback page (defaults to `/_mooring/offline`). |
| `precache` | `['/']` | URLs cached proactively when the Service Worker installs. |
| `exclude` | `['_mooring/*', 'horizon/*', ...]` | Wildcard paths excluded from caching, injection, and interception. |
| `idempotency.enabled` | `true` | Enable idempotency middleware. |
| `idempotency.ttl` | `86400` | Cache TTL in seconds for stored idempotency responses. |
| `idempotency.cache_store` | `null` | Specific Laravel cache store for idempotency (`MOORING_CACHE_STORE`). Falls back to `file` on failure. |
| `idempotency.header` | `X-Mooring-Idempotency-Key` | Header name used for idempotency keys. |
| `sync.intercept_forms` | `true` | Intercept offline native HTML `<form>` submissions. |
| `sync.intercept_fetch` | `true` | Intercept offline `fetch()` mutations. |
| `sync.intercept_xhr` | `true` | Intercept offline `XMLHttpRequest` mutations (Axios, Inertia, jQuery). |
| `sync.max_retries` | `5` | Maximum retries for `5xx` server errors before marking an item failed. |
| `sync.ping_interval_ms` | `15000` | Interval in milliseconds for background sync checks while online. |
| `sync.clear_on_logout` | `true` | Clear local IndexedDB queue and caches on `/logout` form submission. |
| `sync_middleware` | `['web', 'auth']` | Middleware stack applied to `/_mooring/sync/pull` and `/_mooring/sync/push`. |
| `conflict_resolver` | `FieldLastWriteWinsResolver::class` | Strategy class implementing `Hamzi\Mooring\Contracts\ConflictResolver`. |
| `models` | `[]` | Eloquent models registered for local-first sync. |
| `widget.enabled` | `true` | Render the floating status pill and Sync Center. |
| `widget.position` | `bottom-right` | `bottom-right`, `bottom-left`, `top-right`, or `top-left`. |
| `widget.theme` | `auto` | `auto`, `light`, or `dark`. |
| `widget.show_when_online` | `false` | Show the pill even when online with an empty queue. |
| `widget.dir` | `auto` | `auto`, `ltr`, or `rtl`. |

## JavaScript API

```js
window.Mooring.isOnline();
await window.Mooring.sync();
await window.Mooring.syncData();
await window.Mooring.getQueue();
await window.Mooring.clearQueue();
await window.Mooring.clearCache();

// Events: queued, synced, failed, local-write, data-synced, data-rejected
const unsubscribe = window.Mooring.on('synced', ({ item, status }) => {
    console.log(item.label, status);
});
```

## Extending

Mooring binds its core abstractions in the Laravel container so you can swap them cleanly:

- `Hamzi\Mooring\Contracts\ConflictResolver` (default: `FieldLastWriteWinsResolver`)
- `Hamzi\Mooring\Contracts\IdempotencyStore` (default: `CacheIdempotencyStore`)

```php
use Hamzi\Mooring\Facades\Mooring;

Mooring::registerModel(App\Models\Customer::class);
```

## Testing

```bash
composer test
```

## License

MIT. See [LICENSE](LICENSE).
