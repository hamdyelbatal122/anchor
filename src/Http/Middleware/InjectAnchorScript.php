<?php

namespace Hamzi\Anchor\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InjectAnchorScript
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if (! $this->shouldInject($request, $response)) {
            return $response;
        }

        $content = $response->getContent();

        if (! is_string($content) || stripos($content, '</body>') === false) {
            return $response;
        }

        if (str_contains($content, 'window.__ANCHOR__')) {
            return $response;
        }

        $snippet = $this->buildSnippet();
        $updated = preg_replace('/<\/body>/i', $snippet."\n</body>", $content, 1);

        if (is_string($updated)) {
            $response->setContent($updated);
            $response->headers->remove('Content-Length');
        }

        return $response;
    }

    protected function shouldInject(Request $request, Response $response): bool
    {
        if (! config('anchor.enabled', true)) {
            return false;
        }

        if (! $request->isMethod('GET') || $request->ajax() || $request->expectsJson()) {
            return false;
        }

        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return false;
        }

        if ($response->isRedirection() || $response->getStatusCode() >= 400) {
            return false;
        }

        $contentType = (string) $response->headers->get('Content-Type', '');
        if (! str_contains(strtolower($contentType), 'text/html')) {
            return false;
        }

        foreach ((array) config('anchor.exclude', []) as $pattern) {
            if ($request->is($pattern)) {
                return false;
            }
        }

        return true;
    }

    protected function buildSnippet(): string
    {
        $prefix = '/'.trim((string) config('anchor.prefix', '_anchor'), '/');
        $version = rawurlencode((string) config('anchor.cache_version', 'v1'));

        $clientConfig = json_encode([
            'prefix' => $prefix,
            'swUrl' => "{$prefix}/sw.js",
            'pingUrl' => "{$prefix}/ping",
            'syncPullUrl' => "{$prefix}/sync/pull",
            'syncPushUrl' => "{$prefix}/sync/push",
            'cacheVersion' => (string) config('anchor.cache_version', 'v1'),
            'exclude' => array_values((array) config('anchor.exclude', [])),
            'idempotencyHeader' => (string) config('anchor.idempotency.header', 'X-Anchor-Idempotency-Key'),
            'sync' => [
                'interceptForms' => (bool) config('anchor.sync.intercept_forms', true),
                'interceptFetch' => (bool) config('anchor.sync.intercept_fetch', true),
                'interceptXhr' => (bool) config('anchor.sync.intercept_xhr', true),
                'maxRetries' => (int) config('anchor.sync.max_retries', 5),
                'pingIntervalMs' => (int) config('anchor.sync.ping_interval_ms', 15000),
                'clearOnLogout' => (bool) config('anchor.sync.clear_on_logout', true),
            ],
            'widget' => [
                'enabled' => (bool) config('anchor.widget.enabled', true),
                'position' => (string) config('anchor.widget.position', 'bottom-right'),
                'theme' => (string) config('anchor.widget.theme', 'auto'),
                'showWhenOnline' => (bool) config('anchor.widget.show_when_online', false),
                'dir' => (string) config('anchor.widget.dir', 'auto'),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return "<script>window.__ANCHOR__={$clientConfig};</script>"
            ."<script src=\"{$prefix}/client.js?v={$version}\" defer></script>";
    }
}
