<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Testing;

use RefinePhp\LaravelAiSandbox\Data\SessionKey;

/**
 * One command a fake sandbox was asked to run.
 */
final readonly class RecordedCommand
{
    public function __construct(
        public string $command,
        public int $timeout,
        public SessionKey $sessionKey,
    ) {}
}
