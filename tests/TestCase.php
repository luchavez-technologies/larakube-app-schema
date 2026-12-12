<?php

namespace LaraKube\AppSchema\Tests;

use LaraKube\AppSchema\AppSchemaServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function getPackageProviders($app)
    {
        return [
            AppSchemaServiceProvider::class,
        ];
    }
}
