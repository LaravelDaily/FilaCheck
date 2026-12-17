<?php

use Filacheck\Support\PathIdentity;

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir().'/filacheck-path-identity-'.uniqid();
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
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($this->tempDir);
});

it('detects live and dangling symlinks in paths and ancestors', function () {
    mkdir($this->tempDir.'/real');
    file_put_contents($this->tempDir.'/real/source.php', '<?php');
    try {
        if (! ($this->createSymlink)('real', $this->tempDir.'/linked-directory')
            || ! ($this->createSymlink)('real/source.php', $this->tempDir.'/linked-file.php')
            || ! ($this->createSymlink)('missing.php', $this->tempDir.'/dangling.php')) {
            $this->markTestSkipped('Symlinks are unavailable on this platform.');
        }

    expect(PathIdentity::hasSymlink($this->tempDir.'/real/source.php'))->toBeFalse()
        ->and(PathIdentity::hasSymlink($this->tempDir.'/linked-file.php'))->toBeTrue()
        ->and(PathIdentity::hasSymlink($this->tempDir.'/linked-directory/source.php'))->toBeTrue()
        ->and(PathIdentity::hasSymlink($this->tempDir.'/dangling.php'))->toBeTrue();
    } finally {
        foreach (['linked-directory', 'linked-file.php', 'dangling.php'] as $name) {
            if (is_link($this->tempDir.'/'.$name)) {
                unlink($this->tempDir.'/'.$name);
            }
        }
    }
});

it('detects symlinks through relative paths and dot segments', function () {
    mkdir($this->tempDir.'/real');
    file_put_contents($this->tempDir.'/real/source.php', '<?php');
    $workingDirectory = getcwd();

    try {
        if (! ($this->createSymlink)('real', $this->tempDir.'/linked-directory')) {
            $this->markTestSkipped('Symlinks are unavailable on this platform.');
        }

        chdir($this->tempDir);

        expect(PathIdentity::hasSymlink('./real/../linked-directory/source.php'))->toBeTrue()
            ->and(PathIdentity::hasSymlink('./real/./source.php'))->toBeFalse();
    } finally {
        chdir($workingDirectory);
        if (is_link($this->tempDir.'/linked-directory')) {
            unlink($this->tempDir.'/linked-directory');
        }
    }
});

it('refreshes path metadata after a symlink is replaced', function () {
    file_put_contents($this->tempDir.'/source.php', '<?php');
    $path = $this->tempDir.'/candidate.php';
    copy($this->tempDir.'/source.php', $path);

    expect(PathIdentity::hasSymlink($path))->toBeFalse();

    unlink($path);
    try {
        if (! ($this->createSymlink)('source.php', $path)) {
            $this->markTestSkipped('Symlinks are unavailable on this platform.');
        }

        expect(PathIdentity::hasSymlink($path))->toBeTrue();
    } finally {
        if (is_link($path)) {
            unlink($path);
        }
    }
});

it('preserves literal backslashes in Unix path components', function () {
    if (DIRECTORY_SEPARATOR !== '/') {
        $this->markTestSkipped('Literal backslash path names are Unix-specific.');
    }

    mkdir($this->tempDir.'/real');
    file_put_contents($this->tempDir.'/ordinary\\source.php', '<?php');
    file_put_contents($this->tempDir.'/real/source.php', '<?php');
    try {
        if (! ($this->createSymlink)('real', $this->tempDir.'/linked\\directory')
            || ! ($this->createSymlink)('real/source.php', $this->tempDir.'/linked\\file.php')) {
            $this->markTestSkipped('Symlinks are unavailable on this platform.');
        }

        expect(PathIdentity::hasSymlink($this->tempDir.'/linked\\directory/source.php'))->toBeTrue()
            ->and(PathIdentity::hasSymlink($this->tempDir.'/linked\\file.php'))->toBeTrue()
            ->and(PathIdentity::hasSymlink($this->tempDir.'/ordinary\\source.php'))->toBeFalse();
    } finally {
        foreach (['linked\\directory', 'linked\\file.php'] as $name) {
            if (is_link($this->tempDir.'/'.$name)) {
                unlink($this->tempDir.'/'.$name);
            }
        }
    }
});
