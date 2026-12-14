<?php

namespace App\Console\Commands\Vault;

use App\Models\SecretVaultEntry;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The inventory: what is stored, never the values; no command prints a secret. `purpose` tells entries of one
 * `type` apart, since the secret cannot be read back.
 */
class VaultSecretListCommand extends Command
{
    protected $signature = 'vault:secret:list
                            {--type= : Only entries of this type}
                            {--scope= : Only project or only global entries}';

    protected $description = 'List vault entries: reference, type, purpose, scope, status and dates -- never the secret';

    public function handle(): int
    {
        $query = SecretVaultEntry::query()->orderByDesc('id');

        if (is_string($type = $this->option('type')) && $type !== '') {
            $query->where('type', $type);
        }
        if (is_string($scope = $this->option('scope')) && $scope !== '') {
            if (! in_array($scope, SecretVaultEntry::SCOPES, true)) {
                $this->error('Scope must be one of: '.implode(', ', SecretVaultEntry::SCOPES).'.');

                return self::FAILURE;
            }
            $query->where('scope', $scope);
        }

        /** @var list<SecretVaultEntry> $entries */
        $entries = $query->get()->all();

        if ($entries === []) {
            $this->line('No vault entries.');

            return self::SUCCESS;
        }

        $this->table(
            ['ref', 'type', 'purpose', 'scope', 'project', 'status', 'check', 'used', 'created', 'expires', 'link closes'],
            array_map(fn (SecretVaultEntry $e) => [
                $e->reference(),
                $e->type,
                // Truncated rather than wrapped: one row per entry keeps the
                // table scannable, and the full text is in the API response.
                $e->purpose === null ? '-' : Str::limit($e->purpose, 40),
                $e->scope,
                $e->project ?? '-',
                $e->status(),
                $e->verification['result'] ?? '-',
                $e->use_count,
                $e->created_at?->format('Y-m-d H:i') ?? '-',
                $e->expires_at?->format('Y-m-d H:i') ?? 'never',
                $e->link_expires_at?->format('Y-m-d H:i') ?? '-',
            ], $entries),
        );

        $this->line('The secret itself is never shown. Delete one with: vault:secret:delete <ref>');

        return self::SUCCESS;
    }
}
