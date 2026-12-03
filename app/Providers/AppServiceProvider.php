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
        // New Wialon positions are shown live through Firestore when the Firebase credentials are set.
        $this->app->bind(\App\Services\Wialon\LocationSink::class, fn () => config('wialon.firestore') && filled(config('firebase.projects.app.credentials'))
            ? new \App\Services\Wialon\FirestoreLocationSink()
            : new \App\Services\Wialon\NullLocationSink());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
