<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Data;

/**
 * One regular file inside a sandbox's workspace directory.
 *
 * The fingerprint is opaque. It only has to change whenever the file's
 * contents change, so two listings of the same sandbox can be compared.
 */
final readonly class SandboxFile
{
    public function __construct(
        public string $path,
        public int $size,
        public string $fingerprint,
    ) {}
}
