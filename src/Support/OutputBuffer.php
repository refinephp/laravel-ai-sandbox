<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Support;

/**
 * Collects command output without ever holding more than a fixed number of bytes.
 *
 * The first half of the budget keeps the start of the output and the second
 * half keeps a rolling window over the end, because the end of a failing
 * command is usually where the error is.
 *
 * @internal
 */
final class OutputBuffer
{
    private string $head = '';

    private string $tail = '';

    private int $total = 0;

    private readonly int $headLimit;

    private readonly int $tailLimit;

    public function __construct(int $limit)
    {
        $limit = max(0, $limit);

        $this->tailLimit = intdiv($limit, 2);
        $this->headLimit = $limit - $this->tailLimit;
    }

    /**
     * Cap a complete string in one call.
     */
    public static function cap(string $output, int $limit): self
    {
        $buffer = new self($limit);
        $buffer->append($output);

        return $buffer;
    }

    public function append(string $chunk): void
    {
        $this->total += strlen($chunk);

        $room = $this->headLimit - strlen($this->head);

        if ($room > 0) {
            $this->head .= substr($chunk, 0, $room);
            $chunk = substr($chunk, $room);
        }

        if ($chunk === '' || $this->tailLimit === 0) {
            return;
        }

        $this->tail = substr($this->tail.$chunk, -$this->tailLimit);
    }

    /**
     * The number of bytes that were dropped from the middle of the output.
     */
    public function omittedBytes(): int
    {
        return $this->total - strlen($this->head) - strlen($this->tail);
    }

    public function truncated(): bool
    {
        return $this->omittedBytes() > 0;
    }

    public function toString(): string
    {
        if (! $this->truncated()) {
            return $this->head.$this->tail;
        }

        return $this->head
            ."\n[... output truncated: {$this->omittedBytes()} bytes omitted ...]\n"
            .$this->tail;
    }
}
