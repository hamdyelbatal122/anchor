<?php

namespace Hamzi\Mooring\Sync;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class SyncRegistry
{
    /** @var array<string, class-string<Model>> */
    protected array $models = [];

    /**
     * @param  array<int, class-string<Model>>  $models
     */
    public function __construct(array $models = [])
    {
        foreach ($models as $modelClass) {
            $this->register($modelClass);
        }
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function register(string $modelClass): void
    {
        if (! is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException("{$modelClass} must extend ".Model::class);
        }

        /** @var Model $instance */
        $instance = new $modelClass;
        $table = method_exists($instance, 'mooringSyncTable')
            ? $instance->mooringSyncTable()
            : $instance->getTable();

        $this->models[$table] = $modelClass;
    }

    /**
     * @return array<string, class-string<Model>>
     */
    public function all(): array
    {
        return $this->models;
    }

    /**
     * @return class-string<Model>|null
     */
    public function resolve(string $table): ?string
    {
        return $this->models[$table] ?? null;
    }

    public function has(string $table): bool
    {
        return isset($this->models[$table]);
    }
}
