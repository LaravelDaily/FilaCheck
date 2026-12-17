<?php

namespace Filacheck\Fixer;

use Filacheck\Support\PathIdentity;
use Filacheck\Support\Violation;
use Symfony\Component\Process\Process;

class CodeFixer
{
    /** @var array<string, array{fixed: int, skipped: int, backupFailed?: bool}> */
    private array $results = [];

    /** @var array<string, array<int, array{line: int, column: int, from: string, to: string}>> */
    private array $previews = [];

    /** @var array<string, string> */
    private array $fileAliases = [];

    /** @var array<int, array{command: string, cwd: string, status: string, output: string, violations: int}> */
    private array $commands = [];

    private int $totalFixed = 0;

    private int $totalSkipped = 0;

    /**
     * Apply fixes from violations to files.
     *
     * @param  Violation[]  $violations
     * @return array{
     *     fixed: int,
     *     skipped: int,
     *     byFile: array<string, array{fixed: int, skipped: int, backupFailed?: bool}>,
     *     dryRun: bool,
     *     previews: array<string, array<int, array{line: int, column: int, from: string, to: string}>>,
     *     commands: array<int, array{command: string, cwd: string, status: string, output: string, violations: int}>
     * }
     */
    public function fix(array $violations, bool $createBackup = false, bool $dryRun = false): array
    {
        $this->results = [];
        $this->previews = [];
        $this->fileAliases = [];
        $this->commands = [];
        $this->totalFixed = 0;
        $this->totalSkipped = 0;

        [$commandViolations, $textViolations] = $this->partition($violations);

        $violationsByFile = $this->groupByFile($textViolations);

        foreach ($violationsByFile as $file => $fileViolations) {
            $this->fixFile($file, $fileViolations, $createBackup, $dryRun);
        }

        $this->fixCommands($commandViolations, $dryRun);

        return [
            'fixed' => $this->totalFixed,
            'skipped' => $this->totalSkipped,
            'byFile' => $this->results,
            'dryRun' => $dryRun,
            'previews' => $this->previews,
            'fileAliases' => $this->fileAliases,
            'commands' => $this->commands,
        ];
    }

    /**
     * Split violations into command-style (run an executable with arguments) and text-style
     * (byte-level replacement). A violation is command-style when it carries
     * a non-null fixCommand; otherwise it falls through to the text path so
     * all existing fixable rules keep behaving identically.
     *
     * @param  Violation[]  $violations
     * @return array{0: Violation[], 1: Violation[]}
     */
    private function partition(array $violations): array
    {
        $command = [];
        $text = [];

        foreach ($violations as $violation) {
            if ($violation->fixCommand !== null) {
                $command[] = $violation;
            } else {
                $text[] = $violation;
            }
        }

        return [$command, $text];
    }

    /**
     * @param  Violation[]  $violations
     * @return array<string, Violation[]>
     */
    private function groupByFile(array $violations): array
    {
        $grouped = [];
        $paths = [];

        foreach ($violations as $violation) {
            if (PathIdentity::hasSymlink($violation->file)) {
                $this->fileAliases[$violation->file] = $violation->file;
                $grouped[$violation->file][] = $violation;

                continue;
            }

            $identity = PathIdentity::of($violation->file);
            $paths[$identity] ??= $violation->file;
            $this->fileAliases[$violation->file] = $paths[$identity];
            $grouped[$paths[$identity]][] = $violation;
        }

        return $grouped;
    }

    /**
     * @param  Violation[]  $violations
     */
    private function fixFile(string $file, array $violations, bool $createBackup, bool $dryRun): void
    {
        if (PathIdentity::hasSymlink($file)) {
            $skipped = count($violations);
            $this->totalSkipped += $skipped;
            $this->results[$file] = ['fixed' => 0, 'skipped' => $skipped];

            return;
        }

        if (! file_exists($file)) {
            return;
        }

        $content = file_get_contents($file);
        if ($content === false) {
            return;
        }

        $fixableViolations = array_filter(
            $violations,
            fn (Violation $v) => $v->isFixable && $v->startPos !== null && $v->endPos !== null && $v->replacement !== null
        );

        $skipped = count($violations) - count($fixableViolations);
        $this->totalSkipped += $skipped;

        $uniqueFixes = [];
        foreach ($fixableViolations as $violation) {
            $key = serialize([$violation->startPos, $violation->endPos, $violation->replacement]);
            $uniqueFixes[$key] ??= $violation;
        }
        $fixableViolations = array_values($uniqueFixes);

        if (count($fixableViolations) === 0) {
            $this->results[$file] = ['fixed' => 0, 'skipped' => $skipped];

            return;
        }

        if (PathIdentity::hasSymlink($file)) {
            $this->totalSkipped += count($fixableViolations);
            $this->results[$file] = ['fixed' => 0, 'skipped' => $skipped + count($fixableViolations)];

            return;
        }

        if ($createBackup && ! $dryRun && ! $this->createBackup($file, $content)) {
            $skipped += count($fixableViolations);
            $this->totalSkipped += count($fixableViolations);
            $this->results[$file] = ['fixed' => 0, 'skipped' => $skipped, 'backupFailed' => true];

            return;
        }

        // Sort by position in reverse order to avoid offset shifts
        usort($fixableViolations, fn (Violation $a, Violation $b) => $b->startPos <=> $a->startPos);

        $this->previews[$file] = [];

        foreach ($fixableViolations as $violation) {
            $lineStartPosition = strrpos(substr($content, 0, $violation->startPos), "\n");
            $lineStartPosition = $lineStartPosition === false ? 0 : $lineStartPosition + 1;

            $this->previews[$file][] = [
                'line' => $violation->line,
                'column' => $violation->startPos - $lineStartPosition + 1,
                'from' => (string) substr($content, $violation->startPos, $violation->endPos - $violation->startPos),
                'to' => (string) $violation->replacement,
            ];
        }

        // Apply replacements from end to beginning
        foreach ($fixableViolations as $violation) {
            $content = substr_replace(
                $content,
                $violation->replacement,
                $violation->startPos,
                $violation->endPos - $violation->startPos
            );
        }

        if (! $dryRun) {
            if (PathIdentity::hasSymlink($file)) {
                $this->totalSkipped += count($fixableViolations);
                $this->results[$file] = ['fixed' => 0, 'skipped' => $skipped + count($fixableViolations)];

                return;
            }

            file_put_contents($file, $content);
        }

        $fixed = count($fixableViolations);
        $this->totalFixed += $fixed;
        $this->results[$file] = ['fixed' => $fixed, 'skipped' => $skipped];
    }

