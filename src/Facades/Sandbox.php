<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Facades;

use Illuminate\Support\Facades\Facade;
use RefinePhp\LaravelAiSandbox\Contracts\SandboxDriver;
use RefinePhp\LaravelAiSandbox\SandboxManager;
use RefinePhp\LaravelAiSandbox\SandboxSession;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandboxDriver;
use RefinePhp\LaravelAiSandbox\Workspace\Workspace;

/**
 * @method static SandboxSession for(string|int|\Stringable $sessionKey, ?string $driver = null)
 * @method static Workspace workspace(string|int|\Stringable $sessionKey)
 * @method static SandboxDriver driver(?string $name = null)
 * @method static SandboxManager extend(string $name, \Closure $creator)
 * @method static FakeSandboxDriver fake(array<array-key, mixed> $results = [])
 * @method static string getDefaultDriver()
 * @method static void stopAll()
 *
 * @see SandboxManager
 */
final class Sandbox extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return SandboxManager::class;
    }
}
