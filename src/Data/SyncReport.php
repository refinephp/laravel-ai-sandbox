<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Data;

/**
 * What one copy between a workspace and a sandbox did.
 */
final readonly class SyncReport
{
    /**
     * @param  list<string>  $written  Relative paths that were created or replaced at the destination.
     * @param  list<string>  $deleted  Relative paths that were removed from the destination.
     * @param  list<string>  $warnings  Files that were left out, and why.
     */
    public function __construct(
        public array $written = [],
        public array $deleted = [],
        public array $warnings = [],
    ) {}
}
