<?php

namespace Hamzi\Mooring\Http\Middleware;

use Closure;
use Hamzi\Mooring\Contracts\IdempotencyStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HandleOfflineIdempotency
{
    public function __construct(protected IdempotencyStore $store) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('mooring.enabled', true) || ! config('mooring.idempotency.enabled', true)) {
            return $next($request);
        }

        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $headerName = (string) config('mooring.idempotency.header', 'X-Mooring-Idempotency-Key');
        $key = trim((string) $request->header($headerName, ''));

        if ($key === '') {
            return $next($request);
        }

        $cacheKey = $this->buildCacheKey($request, $key);

        $cached = $this->store->get($cacheKey);
        if (is_array($cached)) {
            return $this->rebuildCachedResponse($cached);
        }

        $lock = $this->store->acquireLock($cacheKey.':lock');

        try {
            $cached = $this->store->get($cacheKey);
            if (is_array($cached)) {
                return $this->rebuildCachedResponse($cached);
            }

            /** @var Response $response */
            $response = $next($request);

            if ($response->getStatusCode() < 500) {
                $ttl = max(60, (int) config('mooring.idempotency.ttl', 86400));

                $this->store->put($cacheKey, [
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

    protected function buildCacheKey(Request $request, string $idempotencyKey): string
    {
        $actor = $request->user()?->getAuthIdentifier();
        if ($actor === null) {
            $actor = $request->hasSession() ? $request->session()->getId() : $request->ip();
        }

        return 'mooring:idempotency:'.sha1(implode('|', [
            (string) $actor,
            $request->method(),
            $request->path(),
            $idempotencyKey,
        ]));
    }

    /**
     * @param  array{status: int, content: string|false, content_type: string|null, location: string|null}  $cached
     */
    protected function rebuildCachedResponse(array $cached): Response
    {
        $headers = [
            'X-Mooring-Replayed' => 'true',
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
