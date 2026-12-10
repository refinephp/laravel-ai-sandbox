<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Tests;

use Laravel\Ai\AiServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use RefinePhp\LaravelAiSandbox\LaravelAiSandboxServiceProvider;

abstract class TestCase extends Orchestra
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            AiServiceProvider::class,
            LaravelAiSandboxServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('filesystems.default', 'local');
        $app['config']->set('ai-sandbox.workspace.disk', 'workspaces');
        $app['config']->set('filesystems.disks.workspaces', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/workspaces'),
            'throw' => false,
        ]);
    }
}
