<?php

namespace App\System\Project;

use App\System as EngineSystem;
use App\System\Privileged;
use RuntimeException;

/**
 * The move-aside / move-in / rollback protocol of a push into a home and of a classic restore: the live home's entries
 * go aside, the incoming ones take their place, and a failed restore puts the aside back. Every step runs as root.
 */
final class HomeSwap
{
    private bool $started = false;

    /** @var list<string> */
    private array $movedAside = [];

    /** @var list<string> */
    private array $movedIn = [];

    /** @var list<string> */
    private array $kept = [];

    public function __construct(
        private readonly EngineSystem $system,
        private readonly string $home,
        private readonly int $timeout,
    ) {}

    /**
     * @param  list<string>  $skipEntries  home entries never moved aside
     * @param  list<string>  $keepUnlessIncoming  home entries left where they are unless the incoming files bring their
     *                                            own: the directories of the project's other domains ({@see OtherDomainRoots})
     * @param  ?list<string>  $onlyEntries  when given, the only home entries the swap replaces (the project's own site);
     *                                      everything else in the home is left where it is, $keepUnlessIncoming aside
     */
    public function swap(
        string $incomingDir,
        string $asideDir,
        array $skipEntries,
        string $label,
        array $keepUnlessIncoming = [],
        ?array $onlyEntries = null,
    ): void {
        $this->started = true;
        $this->run(
            Privileged::files()->makeDirectories($asideDir),
            'Failed to create '.basename($asideDir).' directory',
        );

        $incomingName = basename($incomingDir);
        $incoming = $this->list($incomingDir, "Failed to list {$incomingName} directory before {$label}.");
        if ($onlyEntries !== null) {
            $stray = array_values(array_diff($incoming, $onlyEntries));
            if ($stray !== []) {
                throw new RuntimeException("Refusing {$label}: the incoming files hold more than the site (".implode(', ', $stray).').');
            }
            $home = $this->list($this->home, "Failed to list target home before {$label}.");
            $this->kept = array_values(array_diff($home, $onlyEntries, $skipEntries));
        } else {
            $this->kept = array_values(array_diff($keepUnlessIncoming, $incoming));
        }

        $this->moveHomeAside($asideDir, [...$skipEntries, ...$this->kept], $label);

        foreach ($incoming as $entry) {
            $this->run(
                Privileged::files()->move($incomingDir.'/'.$entry, $this->home.'/'),
                "Failed to move incoming '{$entry}' into target home",
            );
            $this->movedIn[] = $entry;
        }

        if ($this->isDirectory($incomingDir)) {
            $this->run(
                Privileged::files()->removeEmptyDirectory($incomingDir),
                "Failed to remove empty {$incomingName} directory after swap",
            );
        }
    }

    /**
     * @param  list<string>  $skipEntries
     */
    private function moveHomeAside(string $asideDir, array $skipEntries, string $label): void
    {
        foreach ($this->list($this->home, "Failed to list target home before {$label}.") as $entry) {
            if (in_array($entry, $skipEntries, true)) {
                continue;
            }
            $this->run(
                Privileged::files()->move($this->home.'/'.$entry, $asideDir.'/'),
                "Failed to move '{$entry}' aside before {$label}",
            );
            $this->movedAside[] = $entry;
        }
    }

    /**
     * The entries of $keepUnlessIncoming the last swap left in the home, as the incoming files had none of their own.
     *
     * @return list<string>
     */
    public function keptEntries(): array
    {
        return $this->kept;
    }

    /** The same swap, what it moved kept, its later steps run on $timeout. */
    public function withTimeout(int $timeout): self
    {
        $copy = new self($this->system, $this->home, $timeout);
        $copy->started = $this->started;
        $copy->movedAside = $this->movedAside;
        $copy->movedIn = $this->movedIn;
        $copy->kept = $this->kept;

        return $copy;
    }

    public function hasStarted(): bool
    {
        return $this->started;
    }

    /**
     * Undo what this instance's swap() moved, however far it got: the entries it moved in go to $incomingDir, those it
     * moved aside come back, and nothing else in the home is touched.
     */
    public function undo(string $incomingDir, string $asideDir, string $label): void
    {
        if ($this->movedIn !== []) {
            $this->run(Privileged::files()->makeDirectories($incomingDir), "Failed to recreate the incoming directory for {$label} undo");
        }

        foreach ($this->movedIn as $index => $entry) {
            $this->run(
                Privileged::files()->move($this->home.'/'.$entry, $incomingDir.'/'),
                "Failed to move incoming '{$entry}' out during {$label} undo",
            );
            unset($this->movedIn[$index]);
        }

        foreach ($this->movedAside as $index => $entry) {
            $this->run(
                Privileged::files()->move($asideDir.'/'.$entry, $this->home.'/'),
                "Failed to move '{$entry}' back during {$label} undo",
            );
            unset($this->movedAside[$index]);
        }
    }

    /**
     * @param  list<string>  $argv
     */
    private function run(array $argv, string $context): void
    {
        $process = $this->system->runProcess($argv, [], $this->timeout);
        if ($process->isSuccessful()) {
            return;
        }

        $output = trim($process->getErrorOutput().' '.$process->getOutput());
        throw new RuntimeException($output !== '' ? "{$context}: {$output}" : $context);
    }

    /**
     * @return list<string>
     */
    private function list(string $dir, string $context): array
    {
        $process = $this->system->runProcess(Privileged::files()->listAllNames($dir), [], $this->timeout);
        if (! $process->isSuccessful()) {
            throw new RuntimeException($context);
        }

        $entries = [];
        foreach (preg_split('/\R/', trim($process->getOutput())) ?: [] as $entry) {
            $entry = trim($entry);
            if ($entry !== '') {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    private function isDirectory(string $dir): bool
    {
        return $this->system
            ->runProcess(Privileged::files()->isDirectory($dir), [], $this->timeout)
            ->isSuccessful();
    }
}
