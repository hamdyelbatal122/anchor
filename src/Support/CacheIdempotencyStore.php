<?php

namespace Hamzi\Mooring\Support;

use Hamzi\Mooring\Contracts\IdempotencyStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;

class CacheIdempotencyStore implements IdempotencyStore
{
    public function __construct(protected ?string $storeName = null) {}

    public function get(string $key): mixed
    {
        try {
            return $this->repository()->get($key);
        } catch (\Throwable) {
            try {
                return Cache::store('file')->get($key);
            } catch (\Throwable) {
                return null;
            }
        }
    }

    public function put(string $key, mixed $value, int $ttl): void
    {
        try {
            $this->repository()->put($key, $value, $ttl);
        } catch (\Throwable) {
            try {
                Cache::store('file')->put($key, $value, $ttl);
            } catch (\Throwable) {
            }
        }
    }

    public function acquireLock(string $lockKey, int $seconds = 15, int $waitSeconds = 5): ?Lock
    {
        try {
            $store = $this->repository()->getStore();
            if ($store instanceof LockProvider) {
                $lock = $store->lock($lockKey, $seconds);
                if ($lock->block($waitSeconds)) {
                    return $lock;
                }
            }
        } catch (\Throwable) {
            try {
                $fileStore = Cache::store('file')->getStore();
                if ($fileStore instanceof LockProvider) {
                    $lock = $fileStore->lock($lockKey, $seconds);
                    if ($lock->block($waitSeconds)) {
                        return $lock;
                    }
                }
            } catch (\Throwable) {
            }
        }

        return null;
    }

    protected function repository(): CacheRepository
    {
        return $this->storeName ? Cache::store($this->storeName) : Cache::store();
    }
}
