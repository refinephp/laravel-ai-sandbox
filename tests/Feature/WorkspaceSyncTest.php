<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandbox;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandboxDriver;
use RefinePhp\LaravelAiSandbox\Tests\Fixtures\RecordingSandbox;

beforeEach(function (): void {
    Storage::fake('workspaces');

    $this->workspace = Sandbox::workspace('chat-1');
    $this->disk = $this->workspace->disk();
    $this->sandbox = new RecordingSandbox(new FakeSandbox(new FakeSandboxDriver, SessionKey::strict('chat-1')));
});

it('copies every stored file into a new sandbox, including binary files', function (): void {
    $binary = random_bytes(2048)."\0\xFF";
    $this->disk->put('data.csv', "a,b\n1,2\n");
    $this->disk->put('images/logo.png', $binary);
    $this->disk->put('empty.txt', '');

    $report = $this->workspace->copyInto($this->sandbox);

    expect($report->written)->toEqualCanonicalizing(['data.csv', 'images/logo.png', 'empty.txt'])
        ->and($report->deleted)->toBe([])
        ->and($report->warnings)->toBe([])
        ->and($this->sandbox->inner->files())->toEqualCanonicalizing([
            'data.csv' => "a,b\n1,2\n",
            'images/logo.png' => $binary,
            'empty.txt' => '',
        ]);
});

it('copies nothing the second time when nothing changed', function (): void {
    $this->disk->put('a.txt', 'one');
    $this->workspace->copyInto($this->sandbox);

    $report = $this->workspace->copyInto($this->sandbox);

    expect($report->written)->toBe([])
        ->and($this->sandbox->writes)->toHaveCount(1);
});

it('copies only files that changed on the disk since the last copy', function (): void {
    $this->disk->put('a.txt', 'one');
    $this->disk->put('b.txt', 'two');
    $this->workspace->copyInto($this->sandbox);

    $this->disk->put('b.txt', 'changed and longer');
    $this->disk->put('c.txt', 'new');

    $report = $this->workspace->copyInto($this->sandbox);

    expect($report->written)->toEqualCanonicalizing(['b.txt', 'c.txt'])
        ->and($this->sandbox->inner->get('b.txt'))->toBe('changed and longer')
        ->and($this->sandbox->inner->get('c.txt'))->toBe('new');
});

it('removes files from the sandbox that were deleted from the disk', function (): void {
    $this->disk->put('a.txt', 'one');
    $this->disk->put('b.txt', 'two');
    $this->workspace->copyInto($this->sandbox);

    $this->disk->delete('a.txt');
    $report = $this->workspace->copyInto($this->sandbox);

    expect($report->deleted)->toBe(['a.txt'])
        ->and($this->sandbox->inner->has('a.txt'))->toBeFalse()
        ->and($this->sandbox->inner->has('b.txt'))->toBeTrue();
});

it('saves new and changed files back to the disk, including binary files', function (): void {
    $this->disk->put('input.txt', 'input');
    $this->disk->put('edit.txt', 'before');
    $this->workspace->copyInto($this->sandbox);

    $binary = "\x89PNG\r\n\x1A\n\0\0\0".random_bytes(4096);
    $this->sandbox->inner->put('edit.txt', 'after')->put('out/chart.png', $binary)->put('out/empty', '');

    $report = $this->workspace->copyBackFrom($this->sandbox);

    expect($report->written)->toEqualCanonicalizing(['edit.txt', 'out/chart.png', 'out/empty'])
        ->and($report->deleted)->toBe([])
        ->and($this->disk->get('edit.txt'))->toBe('after')
        ->and($this->disk->get('out/chart.png'))->toBe($binary)
        ->and($this->disk->get('out/empty'))->toBe('')
        ->and($this->disk->get('input.txt'))->toBe('input')
        ->and($this->sandbox->reads)->toHaveCount(1)
        ->and($this->sandbox->reads[0])->not->toContain('input.txt');
});

