<?php

namespace App\Console\Commands\Api;

use App\Models\Admin;
use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

class ApiTokensListCommand extends Command
{
    /** The old spelling still answers, so nothing scripted against it breaks. */
    protected $aliases = ['api-tokens:list'];

    protected $signature = 'api:token:list';

    protected $description = 'List all API tokens for the root admin';

    public function handle(): int
    {
        $tokens = Admin::rootAccount()
            ->tokens()
            ->orderBy('id')
            ->get(['id', 'name', 'last_used_at', 'revoked_at', 'created_at'])
            ->map(fn (PersonalAccessToken $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'last_used_at' => $t->last_used_at ?? 'never',
                'revoked_at' => $t->revoked_at ?? '-',
                'created_at' => $t->created_at,
            ])
            ->toArray();

        $this->table(
            ['ID', 'Name', 'Last Used', 'Revoked At', 'Created'],
            $tokens
        );

        return 0;
    }
}
