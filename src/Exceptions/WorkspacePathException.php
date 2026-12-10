<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Exceptions;

/**
 * A workspace path is malformed or points outside the session's workspace.
 */
final class WorkspacePathException extends SandboxException {}
