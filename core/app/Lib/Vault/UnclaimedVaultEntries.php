<?php

namespace App\Lib\Vault;

use App\Models\SecretVaultEntry;

/**
 * The project entries a create names that no project holds yet. Reading them binds them to the requested name before the
 * repository is checked, so a create refused after that gives them back, and a retry under another name may use them.
 */
final class UnclaimedVaultEntries
{
    /** @param list<int> $ids */
    private function __construct(
        private readonly array $ids,
        private readonly string $project,
    ) {}

    /** @param list<mixed> $values the fields as sent, each a literal or a `vault:<key>` */
    public static function among(array $values, string $project): self
    {
        $ids = [];
        foreach ($values as $value) {
            $entry = RequestVault::entry(is_string($value) ? $value : null);
            if ($entry !== null && ! $entry->isGlobal() && $entry->project === null) {
                $ids[] = (int) $entry->getKey();
            }
        }

        return new self(array_values(array_unique($ids)), $project);
    }

    public function release(): void
    {
        if ($this->ids === []) {
            return;
        }

        SecretVaultEntry::query()->whereKey($this->ids)->where('project', $this->project)->update(['project' => null]);
    }
}
