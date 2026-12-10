<?php

use Symfony\Component\Process\Process;

function runFilacheckCli(array $args, string $cwd): array
{
    $bin = __DIR__.'/../../bin/filacheck';
    $process = new Process([PHP_BINARY, $bin, ...$args], $cwd);
    $process->run();

    return [
        'exit' => $process->getExitCode(),
        'output' => $process->getOutput().$process->getErrorOutput(),
    ];
}

function makeCliFixture(string $name, string $filename, string $contents): string
{
    $dir = sys_get_temp_dir().'/filacheck-cli-'.$name.'-'.uniqid('', true);
    mkdir($dir, 0755, true);
    file_put_contents($dir.'/'.$filename, $contents);

    return $dir;
}

function removeCliFixture(string $dir): void
{
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $entry) {
        $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }

    @rmdir($dir);
}

it('returns a failing exit status when a dry run finds violations', function () {
    $dir = makeCliFixture('dryrun-dirty', 'BarResource.php', <<<'PHP'
<?php

class BarResource
{
    public function form()
    {
        return TextInput::make('name')->reactive();
    }
}
PHP);

    $before = file_get_contents($dir.'/BarResource.php');

    try {
        $result = runFilacheckCli([$dir, '--dry-run'], $dir);

        // A dry run writes nothing, so the fixable violation remains and CI must
        // see a failure; the file must also be left untouched.
        expect($result['exit'])->toBe(1)
            ->and(file_get_contents($dir.'/BarResource.php'))->toBe($before);
    } finally {
        removeCliFixture($dir);
    }
});

it('returns a passing exit status for a clean dry run', function () {
    $dir = makeCliFixture('dryrun-clean', 'CleanResource.php', <<<'PHP'
<?php

class CleanResource
{
    public function form()
    {
        return TextInput::make('name')->live();
    }
}
PHP);

    try {
        $result = runFilacheckCli([$dir, '--dry-run'], $dir);

        expect($result['exit'])->toBe(0);
    } finally {
        removeCliFixture($dir);
    }
});

it('reports a standalone missing Tab import visibly and fails the scan', function () {
    // `Tab::make()` with no Tab import is the file's only finding. It must be
    // reported (not hidden) and fail the scan - the summary must not claim success.
    $dir = makeCliFixture('tab-missing-import', 'FooResource.php', <<<'PHP'
<?php

class FooResource
{
    public function form()
    {
        return Tab::make('Details');
    }
}
PHP);

    try {
        $result = runFilacheckCli([$dir], $dir);

        expect($result['exit'])->toBe(1)
            ->and($result['output'])->toContain('Missing import')
            ->and($result['output'])->not->toContain('rules passed!');
    } finally {
        removeCliFixture($dir);
    }
});

it('returns a failing exit status when a visible violation is present', function () {
    $dir = makeCliFixture('visible', 'BarResource.php', <<<'PHP'
<?php

class BarResource
{
    public function form()
    {
        return TextInput::make('name')->reactive();
    }
}
PHP);

    try {
        $result = runFilacheckCli([$dir], $dir);

        expect($result['exit'])->toBe(1);
    } finally {
        removeCliFixture($dir);
    }
});
