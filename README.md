# Anchor

Offline support and background request syncing for Laravel applications.

Anchor registers a Service Worker and a lightweight client script automatically after installation. Visited pages and static assets are cached for offline access, offline form submissions and `fetch` mutations are queued in IndexedDB, and queued requests are replayed in order once connectivity returns.

## Requirements

- PHP 8.2+
- Laravel 10, 11, 12, or 13

## Installation

```bash
composer require hamzi/anchor
```

Laravel auto-discovers `AnchorServiceProvider`, registers the `/_anchor/*` routes, and attaches the required middleware to the `web` and `api` groups. No code changes are required in your controllers, models, or views.

To publish the configuration file (and optionally the customizable offline page view):

```bash
php artisan anchor:install
php artisan anchor:install --views
```

## Behavior

- **Page & asset caching:** The Service Worker (`/_anchor/sw.js`) uses a network-first strategy for HTML pages and JSON `GET` requests, and stale-while-revalidate for static assets.
- **Custom offline page:** Uncached pages fall back to `/_anchor/offline` (customizable by publishing `resources/views/vendor/anchor/offline.blade.php` or setting `offline_page` in `config/anchor.php` to any route in your app).
- **Offline queue:** When offline, `POST`, `PUT`, `PATCH`, and `DELETE` requests from `fetch()`, `XMLHttpRequest` (Axios, Inertia.js, jQuery), and standard HTML `<form>` submissions (including `_method` spoofing and file inputs) are stored in IndexedDB.
- **CSRF refresh:** Before replaying queued requests, the client hits `/_anchor/ping` to fetch a fresh CSRF token and updates both `X-CSRF-TOKEN` headers and `_token` fields.
- **Idempotency:** Each queued request is sent with an `X-Anchor-Idempotency-Key` header. `HandleOfflineIdempotency` caches non-5xx responses by key to prevent duplicate writes during unstable connections.
- **Status widget:** A Shadow DOM floating indicator displays offline/syncing state and lets users retry or discard failed requests.

## Configuration

See `config/anchor.php` for all available options:

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `true` | Toggle Anchor on or off (`ANCHOR_ENABLED`). |
| `prefix` | `_anchor` | Route prefix for `sw.js`, `client.js`, and `ping`. |
| `cache_version` | `v1` | Cache namespace version (`ANCHOR_CACHE_VERSION`). |
| `max_cached_pages` | `100` | Maximum cached pages before oldest entries are evicted. |
| `max_cached_assets` | `150` | Maximum cached static assets before oldest entries are evicted. |
| `offline_page` | `null` | Custom URL for the offline fallback page (defaults to `/_anchor/offline`). |
| `precache` | `['/']` | URLs cached when the Service Worker installs. |
| `exclude` | `['_anchor/*', 'horizon/*', ...]` | Wildcard paths excluded from caching and interception. |
| `idempotency.enabled` | `true` | Enable idempotency middleware. |
| `idempotency.ttl` | `86400` | Cache TTL in seconds for idempotency responses. |
| `sync.intercept_forms` | `true` | Intercept offline HTML form submissions. |
| `sync.intercept_fetch` | `true` | Intercept offline `fetch()` mutations. |
| `sync.intercept_xhr` | `true` | Intercept offline `XMLHttpRequest` mutations (Axios, Inertia, jQuery). |
| `sync_middleware` | `['web', 'auth']` | Middleware applied to `/_anchor/sync/pull` and `/_anchor/sync/push`. |
| `models` | `[]` | Eloquent model classes registered for local-first sync. |
| `widget.enabled` | `true` | Render the floating status widget. |
| `widget.position` | `bottom-right` | `bottom-right`, `bottom-left`, `top-right`, or `top-left`. |

## JavaScript API

```js
await window.Anchor.sync();

const items = await window.Anchor.getQueue();

window.Anchor.isOnline();

window.Anchor.on('queued', (item) => console.log(item));
window.Anchor.on('synced', ({ item, status }) => console.log(item, status));
window.Anchor.on('failed', ({ item, error }) => console.error(item, error));
```

To opt a specific form out of offline interception:

```html
<form method="POST" action="/payments" data-anchor-ignore>
```

## Local-First Model Sync (Optional)

For models that require instant offline queries, search, and relational creation offline, add the `AnchorSync` trait and register the model in `config/anchor.php`:

```php
use Hamzi\Anchor\Sync\AnchorSync;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasUlids, AnchorSync;

    protected array $syncable = ['name', 'phone'];

    public function scopeForAnchorSync($query, $user)
    {
        return $query->where('team_id', $user?->team_id);
    }
}
```

Run `php artisan migrate` to create the `anchor_changes` changelog table, then query and mutate locally in the browser with automatic push/pull delta syncing and field-level conflict resolution:

```js
await window.Anchor.syncData();

const customers = await window.Anchor.table('customers')
    .where('name', 'contains', 'Ahmed')
    .orderBy('name', 'asc')
    .get();

const customer = await window.Anchor.table('customers').create({
    name: 'Ahmed Ali',
    phone: '01000000000',
});

await window.Anchor.table('invoices').create({
    customer_id: customer.id,
    total: 500,
});
```

## Testing

```bash
composer test
```

## License

MIT. See [LICENSE](LICENSE).