it('deletes files from the disk that a command deleted', function (): void {
    $this->disk->put('keep.txt', 'keep');
    $this->disk->put('remove.txt', 'remove');
    $this->disk->put('dir/remove-too.txt', 'remove');
    $this->workspace->copyInto($this->sandbox);

    $this->sandbox->inner->delete('remove.txt')->delete('dir/remove-too.txt');

    $report = $this->workspace->copyBackFrom($this->sandbox);

    expect($report->deleted)->toEqualCanonicalizing(['remove.txt', 'dir/remove-too.txt'])
        ->and($this->disk->allFiles())->toBe(['keep.txt']);
});

it('saves nothing when a command changed nothing', function (): void {
    $this->disk->put('a.txt', 'one');
    $this->workspace->copyInto($this->sandbox);

    $report = $this->workspace->copyBackFrom($this->sandbox);

    expect($report->written)->toBe([])
        ->and($report->deleted)->toBe([])
        ->and($this->sandbox->reads)->toBe([]);
});

it('detects a change that keeps the same size', function (): void {
    $this->disk->put('a.txt', 'aaaa');
    $this->workspace->copyInto($this->sandbox);

    $this->sandbox->inner->put('a.txt', 'bbbb');
    $this->workspace->copyBackFrom($this->sandbox);

    expect($this->disk->get('a.txt'))->toBe('bbbb');
});

it('does not copy a file back into the sandbox right after saving it', function (): void {
    $this->workspace->copyInto($this->sandbox);
    $this->sandbox->inner->put('made.txt', 'made in the sandbox');
    $this->workspace->copyBackFrom($this->sandbox);

    $report = $this->workspace->copyInto($this->sandbox);

    expect($report->written)->toBe([])
        ->and($this->sandbox->writes)->toBe([]);
});

it('copies a saved file in again when it is later changed on the disk', function (): void {
    $this->workspace->copyInto($this->sandbox);
    $this->sandbox->inner->put('made.txt', 'made in the sandbox');
    $this->workspace->copyBackFrom($this->sandbox);
    $this->workspace->copyInto($this->sandbox);

    $this->disk->put('made.txt', 'edited by the application afterwards');
    $report = $this->workspace->copyInto($this->sandbox);

    expect($report->written)->toBe(['made.txt'])
        ->and($this->sandbox->inner->get('made.txt'))->toBe('edited by the application afterwards');
});

it('lets the sandbox win when a file changed in both places', function (): void {
    $this->disk->put('a.txt', 'original');
    $this->workspace->copyInto($this->sandbox);

    $this->disk->put('a.txt', 'changed on the disk');
    $this->sandbox->inner->put('a.txt', 'changed in the sandbox');
    $this->workspace->copyBackFrom($this->sandbox);

    expect($this->disk->get('a.txt'))->toBe('changed in the sandbox');
});

it('leaves files added to the disk during a command alone', function (): void {
    $this->workspace->copyInto($this->sandbox);

    $this->disk->put('uploaded-meanwhile.txt', 'upload');
    $this->sandbox->inner->put('out.txt', 'out');
    $report = $this->workspace->copyBackFrom($this->sandbox);

    expect($report->deleted)->toBe([])
        ->and($this->disk->allFiles())->toBe(['out.txt', 'uploaded-meanwhile.txt']);
});

it('starts over with a new sandbox and never deletes stored files because it is empty', function (): void {
    $this->disk->put('a.txt', 'one');
    $this->workspace->copyInto($this->sandbox);
    $this->workspace->copyBackFrom($this->sandbox);

    $replacement = new RecordingSandbox(new FakeSandbox(new FakeSandboxDriver, SessionKey::strict('chat-1')));

    // Nothing was copied in yet, so an empty sandbox must not look like "everything was deleted".
    $report = $this->workspace->copyBackFrom($replacement);

    expect($report->deleted)->toBe([])
        ->and($this->disk->get('a.txt'))->toBe('one')
        ->and($this->workspace->copyInto($replacement)->written)->toBe(['a.txt']);
});