    private function createBackup(string $file, string $content): bool
    {
        // Filesystem failures are reported through the fix result instead of PHP warnings.
        set_error_handler(static fn (): bool => true);

        try {
            $directory = dirname($file);
            $temporary = tempnam($directory, '.filacheck-');
            if ($temporary === false) {
                return false;
            }

            $success = realpath(dirname($temporary)) === realpath($directory);
            $directoryStat = stat($directory);
            $temporaryStat = stat($temporary);
            $success = $success && $directoryStat !== false && $temporaryStat !== false
                && $directoryStat['dev'] === $temporaryStat['dev'];

            if ($success) {
                $handle = fopen($temporary, 'wb');
                $success = $handle !== false;
                if ($handle !== false) {
                    $offset = 0;
                    $length = strlen($content);
                    while ($offset < $length) {
                        $written = fwrite($handle, substr($content, $offset));
                        if ($written === false || $written === 0) {
                            $success = false;
                            break;
                        }
                        $offset += $written;
                    }
                    if (! fclose($handle)) {
                        $success = false;
                    }
                }
            }

            if ($success && ! link($temporary, $file . '.bak')) {
                $success = false;
            }

            return unlink($temporary) && $success;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Execute command-style fix violations. Multiple violations carrying the
     * same (fixCommand, fixCommandCwd) tuple collapse into a single execution
     * but still each contribute to the fixed/skipped counters so the user
     * sees the same scale they'd see with text-style fixes. Refuses to run
     * when the resolved cwd does not contain an `artisan` file — that almost
     * always indicates a misconfigured rule passing the wrong basePath.
     *
     * @param  Violation[]  $violations
     */
    private function fixCommands(array $violations, bool $dryRun): void
    {
        if ($violations === []) {
            return;
        }

        // Group originating violations by their (command, cwd) tuple so a
        // command runs once but counts once per blade file that triggered it.
        $groups = [];

        foreach ($violations as $violation) {
            if (! $violation->isFixable || $violation->fixCommand === null) {
                $this->totalSkipped++;

                continue;
            }

            $cwd = $violation->fixCommandCwd ?? (getcwd() ?: '');
            $key = serialize([$violation->fixCommand, $cwd]);

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'command' => $violation->fixCommand,
                    'cwd' => $cwd,
                    'count' => 0,
                ];
            }

            $groups[$key]['count']++;
        }

        foreach ($groups as $group) {
            $arguments = $group['command'];
            // Quote each argument for display. Process receives the original strings.
            $command = implode(' ', array_map(
                static fn (string $argument): string => '"'.addcslashes($argument, "\x00..\x1f\x7f\\\"").'"',
                $arguments,
            ));
            $cwd = $group['cwd'];
            $count = $group['count'];

            if ($cwd === '' || ! is_dir($cwd) || ! is_file($cwd . DIRECTORY_SEPARATOR . 'artisan')) {
                $this->commands[] = [
                    'command' => $command,
                    'cwd' => $cwd,
                    'status' => 'failed',
                    'output' => 'Refusing to run: no artisan file found in working directory.',
                    'violations' => $count,
                ];
                $this->totalSkipped += $count;

                continue;
            }

            if ($dryRun) {
                $this->commands[] = [
                    'command' => $command,
                    'cwd' => $cwd,
                    'status' => 'would-run',
                    'output' => '',
                    'violations' => $count,
                ];
                $this->totalFixed += $count;

                continue;
            }

            try {
                $process = new Process($arguments, $cwd, null, null, 60);
                $process->run();
            } catch (\Throwable $e) {
                $this->commands[] = [
                    'command' => $command,
                    'cwd' => $cwd,
                    'status' => 'failed',
                    'output' => $e->getMessage(),
                    'violations' => $count,
                ];
                $this->totalSkipped += $count;

                continue;
            }

            if ($process->isSuccessful()) {
                $this->commands[] = [
                    'command' => $command,
                    'cwd' => $cwd,
                    'status' => 'ran',
                    'output' => trim($process->getOutput()),
                    'violations' => $count,
                ];
                $this->totalFixed += $count;
            } else {
                $output = trim($process->getErrorOutput());
                if ($output === '') {
                    $output = trim($process->getOutput());
                }

                $this->commands[] = [
                    'command' => $command,
                    'cwd' => $cwd,
                    'status' => 'failed',
                    'output' => $output === '' ? 'Process exited with code '.$process->getExitCode().'.' : $output,
                    'violations' => $count,
                ];
                $this->totalSkipped += $count;
            }
        }
    }
}
