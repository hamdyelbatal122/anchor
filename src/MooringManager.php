<?php

namespace Hamzi\Mooring;

use Hamzi\Mooring\Sync\SyncEngine;
use Hamzi\Mooring\Sync\SyncRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

class MooringManager
{
    public function __construct(
        protected SyncRegistry $registry,
        protected SyncEngine $engine,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('mooring.enabled', true);
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function registerModel(string $modelClass): void
    {
        $this->registry->register($modelClass);
    }

    /**
     * @return array<string, class-string<Model>>
     */
    public function models(): array
    {
        return $this->registry->all();
    }

    /**
     * @param  array<int, string>|null  $tables
     * @return array<string, mixed>
     */
    public function pull(?Authenticatable $user, int $cursor = 0, ?array $tables = null): array
    {
        return $this->engine->pull($user, $cursor, $tables);
    }

    /**
     * @param  array<int, array<string, mixed>>  $mutations
     * @return array<string, mixed>
     */
    public function push(?Authenticatable $user, array $mutations): array
    {
        return $this->engine->push($user, $mutations);
    }
}
