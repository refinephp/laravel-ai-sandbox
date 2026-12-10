<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Contracts;

/**
 * Marks a {@see Sandbox} whose workspace directory is the session's workspace
 * storage itself, for example a network filesystem mounted into the sandbox.
 *
 * Commands in such a sandbox read and write the stored files directly, so the
 * package does not copy files in before a command or back out after it.
 */
interface MountsWorkspace {}
