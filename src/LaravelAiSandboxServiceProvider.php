<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class LaravelAiSandboxServiceProvider extends ServiceProvider
{
    /**
     * Queue events after which sandboxes started by the job are stopped.
     */
    private const JOB_FINISHED_EVENTS = [
        'Illuminate\Queue\Events\JobProcessed',
        'Illuminate\Queue\Events\JobFailed',
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai-sandbox.php', 'ai-sandbox');

        $this->app->singleton(SandboxManager::class, fn (Container $app): SandboxManager => new SandboxManager($app));

        $this->app->alias(SandboxManager::class, 'ai-sandbox');
    }

    public function boot(): void
    {
        $this->stopSandboxesWhenWorkEnds();

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/ai-sandbox.php' => config_path('ai-sandbox.php'),
        ], ['ai-sandbox', 'ai-sandbox-config']);
    }

    /**
     * A sandbox is only useful to the request or job that started it, so it is
     * stopped as soon as that work ends instead of idling until it expires.
     */
    private function stopSandboxesWhenWorkEnds(): void
    {
        $stop = function (): void {
            if ($this->app->resolved(SandboxManager::class)) {
                $this->app->make(SandboxManager::class)->stopAll();
            }
        };

        if ($this->app instanceof Application) {
            $this->app->terminating($stop);
        }

        $this->app->make(Dispatcher::class)->listen(self::JOB_FINISHED_EVENTS, $stop);
    }
}
