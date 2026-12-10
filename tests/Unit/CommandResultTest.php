<?php

declare(strict_types=1);

use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Support\OutputBuffer;

it('knows whether a command succeeded', function (): void {
    expect((new CommandResult)->successful())->toBeTrue()
        ->and((new CommandResult(exitCode: 2))->failed())->toBeTrue()
        ->and((new CommandResult(timedOut: true))->failed())->toBeTrue();
});

it('renders exit code, stdout and stderr for the model', function (): void {
    $output = (new CommandResult(stdout: "hello\n", stderr: "warn\n", exitCode: 3))->toToolOutput();

    expect($output)->toBe("exit_code: 3\nstdout:\nhello\nstderr:\nwarn");
});

it('says so when there is no output', function (): void {
    expect((new CommandResult)->toToolOutput())->toBe("exit_code: 0\nstdout:\n(empty)\nstderr:\n(empty)");
});

it('marks timed out and truncated results clearly', function (): void {
    $output = (new CommandResult(exitCode: 124, truncated: true, timedOut: true))->toToolOutput();

    expect($output)->toContain('timed_out: true')
        ->and($output)->toContain('truncated: true');
});

it('includes notes from the package', function (): void {
    $result = (new CommandResult(stdout: 'x'))->withNotes(['first'])->withNotes(['second']);

    expect($result->notes)->toBe(['first', 'second'])
        ->and($result->stdout)->toBe('x')
        ->and($result->toToolOutput())->toContain("note: first\nnote: second");
});

it('always renders valid utf-8 that survives json encoding', function (): void {
    $binary = "\xFF\xFE\x00binary\x80\x00 \xC3\x28 ok";

    $output = (new CommandResult(stdout: $binary, stderr: $binary, notes: [$binary]))->toToolOutput();

    expect(mb_check_encoding($output, 'UTF-8'))->toBeTrue()
        ->and($output)->not->toContain("\0")
        ->and($output)->toContain('ok')
        ->and(json_encode($output))->toBeString();
});

it('keeps output under the limit untouched', function (): void {
    $buffer = OutputBuffer::cap('short', 100);

    expect($buffer->truncated())->toBeFalse()
        ->and($buffer->toString())->toBe('short');
});

it('keeps the start and the end of output over the limit', function (): void {
    $buffer = OutputBuffer::cap(str_repeat('a', 500).str_repeat('m', 5000).str_repeat('z', 500), 1000);

    expect($buffer->truncated())->toBeTrue()
        ->and($buffer->omittedBytes())->toBe(5000)
        ->and($buffer->toString())->toStartWith(str_repeat('a', 500)."\n[... output truncated: 5000 bytes omitted ...]\n")
        ->and($buffer->toString())->toEndWith(str_repeat('z', 500));
});

it('caps output that arrives in chunks without holding more than the limit', function (): void {
    $buffer = new OutputBuffer(100);

    for ($i = 0; $i < 10_000; $i++) {
        $buffer->append("line {$i}\n");
    }

    $text = $buffer->toString();

    expect($buffer->truncated())->toBeTrue()
        ->and($text)->toStartWith("line 0\nline 1\n")
        ->and($text)->toEndWith("line 9999\n")
        ->and(strlen($text))->toBeLessThan(200);
});

it('handles a zero limit and an unlimited buffer', function (): void {
    expect(OutputBuffer::cap('anything', 0)->truncated())->toBeTrue()
        ->and(OutputBuffer::cap(str_repeat('x', 100_000), PHP_INT_MAX)->toString())->toHaveLength(100_000);
});
