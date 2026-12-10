<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Tests\Fixtures;

use RefinePhp\LaravelAiSandbox\Contracts\MountsWorkspace;

/**
 * A sandbox that declares its workspace directory is the stored workspace.
 */
final class MountedSandbox extends RecordingSandbox implements MountsWorkspace {}
