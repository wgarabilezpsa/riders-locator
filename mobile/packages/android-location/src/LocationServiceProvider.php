<?php

namespace Riders\AndroidLocation;

use Illuminate\Support\ServiceProvider;

class LocationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PrepareGuidanceBuild::class]);
        }
    }
}
