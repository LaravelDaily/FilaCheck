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
        $entry->isDir() && ! $entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }

    @rmdir($dir);
}

function createCliTestSymlink(string $target, string $link): bool
{
    set_error_handler(static fn (): bool => true);
    try {
        return symlink($target, $link);
    } finally {
        restore_error_handler();
    }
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

it('fixes ordinary CLI inputs with and without dirty mode', function (bool $dirty, array $options) {
    $dir = sys_get_temp_dir().'/filacheck-cli-ordinary-'.uniqid('', true);
    mkdir($dir.'/scan', 0755, true);
    $source = '<?php $input->reactive();';
    $file = $dir.'/scan/ordinary.php';
    file_put_contents($file, $dirty ? '<?php $input->live();' : $source);

    if ($dirty) {
        (new Process(['git', 'init', '-q'], $dir))->mustRun();
        (new Process(['git', 'config', 'user.email', 'test@example.com'], $dir))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Test'], $dir))->mustRun();
        (new Process(['git', 'add', 'scan/ordinary.php'], $dir))->mustRun();
        (new Process(['git', 'commit', '-qm', 'seed'], $dir))->mustRun();
        file_put_contents($file, $source);
    }

    try {
        $arguments = ['scan', ...($dirty ? ['--dirty'] : []), ...$options];
        $result = runFilacheckCli($arguments, $dir);
        $dryRun = in_array('--dry-run', $options, true);
        $expected = $dryRun ? $source : '<?php $input->live();';

        expect($result['exit'])->toBe($dryRun ? 1 : 0)
            ->and(file_get_contents($file))->toBe($expected)
            ->and(file_exists($file.'.bak'))->toBe(in_array('--backup', $options, true));
    } finally {
        removeCliFixture($dir);
    }
})->with([
    [false, ['--fix']],
    [false, ['--fix', '--backup']],
    [false, ['--dry-run']],
    [true, ['--fix']],
    [true, ['--fix', '--backup']],
    [true, ['--dry-run']],
]);

it('rejects explicit symlink file and directory inputs before dirty canonicalization', function (string $kind, bool $dirty, array $options) {
    $dir = sys_get_temp_dir().'/filacheck-cli-linked-input-'.uniqid('', true);
    mkdir($dir.'/real', 0755, true);
    $target = $dir.'/real/source.php';
    $baseline = '<?php $input->live();';
    $source = '<?php $input->reactive();';
    file_put_contents($target, $baseline);

    if ($dirty) {
        (new Process(['git', 'init', '-q'], $dir))->mustRun();
        (new Process(['git', 'config', 'user.email', 'test@example.com'], $dir))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Test'], $dir))->mustRun();
        (new Process(['git', 'add', 'real/source.php'], $dir))->mustRun();
        (new Process(['git', 'commit', '-qm', 'seed'], $dir))->mustRun();
    }

    file_put_contents($target, $source);
    $input = match ($kind) {
        'file' => $dir.'/linked.php',
        'directory' => $dir.'/linked-directory',
        default => $dir.'/linked-ancestor',
    };
    $linkTarget = match ($kind) {
        'file' => 'real/source.php',
        'directory' => 'real',
        default => 'real',
    };

    try {
        if (! createCliTestSymlink($linkTarget, $input)) {
            $this->markTestSkipped('Symlinks are unavailable on this platform.');
        }

        $inputArgument = match ($kind) {
            'file' => './linked.php',
            'directory' => './linked-directory',
            default => './linked-ancestor/../linked-ancestor/source.php',
        };
        $arguments = [$inputArgument, ...($dirty ? ['--dirty'] : []), ...$options];
        $result = runFilacheckCli($arguments, $dir);

        expect($result['exit'])->toBe(0)
            ->and(file_get_contents($target))->toBe($source)
            ->and(file_exists($target.'.bak'))->toBeFalse()
            ->and($result['output'])->not->toContain('The `reactive()` method is deprecated.');
    } finally {
        if (is_link($input)) {
            unlink($input);
        }
        removeCliFixture($dir);
    }
})->with([
    ['file', false, ['--fix']],
    ['file', false, ['--fix', '--backup']],
    ['file', false, ['--dry-run']],
    ['file', true, ['--fix']],
    ['file', true, ['--fix', '--backup']],
    ['file', true, ['--dry-run']],
    ['directory', false, ['--fix']],
    ['directory', false, ['--fix', '--backup']],
    ['directory', false, ['--dry-run']],
    ['ancestor', false, ['--fix']],
    ['ancestor', false, ['--fix', '--backup']],
    ['ancestor', false, ['--dry-run']],
    ['directory', true, ['--fix']],
    ['directory', true, ['--fix', '--backup']],
    ['directory', true, ['--dry-run']],
    ['ancestor', true, ['--fix']],
    ['ancestor', true, ['--fix', '--backup']],
    ['ancestor', true, ['--dry-run']],
]);
