<?php

namespace Rankast\Connector;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Rankast\Connector\Console\CheckCommand;
use Rankast\Connector\Console\DisconnectCommand;
use Rankast\Connector\Console\PairCommand;
use Rankast\Connector\Content\Authors;
use Rankast\Connector\Content\ContentRepository;
use Rankast\Connector\Content\EloquentPosts;
use Rankast\Connector\Content\Mapping;
use Rankast\Connector\Content\Taxonomy;
use Rankast\Connector\Media\Images;

/**
 * Il connector Rankast dentro un'applicazione Laravel qualsiasi.
 *
 * Non aggiunge middleware globali, non tocca le rotte dell'applicazione e
 * non registra observer: espone un gruppo di rotte sotto un prefisso e
 * scrive sui modelli che gli indichi in config/rankast.php.
 */
class RankastServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/rankast.php', 'rankast');

        $this->app->singleton(Mapping::class, fn () => Mapping::fromConfig());

        $this->app->singleton(Store::class, fn () => new Store(
            (string) config('rankast.table', 'rankast_store'),
            config('rankast.connection'),
        ));

        $this->app->singleton(Images::class, fn ($app) => new Images(
            $app->make(Store::class),
            (array) config('rankast.media', []),
        ));

        $this->app->singleton(Authors::class);
        $this->app->singleton(Taxonomy::class);
        $this->app->singleton(Pairing::class);
        $this->app->singleton(Diagnostics::class);

        // Il contenuto che non si descrive con una mappatura si può servire
        // da sé: basta rilegare questa interfaccia (vedi ContentRepository).
        $this->app->bind(ContentRepository::class, EloquentPosts::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/rankast.php' => config_path('rankast.php'),
            ], 'rankast-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'rankast-migrations');

            $this->commands([
                PairCommand::class,
                CheckCommand::class,
                DisconnectCommand::class,
            ]);
        }

        if (config('rankast.enabled', true)) {
            $this->registerRoutes();
        }
    }

    private function registerRoutes(): void
    {
        $group = ['prefix' => (string) config('rankast.route.prefix', 'rankast/v1')];

        if ($domain = config('rankast.route.domain')) {
            $group['domain'] = $domain;
        }

        if ($middleware = (array) config('rankast.route.middleware', [])) {
            $group['middleware'] = $middleware;
        }

        Route::group($group, function () {
            $this->loadRoutesFrom(__DIR__.'/../routes/rankast.php');
        });
    }
}
