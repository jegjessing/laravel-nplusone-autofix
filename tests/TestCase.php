<?php

namespace Jegjessing\NplusoneAutofix\Tests;

use Jegjessing\NplusoneAutofix\NplusoneAutofixServiceProvider;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [NplusoneAutofixServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('nplusone-autofix.anthropic.api_key', 'test-key');
        $app['config']->set('nplusone-autofix.anthropic.base_url', 'https://api.anthropic.test');
        $app['config']->set('nplusone-autofix.anthropic.model', 'claude-test');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('nplusone_warnings', function (Blueprint $table) {
            $table->id();
            $table->text('sql');
            $table->string('location');
            $table->timestamps();
        });
    }
}
