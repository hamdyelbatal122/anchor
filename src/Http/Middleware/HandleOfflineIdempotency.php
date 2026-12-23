<?php

namespace Hamzi\Anchor\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class HandleOfflineIdempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('anchor.enabled', true) || ! config('anchor.idempotency.enabled', true)) {
            return $next($request);
        }

        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $headerName = (string) config('anchor.idempotency.header', 'X-Anchor-Idempotency-Key');
        $key = trim((string) $request->header($headerName, ''));

        if ($key === '') {
            return $next($request);
        }

        $cacheKey = $this->buildCacheKey($request, $key);

        $cached = $this->safeCacheGet($cacheKey);
        if (is_array($cached)) {
            return $this->rebuildCachedResponse($cached);
        }

        $lock = $this->acquireLock($cacheKey.':lock');

        try {
            $cached = $this->safeCacheGet($cacheKey);
            if (is_array($cached)) {
                return $this->rebuildCachedResponse($cached);
            }

            /** @var Response $response */
            $response = $next($request);

            if ($response->getStatusCode() < 500) {
                $ttl = max(60, (int) config('anchor.idempotency.ttl', 86400));

                $this->safeCachePut($cacheKey, [
                    'status' => $response->getStatusCode(),
                    'content' => $response->getContent(),
                    'content_type' => $response->headers->get('Content-Type', 'application/json'),
                    'location' => $response->headers->get('Location'),
                ], $ttl);
            }

            return $response;
        } finally {
            if ($lock !== null) {
                try {
                    $lock->release();
                } catch (\Throwable) {
                }
            }
        }
    }

    protected function acquireLock(string $lockKey): ?Lock
    {
        try {
            $store = $this->cacheStore()->getStore();
            if ($store instanceof LockProvider) {
                $lock = $store->lock($lockKey, 15);
                if ($lock->block(5)) {
                    return $lock;
                }
            }
        } catch (\Throwable) {
            try {
                $fileStore = Cache::store('file')->getStore();
                if ($fileStore instanceof LockProvider) {
                    $lock = $fileStore->lock($lockKey, 15);
                    if ($lock->block(5)) {
                        return $lock;
                    }
                }
            } catch (\Throwable) {
            }
        }

        return null;
    }

    protected function safeCacheGet(string $key): mixed
    {
        try {
            return $this->cacheStore()->get($key);
        } catch (\Throwable) {
            try {
                return Cache::store('file')->get($key);
            } catch (\Throwable) {
                return null;
            }
        }
    }

    protected function safeCachePut(string $key, mixed $value, int $ttl): void
    {
        try {
            $this->cacheStore()->put($key, $value, $ttl);
        } catch (\Throwable) {
            try {
                Cache::store('file')->put($key, $value, $ttl);
            } catch (\Throwable) {
            }
        }
    }

    protected function buildCacheKey(Request $request, string $idempotencyKey): string
    {
        $actor = $request->user()?->getAuthIdentifier();
        if ($actor === null) {
            $actor = $request->hasSession() ? $request->session()->getId() : $request->ip();
        }

        return 'anchor:idempotency:'.sha1(implode('|', [
            (string) $actor,
            $request->method(),
            $request->path(),
            $idempotencyKey,
        ]));
    }

    protected function cacheStore(): CacheRepository
    {
        $store = config('anchor.idempotency.cache_store');

        return $store ? Cache::store($store) : Cache::store();
    }

    /**
     * @param  array{status: int, content: string|false, content_type: string|null, location: string|null}  $cached
     */
    protected function rebuildCachedResponse(array $cached): Response
    {
        $headers = [
            'X-Anchor-Replayed' => 'true',
        ];

        if (! empty($cached['content_type'])) {
            $headers['Content-Type'] = $cached['content_type'];
        }

        if (! empty($cached['location'])) {
            $headers['Location'] = $cached['location'];
        }

        return new Response(
            is_string($cached['content']) ? $cached['content'] : '',
            (int) $cached['status'],
            $headers
        );
    }
}
