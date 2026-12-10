<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Exceptions;

/**
 * A session key cannot be turned into a workspace path.
 */
final class InvalidSessionKeyException extends SandboxException {}
