<?php

namespace App\System\Services\Webserver;

use App\Exceptions\WebserverConfigRejectedException;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Services\Webserver;
use Illuminate\Support\Facades\Log;

/**
 * Puts a rendered file into nginx's `conf.d` only while the nginx that loads it accepts it. nginx refuses its whole
 * configuration over one bad file, so a vhost left there broken stops every later reload on the host and its own
 * domain is never served.
 *
 * The file is staged next to the live one and renamed over it (a second render of the same file only ever sees a whole
 * file), then `nginx -t` runs with it in place:
 * - it passes: the file stays, and the caller's reload sends it;
 * - nginx stops at this file (or at a certificate it names): the previous file is put back, or none is left when
 *   there was none, and the change is refused with what nginx said;
 * - nginx stops at another domain's vhost or certificate: that one is rendered once more from its stored settings, or
 *   removed when its domain is no longer stored, as the reload's own test does
 *   ({@see Webserver::assertNginxConfigAccepted()}), and the test repeated, once for each such vhost;
 * - it still fails elsewhere: a single file goes back and the change is refused; a batch keeps what nginx did not name,
 *   and the reload's test refuses.
 *
 * A batch ({@see batch()}) writes every file first and tests once: rendering a whole host must not cost one test per
 * site. A test that cannot run (the container is down) refuses nothing.
 *
 * A single file is written and tested, and a batch tested, under {@see VhostLock}: `nginx -t` loads every site's vhost
 * and certificate, so a test beside another project's change (a vhost written before the certificate it names) would
 * refuse a valid file for that project's half-written one.
 */
final class NginxConfigInstall
{
    /** Refusals one file at a time in one batch before the rest of it is put back at once: the render itself is wrong. */
    private const MAX_REFUSED_ONE_BY_ONE = 10;

    /** @var ?array<string, array{previous: ?string, written: string}> the open batch's files, by path */
    private ?array $batch = null;

    /** @var \Closure(): ?string */
    private readonly \Closure $serviceOf;

    private ?string $service = null;

    private bool $serviceKnown = false;

    /**
     * @param  \Closure(): ?string  $service  the compose service whose nginx loads these files now, null when none can
     *                                        be asked; asked only once a file has changed
     */
    public function __construct(
        private readonly EngineSystem $system,
        \Closure $service,
    ) {
        $this->serviceOf = $service;
    }

    /**
     * Writes $contents to $path, unless it already holds them.
     *
     * @throws WebserverConfigRejectedException outside a batch, when nginx refuses the file
     */
    public function write(string $path, string $contents): void
    {
        $previous = $this->system->filesystem()->cat($path);
        if ($previous === $contents) {
            return;
        }
        $this->replace($path, $contents, $previous);
    }

    /**
     * Writes $contents to $path, whose contents before this change are $previous (null for no file): for a caller that
     * has already cleared the file away itself.
     *
     * @throws WebserverConfigRejectedException outside a batch, when nginx refuses the file
     */
    public function replace(string $path, string $contents, ?string $previous): void
    {
        if ($this->batch !== null) {
            $this->system->filesystem()->writeFileReplacingPath($path, $contents);
            if ($previous !== $contents) {
                $this->batch[$path] = ['previous' => $this->batch[$path]['previous'] ?? $previous, 'written' => $contents];
            }

            return;
        }
        VhostLock::run(function () use ($path, $contents, $previous): void {
            $this->system->filesystem()->writeFileReplacingPath($path, $contents);
            if ($previous !== $contents) {
                $this->settle([$path => ['previous' => $previous, 'written' => $contents]], true);
            }
        });
    }

    /**
     * Runs $render, whose writes are tested together once it is done. A batch opened inside another joins it.
     *
     * @param  callable(): void  $render
     */
    public function batch(callable $render): void
    {
        if ($this->batch !== null) {
            $render();

            return;
        }
        $this->batch = [];
        try {
            $render();
        } catch (\Throwable $e) {
            $written = $this->batch;
            $this->batch = null;
            try {
                $this->settle($written, false);
            } catch (\Throwable $settling) {
                Log::warning('Testing the nginx files of a failed render failed too: '.$settling->getMessage());
            }

            throw $e;
        }
        $written = $this->batch;
        $this->batch = null;
        $this->settle($written, false);
    }

