<?php

namespace Hamzi\Mooring\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InjectMooringScript
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if (! $this->shouldInject($request, $response)) {
            return $response;
        }

        $content = $response->getContent();

        if (! is_string($content)) {
            return $response;
        }

        $pos = strripos($content, '</body>');
        if ($pos === false || str_contains($content, 'window.__MOORING__')) {
            return $response;
        }

        $snippet = $this->buildSnippet($request);
        $updated = substr_replace($content, $snippet."\n</body>", $pos, 7);

        $response->setContent($updated);
        $response->headers->remove('Content-Length');

        return $response;
    }

    protected function shouldInject(Request $request, Response $response): bool
    {
        if (! config('mooring.enabled', true)) {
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

        foreach ((array) config('mooring.exclude', []) as $pattern) {
            if ($request->is($pattern)) {
                return false;
            }
        }

        return true;
    }

    protected function buildSnippet(Request $request): string
    {
        $base = rtrim($request->getBaseUrl(), '/');
        $prefix = $base.'/'.trim((string) config('mooring.prefix', '_mooring'), '/');
        $version = rawurlencode((string) config('mooring.cache_version', 'v1'));

        $clientConfig = json_encode([
            'prefix' => $prefix,
            'swUrl' => "{$prefix}/sw.js",
            'pingUrl' => "{$prefix}/ping",
            'syncPullUrl' => "{$prefix}/sync/pull",
            'syncPushUrl' => "{$prefix}/sync/push",
            'hasModels' => count((array) config('mooring.models', [])) > 0,
            'cacheVersion' => (string) config('mooring.cache_version', 'v1'),
            'exclude' => array_values((array) config('mooring.exclude', [])),
            'idempotencyHeader' => (string) config('mooring.idempotency.header', 'X-Mooring-Idempotency-Key'),
            'sync' => [
                'interceptForms' => (bool) config('mooring.sync.intercept_forms', true),
                'interceptFetch' => (bool) config('mooring.sync.intercept_fetch', true),
                'interceptXhr' => (bool) config('mooring.sync.intercept_xhr', true),
                'maxRetries' => (int) config('mooring.sync.max_retries', 5),
                'pingIntervalMs' => (int) config('mooring.sync.ping_interval_ms', 15000),
                'clearOnLogout' => (bool) config('mooring.sync.clear_on_logout', true),
            ],
            'widget' => [
                'enabled' => (bool) config('mooring.widget.enabled', true),
                'position' => (string) config('mooring.widget.position', 'bottom-right'),
                'theme' => (string) config('mooring.widget.theme', 'auto'),
                'showWhenOnline' => (bool) config('mooring.widget.show_when_online', false),
                'dir' => (string) config('mooring.widget.dir', 'auto'),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return "<script>window.__MOORING__={$clientConfig};</script>"
            ."<script src=\"{$prefix}/client.js?v={$version}\" defer></script>";
    }
}
