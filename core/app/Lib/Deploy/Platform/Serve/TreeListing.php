<?php

namespace App\Lib\Deploy\Platform\Serve;

/**
 * The regular files under an application's directory with their size and modification time, taken before a host build,
 * so that what the build wrote is told apart from what was there: a file it added, or one whose size or time it changed.
 * Dependencies, version control and build caches are left out, since no {@see ServeResolver} reads them.
 */
final class TreeListing
{
    /** Directories by name, wherever they are. */
    private const SKIPPED_NAMES = ['node_modules', '.git', 'bower_components', 'vendor', '.venv', 'venv', 'target'];

    /** A directory named so below one of these, a framework's build cache. */
    private const SKIPPED_CACHES = ['.next' => 'cache'];

    /** @param  array<string, string>  $stamps  relative path => size and time */
    private function __construct(private readonly array $stamps) {}

    public static function of(string $dir): self
    {
        $root = rtrim($dir, '/');
        if (! is_dir($root) || is_link($root)) {
            return new self([]);
        }
        $stamps = [];
        foreach (self::files($root) as $file) {
            if ($file->isFile() && ! $file->isLink()) {
                $stamps[substr($file->getPathname(), strlen($root) + 1)] = self::stampOf($file->getSize(), $file->getMTime());
            }
        }

        return new self($stamps);
    }

    /**
     * A listing of the given files, as {@see of()} would have taken it.
     *
     * @param  array<string, array{int, int}>  $files  relative path => [size, modification time]
     */
    public static function ofFiles(array $files): self
    {
        return new self(array_map(static fn (array $file): string => self::stampOf($file[0], $file[1]), $files));
    }

    /** Whether the regular file at $path, $relative in the listed directory, was added or changed since the listing. */
    public function changedSince(string $relative, string $path): bool
    {
        clearstatcache(true, $path);
        if (! is_file($path) || is_link($path)) {
            return false;
        }
        $stamp = $this->stamps[ltrim($relative, '/')] ?? null;

        return $stamp === null || $stamp !== self::stampOf((int) filesize($path), (int) filemtime($path));
    }

    public function count(): int
    {
        return count($this->stamps);
    }

    private static function stampOf(int $size, int $mtime): string
    {
        return $size.':'.$mtime;
    }

    /** @return \Iterator<\SplFileInfo> */
    private static function files(string $root): \Iterator
    {
        return new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $file): bool => ! $file->isDir() || self::isListedDirectory($file)
            ),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );
    }

    private static function isListedDirectory(\SplFileInfo $dir): bool
    {
        $name = $dir->getFilename();
        $cache = self::SKIPPED_CACHES[basename($dir->getPath())] ?? null;

        return ! $dir->isLink() && ! in_array($name, self::SKIPPED_NAMES, true) && $name !== $cache;
    }
}
