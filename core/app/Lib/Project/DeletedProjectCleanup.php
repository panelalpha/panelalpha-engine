<?php

namespace App\Lib\Project;

use App\Auth\TokenAbilities;
use App\Lib\Host\ProjectStats;
use App\Lib\Usage\StoredProjectUsage;
use App\Models\PersonalAccessToken;
use App\Models\SecretVaultEntry;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\Log;

/**
 * What stays bound to a deleted project's name, forgotten so a project created again under it inherits none of it.
 * Every step runs whatever the one before it did: a locked database is retried, and a step that still fails is logged
 * on its own, since the project it belonged to is already gone.
 */
class DeletedProjectCleanup
{
    use DetectsConcurrencyErrors;

    /** Milliseconds waited before each retry of a step the database refused as locked. */
    private const LOCKED_RETRY_DELAYS_MS = [100, 250, 500, 1000];

    public function forget(string $username): void
    {
        $this->attempt('metrics', $username, static fn () => ProjectStats::forget($username));
        $this->attempt('usage', $username, static fn () => StoredProjectUsage::forget($username));
        $this->attempt('token scopes', $username, fn () => $this->forgetTokenScopes($username));
        $this->attempt('vault entries', $username, fn () => $this->forgetVaultEntries($username));
    }

    /** @param  callable(): mixed  $step */
    private function attempt(string $what, string $username, callable $step): void
    {
        try {
            retry(self::LOCKED_RETRY_DELAYS_MS, $step, 0, fn (\Throwable $e): bool => $this->causedByConcurrencyError($e));
        } catch (\Throwable $e) {
            Log::warning("Could not forget the {$what} of deleted project '{$username}': ".$e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * Another token scoped to this name would reach the next project created
     * under it; it keeps its scope, without this project.
     */
    private function forgetTokenScopes(string $username): void
    {
        foreach ($this->tokensScopedTo($username) as $token) {
            $abilities = TokenAbilities::of($token);
            $remaining = array_values(array_filter(
                $abilities->projects() ?? [],
                static fn (string $name): bool => mb_strtolower($name) !== mb_strtolower($username)
            ));
            $token->forceFill(['abilities' => $abilities->withProjects($remaining)])->save();
        }
    }

    /**
     * Read in full before any is written: a write while a read is still open on the connection is refused at once
     * by SQLite when another connection has written since that read began.
     *
     * @return list<PersonalAccessToken>
     */
    private function tokensScopedTo(string $username): array
    {
        return PersonalAccessToken::query()
            ->get()
            ->filter(static fn (PersonalAccessToken $token): bool => TokenAbilities::scopeNames(TokenAbilities::of($token)->projects() ?? [], $username))
            ->values()
            ->all();
    }

    /** A project entry bound to this name would be handed to the next project created under it, and refused to every other. */
    private function forgetVaultEntries(string $username): void
    {
        SecretVaultEntry::query()
            ->where('scope', SecretVaultEntry::SCOPE_PROJECT)
            ->where('project', $username)
            ->delete();
    }
}
