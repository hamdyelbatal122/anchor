<?php

namespace Hamzi\Mooring\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

class MooringController extends Controller
{
    public function serviceWorker(): Response
    {
        $path = __DIR__.'/../../../resources/js/sw.js';
        $script = file_exists($path) ? (string) file_get_contents($path) : '';

        $prefix = '/'.trim((string) config('mooring.prefix', '_mooring'), '/');
        $offlineUrl = config('mooring.offline_page') ?: "{$prefix}/offline";

        $swConfig = json_encode([
            'cacheVersion' => (string) config('mooring.cache_version', 'v1'),
            'precache' => array_values((array) config('mooring.precache', ['/'])),
            'exclude' => array_values((array) config('mooring.exclude', [])),
            'prefix' => $prefix,
            'offlineUrl' => (string) $offlineUrl,
            'maxCachedPages' => max(10, (int) config('mooring.max_cached_pages', 100)),
            'maxCachedAssets' => max(10, (int) config('mooring.max_cached_assets', 150)),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $body = "self.__MOORING_SW_CONFIG__ = {$swConfig};\n".$script;

        return new Response($body, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Service-Worker-Allowed' => '/',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }

    public function clientScript(): Response
    {
        $path = __DIR__.'/../../../resources/js/client.js';
        $script = file_exists($path) ? (string) file_get_contents($path) : '';

        return new Response($script, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function ping(): JsonResponse
    {
        return new JsonResponse([
            'ok' => true,
            'csrf_token' => csrf_token(),
            'timestamp' => now()->toIso8601String(),
        ], 200, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    public function offline(): Response
    {
        return new Response(view('mooring::offline')->render(), 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
