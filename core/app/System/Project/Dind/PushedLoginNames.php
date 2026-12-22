<?php

namespace App\System\Project\Dind;

/**
 * Which of the names pushed files sign in with can become the target's. A file is rewritten by name, so a name means
 * one thing in all of them, and a database and each user granted on it change together or not at all: with one side
 * changed the files hold a login that opens nothing, while the source's own pair still does.
 */
final class PushedLoginNames
{
    /** @var array<string, string> source name => target name */
    private array $targets = [];

    /** @var array<string, string> source name that stays => why */
    private array $kept = [];

    /** @var array<string, true> source names a caller's own warning already covers */
    private array $covered = [];

    /** @var list<array{0: string, 1: string}> source database, a source user granted on it */
    private array $logins = [];

    /** One name of the source's and what it is called on the target; two different answers leave it as it is. */
    public function add(string $source, string $target): void
    {
        $known = $this->targets[$source] ?? $target;
        if ($known !== $target) {
            $this->keep($source, "'{$source}' is '{$known}' and '{$target}' there");
        }
        $this->targets[$source] = $known;
    }

    public function keep(string $source, string $why): void
    {
        $this->kept[$source] ??= $why;
    }

    /** {@see keep()} for a name the caller warns about itself. */
    public function keepCovered(string $source, string $why): void
    {
        $this->keep($source, $why);
        $this->covered[$source] = true;
    }

    public function login(string $database, string $user): void
    {
        $this->logins[] = [$database, $user];
    }

    /**
     * What to rename. A name that stays but holds one that changes is in it as itself, so the change does not reach
     * inside it.
     *
     * @return array<string, string> source name => target name
     */
    public function names(): array
    {
        $kept = $this->kept();
        $names = array_diff_key($this->targets, $kept);
        foreach (array_keys($kept) as $name) {
            foreach (array_keys($names) as $renamed) {
                if (str_contains((string) $name, (string) $renamed)) {
                    $names[$name] = (string) $name;
                }
            }
        }

        return $names;
    }

    /** One warning naming what the target has a name for and the files keep, with the reasons; none when nothing is. */
    public function warning(string $from, string $to): ?string
    {
        $left = array_diff_key(array_intersect_key($this->kept(), $this->targets), $this->covered);
        if ($left === []) {
            return null;
        }

        return "The pushed files still name {$from}'s '".implode("', '", array_keys($left))."': "
            .implode('; ', array_unique($left)).". Put that right on {$to} and push again, or change the names in {$to}'s settings.";
    }

    /** @return array<string, string> source name => why it stays, its own reason or the one of a name it signs in with */
    private function kept(): array
    {
        $kept = $this->kept;
        do {
            $before = count($kept);
            foreach ($this->logins as [$database, $user]) {
                $why = $kept[$database] ?? $kept[$user] ?? null;
                if ($why !== null) {
                    $kept += [$database => $why, $user => $why];
                }
            }
        } while (count($kept) > $before);

        return $kept;
    }
}
