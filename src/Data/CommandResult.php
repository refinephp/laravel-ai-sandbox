<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Data;

/**
 * What running one command in a sandbox produced.
 *
 * `stdout` and `stderr` are untrusted text written by the command. They are
 * already capped by the driver; `truncated` says whether anything was dropped.
 */
final readonly class CommandResult
{
    /**
     * The exit code reported for a command that was killed for running too long.
     */
    public const TIMEOUT_EXIT_CODE = 124;

    /**
     * @param  list<string>  $notes  Messages from the package itself, such as files that could not be saved.
     */
    public function __construct(
        public string $stdout = '',
        public string $stderr = '',
        public int $exitCode = 0,
        public int $durationMs = 0,
        public bool $truncated = false,
        public bool $timedOut = false,
        public array $notes = [],
    ) {}

    public function successful(): bool
    {
        return $this->exitCode === 0 && ! $this->timedOut;
    }

    public function failed(): bool
    {
        return ! $this->successful();
    }

    /**
     * @param  list<string>  $notes
     */
    public function withNotes(array $notes): self
    {
        if ($notes === []) {
            return $this;
        }

        return new self(
            stdout: $this->stdout,
            stderr: $this->stderr,
            exitCode: $this->exitCode,
            durationMs: $this->durationMs,
            truncated: $this->truncated,
            timedOut: $this->timedOut,
            notes: [...$this->notes, ...$notes],
        );
    }

    /**
     * Render the result as the text a model receives from the tool.
     *
     * The text is always valid UTF-8, whatever bytes the command wrote, because
     * a tool result has to survive JSON encoding on its way to the provider.
     */
    public function toToolOutput(): string
    {
        $lines = ["exit_code: {$this->exitCode}"];

        if ($this->timedOut) {
            $lines[] = 'timed_out: true (the command ran longer than its time limit and was killed)';
        }

        if ($this->truncated) {
            $lines[] = 'truncated: true (output exceeded the size limit; the middle was omitted where marked)';
        }

        foreach ($this->notes as $note) {
            $lines[] = 'note: '.self::clean($note);
        }

        $lines[] = 'stdout:';
        $lines[] = $this->stdout === '' ? '(empty)' : rtrim(self::clean($this->stdout), "\n");
        $lines[] = 'stderr:';
        $lines[] = $this->stderr === '' ? '(empty)' : rtrim(self::clean($this->stderr), "\n");

        return implode("\n", $lines);
    }

    /**
     * Replace invalid UTF-8 sequences and strip NUL bytes.
     */
    private static function clean(string $text): string
    {
        return str_replace("\0", '', mb_scrub($text, 'UTF-8'));
    }
}
