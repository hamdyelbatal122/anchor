<?php

namespace Hamzi\Mooring\Contracts;

use Illuminate\Contracts\Cache\Lock;

interface IdempotencyStore
{
    public function get(string $key): mixed;

    public function put(string $key, mixed $value, int $ttl): void;

    public function acquireLock(string $lockKey, int $seconds = 15, int $waitSeconds = 5): ?Lock;
}
