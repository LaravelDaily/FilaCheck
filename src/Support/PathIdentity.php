<?php

namespace Filacheck\Support;

final class PathIdentity
{
    public static function hasSymlink(string $path): bool
    {
        clearstatcache(true);

        if (DIRECTORY_SEPARATOR === '\\') {
            $path = str_replace('/', DIRECTORY_SEPARATOR, $path);
        }
        $drive = '';
        if (preg_match('/^[A-Za-z]:'.preg_quote(DIRECTORY_SEPARATOR, '/').'/', $path) === 1) {
            $drive = substr($path, 0, 2);
            $path = substr($path, 2);
        } elseif (! str_starts_with($path, DIRECTORY_SEPARATOR)) {
            $path = (getcwd() ?: '.').DIRECTORY_SEPARATOR.$path;
        }

        $components = explode(DIRECTORY_SEPARATOR, $path);
        $current = $drive.DIRECTORY_SEPARATOR;

        foreach ($components as $component) {
            if ($component === '' || $component === '.') {
                continue;
            }

            if ($component === '..') {
                $current = dirname($current);
                continue;
            }

            $current = rtrim($current, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$component;
            clearstatcache(true, $current);
            if (is_link($current)) {
                return true;
            }
        }

        return false;
    }

    public static function of(string $path): string
    {
        // realpath() can preserve different spellings on case-insensitive filesystems.
        $stat = @stat($path);
        if ($stat !== false && $stat['ino'] !== 0) {
            return 'inode:'.$stat['dev'].':'.$stat['ino'];
        }

        return 'path:'.(realpath($path) ?: $path);
    }

    /** Check whether a resolved path is the same as or inside another resolved path. */
    public static function contains(string $directory, string $path): bool
    {
        $identity = self::of($directory);

        while (self::of($path) !== $identity) {
            $parent = dirname($path);
            if ($parent === $path) {
                return false;
            }

            $path = $parent;
        }

        return true;
    }
}
