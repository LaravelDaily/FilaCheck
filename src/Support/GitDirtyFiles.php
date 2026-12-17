<?php

declare(strict_types=1);

namespace Filacheck\Support;

class GitDirtyFiles
{
    /**
     * Get files with uncommitted changes (staged, unstaged, and untracked).
     *
     * @return string[]|null Absolute file paths, or null if git is unavailable / not a repo.
     */
    public static function get(string $workingDir): ?array
    {
        $gitRoot = self::exec('git rev-parse --show-toplevel', $workingDir);

        if ($gitRoot === null) {
            return null;
        }

        $gitRoot = trim($gitRoot);

        // `-z` emits NUL-separated records with raw, unquoted paths, so names
        // containing spaces or non-ASCII survive intact (plain `--porcelain`
        // wraps those in quotes with escapes). `--untracked-files=all` lists
        // every file inside a newly created untracked directory instead of
        // collapsing it to one directory entry, which would then be skipped by
        // the caller's `.php` filter. Both are needed so generated files are
        // not silently left unscanned.
        $output = self::exec('git status --porcelain -z --untracked-files=all', $workingDir);

        if ($output === null) {
            return null;
        }

        $records = explode("\0", $output);
        $files = [];

        for ($i = 0, $count = count($records); $i < $count; $i++) {
            $record = $records[$i];

            // The trailing field after the final NUL separator is empty.
            if (strlen($record) < 4) {
                continue;
            }

            $x = $record[0];
            $y = $record[1];
            $status = trim(substr($record, 0, 2));

            // A rename/copy stores the destination path in this record and the
            // original path in the following NUL field; consume and skip it.
            if ($x === 'R' || $x === 'C' || $y === 'R' || $y === 'C') {
                $i++;
            }

            // Skip deleted files (the path no longer exists to scan).
            if ($status === 'D') {
                continue;
            }

            // Format is "XY <path>": two status chars, one space, then the path.
            $filePath = substr($record, 3);

            $originalPath = $gitRoot.DIRECTORY_SEPARATOR.$filePath;
            if (PathIdentity::hasSymlink($originalPath)) {
                continue;
            }

            $absolutePath = realpath($originalPath);

            if ($absolutePath !== false) {
                $files[] = $absolutePath;
            }
        }

        return $files;
    }

    private static function exec(string $command, string $workingDir): ?string
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, $workingDir);

        if (! is_resource($process)) {
            return null;
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return $exitCode === 0 ? $stdout : null;
    }
}
