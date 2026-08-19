<?php

namespace Jegjessing\NplusoneAutofix;

use Jegjessing\NplusoneAutofix\Commands\AutoFixNplusOneCommand;
use Illuminate\Support\ServiceProvider;

class NplusoneAutofixServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nplusone-autofix.php', 'nplusone-autofix');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/nplusone-autofix.php' => $this->app->configPath('nplusone-autofix.php'),
            ], 'nplusone-autofix-config');

            $this->commands([
                AutoFixNplusOneCommand::class,
            ]);
        }
    }
}
