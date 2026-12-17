<?php

use Filacheck\Rules\DeprecatedReactiveRule;
use Filacheck\Scanner\ResourceScanner;

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/filacheck-scanner-test-' . uniqid();
    mkdir($this->tempDir, 0755, true);
    $this->createSymlink = static function (string $target, string $link): bool {
        set_error_handler(static fn (): bool => true);
        try {
            return symlink($target, $link);
        } finally {
            restore_error_handler();
        }
    };
});

afterEach(function () {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($this->tempDir);
});

it('scans a single php file path', function () {
    $file = $this->tempDir . '/OrderForm.php';
    file_put_contents($file, '<?php $input->reactive();');

    $scanner = new ResourceScanner;
    $scanner->addRule(new DeprecatedReactiveRule);

    $violations = $scanner->scan($file, $this->tempDir);

    expect($violations)->toHaveCount(1);
    expect($violations[0]->file)->toBe('OrderForm.php');
});

it('does not scan sibling files when a single file path is provided', function () {
    $targetFile = $this->tempDir . '/OrderForm.php';
    $otherFile = $this->tempDir . '/AnotherForm.php';

    file_put_contents($targetFile, '<?php $input->reactive();');
    file_put_contents($otherFile, '<?php $input->reactive();');

    $scanner = new ResourceScanner;
    $scanner->addRule(new DeprecatedReactiveRule);

    $violations = $scanner->scan($targetFile, $this->tempDir);

    expect($violations)->toHaveCount(1);
    expect($violations[0]->file)->toBe('OrderForm.php');
});

it('excludes PHP symlink files and paths through symlinked directories', function () {
    $target = $this->tempDir.'/external.php';
    file_put_contents($target, '<?php $input->reactive();');
    $links = ['linked.php', 'linked-directory', 'dangling.php'];
    try {
        if (! ($this->createSymlink)('external.php', $this->tempDir.'/linked.php')
            || ! ($this->createSymlink)('.', $this->tempDir.'/linked-directory')
            || ! ($this->createSymlink)('missing.php', $this->tempDir.'/dangling.php')) {
            $this->markTestSkipped('Symlinks are unavailable on this platform.');
        }

        $scanner = new ResourceScanner;
        $scanner->addRule(new DeprecatedReactiveRule);

        expect($scanner->scan($this->tempDir, $this->tempDir))->toHaveCount(1)
            ->and($scanner->scan($this->tempDir.'/linked.php', $this->tempDir))->toBe([])
            ->and($scanner->scan($this->tempDir.'/linked-directory/./external.php', $this->tempDir))->toBe([])
            ->and($scanner->scan($this->tempDir.'/linked-directory', $this->tempDir))->toBe([])
            ->and($scanner->scan($this->tempDir.'/dangling.php', $this->tempDir))->toBe([])
            ->and(file_get_contents($target))->toBe('<?php $input->reactive();');
    } finally {
        foreach ($links as $name) {
            if (is_link($this->tempDir.'/'.$name)) {
                unlink($this->tempDir.'/'.$name);
            }
        }
    }
});

it('scans ordinary Unix paths containing literal backslashes and excludes linked ones', function () {
    if (DIRECTORY_SEPARATOR !== '/') {
        $this->markTestSkipped('Literal backslash path names are Unix-specific.');
    }

    $ordinary = $this->tempDir.'/ordinary\\source.php';
    $target = $this->tempDir.'/real/source.php';
    mkdir(dirname($target));
    file_put_contents($ordinary, '<?php $input->reactive();');
    file_put_contents($target, '<?php $input->reactive();');
    $linkedFile = $this->tempDir.'/linked\\file.php';
    $linkedDirectory = $this->tempDir.'/linked\\directory';
    try {
        if (! ($this->createSymlink)('real/source.php', $linkedFile)
            || ! ($this->createSymlink)('real', $linkedDirectory)) {
            $this->markTestSkipped('Symlinks are unavailable on this platform.');
        }

        $scanner = new ResourceScanner;
        $scanner->addRule(new DeprecatedReactiveRule);

        expect($scanner->scan($ordinary))->toHaveCount(1)
            ->and($scanner->scan($linkedFile))->toBe([])
            ->and($scanner->scan($linkedDirectory.'/source.php'))->toBe([])
            ->and(file_get_contents($target))->toBe('<?php $input->reactive();');
    } finally {
        foreach ([$linkedFile, $linkedDirectory] as $link) {
            if (is_link($link)) {
                unlink($link);
            }
        }
    }
});

it('skips a file whose imports share a short name instead of crashing', function () {
    $file = $this->tempDir . '/ListUsers.php';
    file_put_contents($file, <<<'PHP'
<?php

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder;

$input->reactive();
PHP);

    $scanner = new ResourceScanner;
    $scanner->addRule(new DeprecatedReactiveRule);

    expect($scanner->scan($file, $this->tempDir))->toBe([]);
});
