<?php

namespace Hamzi\Anchor\Tests;

use Hamzi\Anchor\AnchorServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            AnchorServiceProvider::class,
        ];
    }
}
