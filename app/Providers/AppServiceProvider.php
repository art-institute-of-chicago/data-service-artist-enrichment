<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\AggregatorClient::class);
        $this->app->singleton(\App\Services\WikidataService::class);
        $this->app->singleton(\App\Services\FuzzyMatcher::class);
        $this->app->singleton(\App\Services\GndService::class);
        $this->app->singleton(\App\Services\ArtistEnrichmentService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