it('skips files over the size limit in both directions and says so', function (): void {
    config()->set('ai-sandbox.workspace.max_file_size', 10);
    $workspace = Sandbox::workspace('chat-1');

    $this->disk->put('small.txt', 'small');
    $this->disk->put('large.bin', str_repeat('x', 11));

    $in = $workspace->copyInto($this->sandbox);

    expect($in->written)->toBe(['small.txt'])
        ->and($in->warnings)->toHaveCount(1)
        ->and($in->warnings[0])->toContain('large.bin')->toContain('not copied into the sandbox')
        ->and($this->sandbox->inner->has('large.bin'))->toBeFalse();

    $this->sandbox->inner->put('generated.bin', str_repeat('y', 500))->put('ok.txt', 'ok');
    $out = $workspace->copyBackFrom($this->sandbox);

    expect($out->written)->toBe(['ok.txt'])
        ->and($out->warnings)->toHaveCount(1)
        ->and($out->warnings[0])->toContain('generated.bin')->toContain('not saved')
        ->and($this->disk->exists('generated.bin'))->toBeFalse()
        ->and($this->disk->get('large.bin'))->toBe(str_repeat('x', 11));

    // The oversized file stays in the sandbox for later commands to shrink or remove.
    $workspace->copyInto($this->sandbox);
    expect($this->sandbox->inner->has('generated.bin'))->toBeTrue();
});

it('refuses to copy a workspace with too many files', function (): void {
    config()->set('ai-sandbox.workspace.max_files', 2);

    $this->disk->put('1.txt', '1');
    $this->disk->put('2.txt', '2');
    $this->disk->put('3.txt', '3');

    Sandbox::workspace('chat-1')->copyInto($this->sandbox);
})->throws(SandboxException::class, 'more than the limit of 2');

it('saves nothing and warns when a command creates too many files', function (): void {
    config()->set('ai-sandbox.workspace.max_files', 2);
    $workspace = Sandbox::workspace('chat-1');
    $workspace->copyInto($this->sandbox);

    $this->sandbox->inner->put('1.txt', '1')->put('2.txt', '2')->put('3.txt', '3');
    $report = $workspace->copyBackFrom($this->sandbox);

    expect($report->written)->toBe([])
        ->and($report->warnings[0])->toContain('no file changes were saved')
        ->and($this->disk->allFiles())->toBe([]);
});

it('summarises warnings beyond the first ten', function (): void {
    config()->set('ai-sandbox.workspace.max_file_size', 1);
    $workspace = Sandbox::workspace('chat-1');
    $workspace->copyInto($this->sandbox);

    foreach (range(1, 14) as $number) {
        $this->sandbox->inner->put("big-{$number}.bin", 'too big');
    }

    $warnings = $workspace->copyBackFrom($this->sandbox)->warnings;

    expect($warnings)->toHaveCount(11)
        ->and($warnings[10])->toBe('4 more files were skipped.');
});

it('moves large workspaces in several batches', function (): void {
    foreach (range(1, 5) as $number) {
        $this->disk->put("chunk-{$number}.bin", str_repeat((string) $number, 3 * 1024 * 1024));
    }

    $this->workspace->copyInto($this->sandbox);

    expect(count($this->sandbox->writes))->toBeGreaterThan(1)
        ->and(array_merge(...$this->sandbox->writes))->toHaveCount(5)
        ->and($this->sandbox->inner->files())->toHaveCount(5);

    foreach (range(1, 5) as $number) {
        $this->sandbox->inner->put("chunk-{$number}.bin", str_repeat('z', 3 * 1024 * 1024));
    }

    $this->workspace->copyBackFrom($this->sandbox);

    expect(count($this->sandbox->reads))->toBeGreaterThan(1)
        ->and($this->disk->get('chunk-5.bin'))->toBe(str_repeat('z', 3 * 1024 * 1024));
});
