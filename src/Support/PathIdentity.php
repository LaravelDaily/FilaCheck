<?php

namespace Filacheck\Support;

final class PathIdentity
{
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
