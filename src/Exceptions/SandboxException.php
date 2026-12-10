<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Exceptions;

use RuntimeException;

/**
 * Base class for every failure this package raises.
 *
 * Messages are written to be safe to show to a model: they never contain host
 * paths, credentials or the raw output of an infrastructure failure. The
 * underlying cause, when there is one, is kept as the previous exception.
 */
class SandboxException extends RuntimeException {}
