<?php

return [

    'enabled' => env('MOORING_ENABLED', true),

    'prefix' => '_mooring',

    'cache_version' => env('MOORING_CACHE_VERSION', 'v1'),

    'max_cached_pages' => 100,

    'max_cached_assets' => 150,

    'offline_page' => null,

    'precache' => [
        '/',
    ],

    'exclude' => [
        '_mooring/*',
        '_debugbar/*',
        'horizon/*',
        'telescope/*',
        'pulse/*',
        'livewire/*',
        'broadcasting/*',
        'logout',
    ],

    'idempotency' => [
        'enabled' => true,
        'ttl' => 86400,
        'cache_store' => env('MOORING_CACHE_STORE', null),
        'header' => 'X-Mooring-Idempotency-Key',
    ],

    'sync' => [
        'intercept_forms' => true,
        'intercept_fetch' => true,
        'intercept_xhr' => true,
        'max_retries' => 5,
        'ping_interval_ms' => 15000,
        'clear_on_logout' => true,
    ],

    'sync_middleware' => ['web', 'auth'],

    'conflict_resolver' => \Hamzi\Mooring\Sync\Resolvers\FieldLastWriteWinsResolver::class,

    'models' => [
        // App\Models\Customer::class,
    ],

    'widget' => [
        'enabled' => true,
        'position' => 'bottom-right',
        'theme' => 'auto',
        'show_when_online' => false,
        'dir' => 'auto',
    ],

];
