<?php

namespace App\Console\Commands\Domains;

use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Lib\Domains\HttpsPorts;
use App\Lib\Domains\HttpsPortsChange;
use App\Models\Domain;
use App\Models\Tunnel;
use App\Models\User;
use App\System\Project;
use App\System\Project\Domain as ProjectDomain;
use Illuminate\Console\Command;
use Symfony\Component\Console\Helper\Table;

class DomainsDelete extends Command
{
    use ConfirmsChanges;

    protected $aliases = ['domains:delete', 'projects:domains:delete'];

    protected $signature = 'domain:delete
        {domain? : Domain name or alias to delete}
        {--domain= : Domain name (alternative to the positional argument)}
        {--project= : Project that owns the domain; when given, a domain of another project is refused}
        {--force : Skip confirmation}';

    protected $description = 'Delete a domain (nginx vhost, proxy rules, and any attached tunnels); its files are kept';

    public function handle(): int
    {
        $positional = strtolower(trim((string) ($this->argument('domain') ?? '')));
        $optionDomain = strtolower(trim((string) ($this->option('domain') ?? '')));
        if ($positional !== '' && $optionDomain !== '' && $positional !== $optionDomain) {
            $this->error("Conflicting domain names: argument '{$positional}' vs --domain='{$optionDomain}'.");

            return 1;
        }
        $domainName = $positional !== '' ? $positional : $optionDomain;
        $project = trim((string) $this->option('project'));

        if ($domainName === '') {
            $this->error('Domain name is required (positional argument or --domain).');

            return 1;
        }
        $user = $project === '' ? null : User::findByUsername($project);
        if ($project !== '' && ! $user) {
            $this->error("Project '{$project}' not found.");

            return 1;
        }

        $domain = Domain::findByNameOrAlias($domainName);
        if ($user === null) {
            $user = $domain?->user;
            if (! $domain || ! $user) {
                $this->error("Domain '{$domainName}' not found.");

                return 1;
            }
        } elseif (! $domain || (int) $domain->user_id !== (int) $user->id) {
            $this->error("Domain '{$domainName}' not found for project '{$project}'.");

            return 1;
        }

        if ($refusal = $domain->mainDomainDeleteRefusal()) {
            $this->error($refusal);

            return 1;
        }

        if ($domain->subdomains()->exists()) {
            $this->error("Cannot delete domain '{$domain->domain}' while subdomains still exist.");

            return 1;
        }

        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }

        $tunnels = Tunnel::forDomain($domain);
        $tunnelLines = array_map(
            static fn (Tunnel $t): string => "{$t->hostname} ({$t->provider})",
            $tunnels
        );

        $this->line('');
        $this->info('Delete domain');
        $table = new Table($this->output);
        $table->setRows([
            ['Domain', $domain->domain],
            ['Project', $user->username],
            ['Type', $domain->type ?? '-'],
            ['Aliases', $domain->getAliases() === [] ? '-' : implode("\n", $domain->getAliases())],
            ['Tunnels', $tunnelLines === [] ? '-' : implode("\n", $tunnelLines)],
        ]);
        $table->render();
        $this->comment('This removes the domain, its proxy rules, nginx vhost, and any attached tunnels. '.self::filesKept($domain));

        if (! $this->option('force') && ! $this->confirm('Delete this domain?')) {
            $this->info('Cancelled.');

            return 0;
        }

        try {
            $closesPorts = HttpsPorts::hasExtra($domain);
            $this->projectDomain($domain)->deleteOnRequest();
            $domain->delete();
            if ($closesPorts) {
                app(HttpsPortsChange::class)->listenersChanged();
            }
            $this->project($user)->syncPhpHandlersScripts();
            $this->project($user)->syncServices();
        } catch (\Throwable $e) {
            $this->error('Domain delete failed: '.$e->getMessage());

            return 1;
        }

        $this->info("Domain '{$domainName}' deleted. ".self::filesKept($domain));
        $this->line('');

        return 0;
    }

    private static function filesKept(Domain $domain): string
    {
        $directories = array_map(static fn (string $dir): string => '~'.$dir, $domain->directoriesKeptOnDelete());

        return 'Its files are kept in '.implode(' and ', $directories).'.';
    }

    protected function projectDomain(Domain $domain): ProjectDomain
    {
        return $domain->projectDomain();
    }

    protected function project(User $user): Project
    {
        return $user->project();
    }
}
