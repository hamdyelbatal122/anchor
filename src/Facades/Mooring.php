<?php

namespace Hamzi\Mooring\Facades;

use Hamzi\Mooring\MooringManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Facade;

/**
 * @method static bool isEnabled()
 * @method static void registerModel(string $modelClass)
 * @method static array<string, class-string> models()
 * @method static array<string, mixed> pull(?Authenticatable $user, int $cursor = 0, ?array $tables = null)
 * @method static array<string, mixed> push(?Authenticatable $user, array $mutations)
 *
 * @see MooringManager
 */
class Mooring extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return MooringManager::class;
    }
}
