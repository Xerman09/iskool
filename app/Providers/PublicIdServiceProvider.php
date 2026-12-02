<?php

namespace App\Providers;

use App\Routing\OpaqueUrlGenerator;
use Illuminate\Support\ServiceProvider;

/**
 * Swaps Laravel's URL generator for one that can write tokens.
 *
 * This repeats the body of RoutingServiceProvider::registerUrlGenerator() with
 * one word changed, because there is no seam for subclassing it. Laravel's own
 * extend() callbacks - the session resolver, the key resolver and the rebinding
 * that keeps the route collection fresh - were registered against 'url' before
 * this provider runs and still apply to whatever the binding resolves to, so
 * signed URLs and cached routes keep working.
 *
 * If a future upgrade changes that method, this is the one place to compare
 * against: vendor/laravel/framework/src/Illuminate/Routing/RoutingServiceProvider.php
 */
class PublicIdServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('url', function ($app) {
            $routes = $app['router']->getRoutes();

            $app->instance('routes', $routes);

            return new OpaqueUrlGenerator(
                $routes,
                $app->rebinding('request', function ($app, $request) {
                    $app['url']->setRequest($request);
                }),
                $app['config']['app.asset_url']
            );
        });
    }
}
