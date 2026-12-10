<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox;

use ArrayIterator;
use Illuminate\Contracts\Support\Arrayable;
use IteratorAggregate;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\FileStorage;
use RefinePhp\LaravelAiSandbox\Tools\BashTool;
use Stringable;
use Traversable;

/**
 * Builds the tools an agent needs to work in one session's sandbox.
 *
 * By default that is the bash tool plus the Laravel AI SDK's read-only file
 * tools, bound to the session's workspace disk. It can be returned from an
 * agent's `tools()` method as it is, or spread into a larger list.
 *
 * @implements IteratorAggregate<int, Tool>
 * @implements Arrayable<int, Tool>
 */
final class SandboxTools implements Arrayable, IteratorAggregate
{
    private const FILES_NONE = 'none';

    private const FILES_READ_ONLY = 'read-only';

    private const FILES_WRITABLE = 'writable';

    private string $files = self::FILES_READ_ONLY;

    private ?bool $approval = null;

    private ?string $approvalReason = null;

    private function __construct(private readonly SandboxSession $session) {}

    /**
     * Start building the tools for a session, such as a chat or conversation id.
     *
     * @param  string|null  $driver  The sandbox driver to use instead of the default.
     */
    public static function for(string|int|Stringable|SandboxSession $session, ?string $driver = null): self
    {
        if (! $session instanceof SandboxSession) {
            $session = app(SandboxManager::class)->for($session, $driver);
        }

        return new self($session);
    }

    /**
     * Include the SDK file tools that only list, read and describe workspace files. This is the default.
     */
    public function readOnlyFiles(): self
    {
        $this->files = self::FILES_READ_ONLY;

        return $this;
    }

    /**
     * Include every SDK file tool, so the model can also write, copy and delete workspace files directly.
     */
    public function writableFiles(): self
    {
        $this->files = self::FILES_WRITABLE;

        return $this;
    }

    /**
     * Include only the bash tool.
     */
    public function withoutFileTools(): self
    {
        $this->files = self::FILES_NONE;

        return $this;
    }

    /**
     * Ask a human to approve every bash command before it runs.
     */
    public function requireApproval(?string $reason = null): self
    {
        $this->approval = true;
        $this->approvalReason = $reason;

        return $this;
    }

    /**
     * Run bash commands without asking for approval, whatever the configuration says.
     */
    public function withoutApproval(): self
    {
        $this->approval = false;
        $this->approvalReason = null;

        return $this;
    }

    /**
     * The bash tool on its own.
     */
    public function bash(): BashTool
    {
        $tool = new BashTool($this->session, (bool) config('ai-sandbox.tool.require_approval', false));

        return match ($this->approval) {
            true => $tool->requireApproval($this->approvalReason),
            false => $tool->withoutApproval(),
            null => $tool,
        };
    }

    public function session(): SandboxSession
    {
        return $this->session;
    }

    /**
     * @return list<Tool>
     */
    public function toArray(): array
    {
        $disk = $this->session->workspace()->disk();

        $files = match ($this->files) {
            self::FILES_WRITABLE => FileStorage::all($disk)->all(),
            self::FILES_READ_ONLY => FileStorage::readOnly($disk)->all(),
            default => [],
        };

        return [$this->bash(), ...array_values($files)];
    }

    /**
     * @return ArrayIterator<int, Tool>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->toArray());
    }
}
