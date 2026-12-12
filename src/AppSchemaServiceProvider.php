<?php

namespace LaraKube\AppSchema;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class AppSchemaServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('app-schema');
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(AppSchema::class);
    }
}
