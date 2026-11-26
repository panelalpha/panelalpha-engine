<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Platform\Runtime\StaticBuildOutput;

/**
 * What a host build wrote: the files under the application's directory it added or changed against the listing taken
 * before it ran, which is the evidence a {@see ServeResolver} decides from. Paths are relative to the application's
 * directory; a plan's folder is the checkout's.
 */
final class BuildOutput
{
    /** Pages a site serves for every route or for none: its own front page and its fallbacks. */
    private const NOT_ROUTES = ['index.html', '200.html', '404.html'];

    /** The folder a static build is expected in when detection names none. */
    public const PREDICTED_FALLBACK = 'dist';

    /** A path in a build record: plain names, nothing a shell or a mount would read otherwise. */
    private const RECORDED_PATH = '~\A[A-Za-z0-9_@.+/-]*\z~';

    /**
     * @param  array<string, mixed>  $decision  the decision the build ran from
     * @param  ?\Closure(): list<string>  $nitroOutputs  the `.output` folders below the root holding a Nitro server
     */
    public function __construct(
        public readonly string $projectDir,
        public readonly string $appRoot,
        private readonly TreeListing $before,
        public readonly array $decision,
        private readonly ?\Closure $nitroOutputs = null,
    ) {}

    public function appDir(): string
    {
        $root = rtrim($this->projectDir, '/');

        return $this->appRoot === '' ? $root : $root.'/'.$this->appRoot;
    }

    /** Whether the build wrote the file at $relative. */
    public function wrote(string $relative): bool
    {
        $relative = ltrim($relative, '/');

        return $this->before->changedSince($relative, $this->path($relative));
    }

    /**
     * The JSON object a framework recorded its build in at $relative, when this build wrote it; null otherwise.
     *
     * @return ?array<string, mixed>
     */
    public function record(string $relative): ?array
    {
        if (! $this->wrote($relative)) {
            return null;
        }
        $record = json_decode((string) AccountHomeRead::contents($this->path($relative)), true);

        return is_array($record) && ! array_is_list($record) ? $record : null;
    }

    /** $path, a path a build record names, as a folder relative to the application's directory; null outside it. */
    public static function recordedFolder(mixed $path, string $root = ''): ?string
    {
        if (! is_string($path) || preg_match(self::RECORDED_PATH, $path) !== 1) {
            return null;
        }
        $root = rtrim($root, '/');
        if ($root !== '') {
            if ($path !== $root && ! str_starts_with($path, $root.'/')) {
                return null;
            }
            $path = substr($path, strlen($root));
        }
        $path = trim($path, '/');

        return in_array('..', explode('/', $path), true) ? null : $path;
    }

    /** Whether a regular file is at $relative, whoever wrote it. */
    public function has(string $relative): bool
    {
        $path = $this->path($relative);
        clearstatcache(true, $path);

        return is_file($path) && ! is_link($path);
    }

    public function hasDirectory(string $relative): bool
    {
        $path = $this->path($relative);
        clearstatcache(true, $path);

        return is_dir($path) && ! is_link($path);
    }

    /**
     * The folders this build wrote an index.html into, {@see StaticBuildOutput::written()}.
     *
     * @return list<string>
     */
    public function pagesWritten(): array
    {
        return StaticBuildOutput::written($this->appDir(), $this->wrote(...));
    }

    /** Whether the build wrote a page under $dir besides its index.html: a page per route, not one page that routes. */
    public function wrotePagesBesideIndex(string $dir): bool
    {
        $root = $this->path($dir);
        if (! is_dir($root) || is_link($root)) {
            return false;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (self::isRoutePage($file, $root) && $this->wrote(BuildOutput::under($dir, substr($file->getPathname(), strlen($root) + 1)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@see $nitroOutputs}, relative to the application's directory.
     *
     * @return list<string>
     */
    public function nitroOutputs(): array
    {
        return $this->nitroOutputs === null ? [] : ($this->nitroOutputs)();
    }

    /** $relative, a path under the application's directory, as the checkout names it. */
    public function inCheckout(string $relative): string
    {
        return self::checkoutPath($this->appRoot, $relative);
    }

    /** $relative, a path under the application at $appRoot in the checkout, as the checkout names it. */
    public static function checkoutPath(string $appRoot, string $relative): string
    {
        $relative = trim($relative, '/');
        if ($appRoot === '') {
            return $relative === '' ? '.' : $relative;
        }

        return $relative === '' || $relative === '.' ? $appRoot : $appRoot.'/'.$relative;
    }

    /** Where detection expected the build's output. */
    public function predictedOutput(string $fallback = self::PREDICTED_FALLBACK): string
    {
        return NodeRuntime::safeOutputDir($this->decision['output_directory'] ?? null, $fallback);
    }

    /** The workspace a Next.js app sits in, '' for the root. */
    public function workspace(): string
    {
        return trim((string) ($this->decision['workspace_relative'] ?? ''), '/');
    }

    /** The package.json script $name in $dir, '' when it has none. */
    public function script(string $name, string $dir = ''): string
    {
        return self::scriptOf($this->packageJson($dir), $name);
    }

    /** The package.json script $name in the application's directory $appDir, before or after a build; '' when it has none. */
    public static function scriptIn(string $appDir, string $name): string
    {
        $package = json_decode((string) AccountHomeRead::contents(rtrim($appDir, '/').'/package.json'), true);

        return self::scriptOf(is_array($package) ? $package : [], $name);
    }

    /**
     * The package.json in $dir, decoded; empty when there is none.
     *
     * @return array<string, mixed>
     */
    public function packageJson(string $dir = ''): array
    {
        $package = json_decode((string) AccountHomeRead::contents($this->path(self::under($dir, 'package.json'))), true);

        return is_array($package) ? $package : [];
    }

    /** $path below $dir, both relative; '' is the application's directory. */
    public static function under(string $dir, string $path): string
    {
        $dir = trim($dir, '/');

        return $dir === '' || $dir === '.' ? $path : $dir.'/'.$path;
    }

    /** @param  array<string, mixed>  $package */
    private static function scriptOf(array $package, string $name): string
    {
        $script = is_array($package['scripts'] ?? null) ? ($package['scripts'][$name] ?? null) : null;

        return is_string($script) ? trim($script) : '';
    }

    private static function isRoutePage(\SplFileInfo $file, string $root): bool
    {
        return $file->isFile() && ! $file->isLink() && $file->getExtension() === 'html'
            && ! in_array(substr($file->getPathname(), strlen($root) + 1), self::NOT_ROUTES, true);
    }

    private function path(string $relative): string
    {
        return $this->appDir().'/'.ltrim($relative, '/');
    }
}
