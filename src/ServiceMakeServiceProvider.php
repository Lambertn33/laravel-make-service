<?php

namespace Lambertns\MakeService;

use Illuminate\Support\ServiceProvider;

class ServiceMakeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                MakeServiceCommand::class,
            ]);

            $this->publishes([
                __DIR__ . '/../stubs/service.stub' => base_path('stubs/service.stub'),
            ], 'make-service-stubs');
        }
    }
}