    /**
     * @param  array<string, array{previous: ?string, written: string}>  $files
     *
     * @throws WebserverConfigRejectedException
     */
    private function settle(array $files, bool $single): void
    {
        if ($files === [] || $this->service() === null) {
            return;
        }
        VhostLock::run(fn () => $this->settleLocked($files, $single));
    }

    /**
     * @param  array<string, array{previous: ?string, written: string}>  $files
     *
     * @throws WebserverConfigRejectedException
     */
    private function settleLocked(array $files, bool $single): void
    {
        $service = (string) $this->service();

        $webserver = $this->system->webserver();
        $repaired = [];
        $refused = [];
        while ($files !== []) {
            $output = $webserver->nginxConfigRefusal($service);
            if ($output === null) {
                break;
            }
            $verdict = (string) Webserver::configProblemFrom(1, $output);

            $named = self::fileNamedIn($output, array_keys($files));
            if ($named !== null) {
                $this->putBack($named, $files[$named]);
                unset($files[$named]);
                $refused[$named] = $verdict;
                if ($single) {
                    break;
                }
                if (count($refused) >= self::MAX_REFUSED_ONE_BY_ONE) {
                    $this->putBackAll($files, 'nginx refused too many of the files this render wrote');
                    $files = [];
                }

                continue;
            }

            $other = Webserver::domainNamedByNginxVerdict($output);
            if ($other !== null && count($repaired) < Webserver::MAX_VHOSTS_REPAIRED_PER_TEST
                && $webserver->renderAgainTheDomainNamedIn($output, [...self::domainsOf(array_keys($files)), ...$repaired])) {
                $repaired[] = $other;

                continue;
            }

            if ($single) {
                $this->putBackAll($files, 'nginx refused the configuration with it in place, at another file');

                throw new WebserverConfigRejectedException;
            }
            Log::warning('nginx refuses the configuration at a file this render did not write; its files stay, and the '
                .'reload refuses until that is fixed.', ['service' => $service, 'verdict' => $verdict]);
            break;
        }

        foreach ($refused as $path => $verdict) {
            Log::error('nginx refused a rendered file, so it was not put in place: '.basename($path).': '.$verdict);
        }
        if ($single && $refused !== []) {
            throw new WebserverConfigRejectedException(reset($refused));
        }
    }

    private function service(): ?string
    {
        if (! $this->serviceKnown) {
            $this->service = ($this->serviceOf)();
            $this->serviceKnown = true;
        }

        return $this->service;
    }

    /**
     * The one of $paths nginx stopped at: `in /etc/nginx/conf.d/<file>:<line>` (the vhosts directory is mounted
     * there), or a certificate of a domain whose vhost is one of them.
     *
     * @param  list<string>  $paths
     */
    public static function fileNamedIn(string $output, array $paths): ?string
    {
        $file = Webserver::confFileNamedByNginxVerdict($output);
        $domain = Webserver::domainNamedByNginxVerdict($output);
        foreach ($paths as $path) {
            $name = basename($path);
            if ($name === $file || ($domain !== null && strtolower($name) === $domain.'.conf')) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $paths
     * @return list<string> the domains whose vhosts these are
     */
    private static function domainsOf(array $paths): array
    {
        return array_map(static fn (string $path): string => strtolower(basename($path, '.conf')), $paths);
    }

    /** @param  array<string, array{previous: ?string, written: string}>  $files */
    private function putBackAll(array $files, string $why): void
    {
        foreach ($files as $path => $file) {
            $this->putBack($path, $file);
        }
        Log::error("Put back the previous nginx files ({$why}): ".implode(', ', array_map('basename', array_keys($files))));
    }

    /**
     * The file as it was before, or no file. A render of the same file that landed since is its writer's to test,
     * so it is left alone.
     *
     * @param  array{previous: ?string, written: string}  $file
     */
    private function putBack(string $path, array $file): void
    {
        $filesystem = $this->system->filesystem();
        if ($filesystem->cat($path) !== $file['written']) {
            return;
        }
        if ($file['previous'] === null) {
            $removed = $this->system->runProcess(Privileged::files()->removeIfExists($path));
            if (! $removed->isSuccessful()) {
                Log::error("Could not remove the refused nginx file {$path}: ".trim($removed->getErrorOutput()));
            }

            return;
        }
        $filesystem->writeFileReplacingPath($path, $file['previous']);
    }
}
