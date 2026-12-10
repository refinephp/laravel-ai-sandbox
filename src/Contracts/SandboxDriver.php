<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Contracts;

use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;

/**
 * Starts sandboxes on one kind of infrastructure, such as Docker or a hosted
 * code execution service.
 */
interface SandboxDriver
{
    /**
     * Start a sandbox for the given session.
     *
     * Starting may be deferred until the sandbox is first used. The returned
     * sandbox begins with an empty workspace directory unless it also
     * implements {@see MountsWorkspace}.
     *
     * @throws SandboxException
     */
    public function start(SessionKey $key): Sandbox;
}
