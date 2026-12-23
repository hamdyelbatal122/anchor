<?php

namespace Hamzi\Mooring\Tests;

use Hamzi\Mooring\MooringServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            MooringServiceProvider::class,
        ];
    }
}
