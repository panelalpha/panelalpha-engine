<?php

namespace App\Lib\Project;

use App\Lib\Deploy\Source\GitRepoInput;
use App\Lib\Deploy\Source\GitTokenInput;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Domains\DomainPlan;
use App\Lib\Host\HostMemory;
use App\Lib\Host\ProjectMemory;
use App\Lib\Limits\ResourceLimit;
use App\Rules\AccountCpuLimit;
use App\Rules\AccountMemoryLimit;
use App\Rules\DiskSpaceAboveZero;
use App\Rules\DomainName;
use App\Rules\EnvVarKeys;
use App\Rules\EnvVarKeysNotReserved;
use App\Rules\EnvVarValues;
use App\Rules\GitAccessToken;
use App\Rules\GitRepositoryUrl;
use App\Rules\InodesAboveZero;
use App\Rules\LsphpWorkerCount;
use App\Rules\PhpFpmPoolSizes;
use App\Rules\ProjectName;
use App\Rules\RedirectUrl;
use App\Rules\RedisConfigValues;
use App\Rules\RuntimeSettingsLines;
use App\Rules\SitePasswordLength;
use App\Rules\UnlimitedOrAtLeastZero;
use App\System\Project\Git\Ref as GitRef;

/**
 * What a project create accepts: the input it rewrites before validating, and the rules it validates against, read by
 * POST /users, POST /projects and the CLI alike.
 */
final class NewProjectRules
{
    /** A project served on the server's own address only: no domain, its name only reserved. Not part of the API body. */
    public const NO_DOMAIN = 'no_domain';

    /**
     * The fields to overwrite before validation, and what the caller called the project name. A missing `memory_limit`
     * becomes the default, since every project has one; a schemeless `git_repo` (`github.com/owner/repo`) is accepted.
     *
     * @param  array<string, mixed>  $input
     * @param  ?HostMemory  $memory  the reading {@see rules()} checks the default against
     * @return array{0: array<string, mixed>, 1: string}
     */
    public static function normalised(array $input, ?HostMemory $memory = null): array
    {
        [$changes, $nameField] = self::normalisedName($input);

        if (array_key_exists('domain', $input)) {
            $changes['domain'] = self::normalisedDomain($input['domain']);
        }

        if (($input['memory_limit'] ?? null) === null) {
            $changes['memory_limit'] = ProjectMemory::defaultMb($memory);
        }

        $gitRepo = $input['git_repo'] ?? null;
        if (is_string($gitRepo) && trim($gitRepo) !== '') {
            $changes['git_repo'] = GitRepoInput::normalise($gitRepo);
        }

        return [$changes, $nameField];
    }

    /**
     * Whether a create makes a container project: one named `dind`, or one with a `git_repo`, which deploys into it.
     *
     * @param  array<string, mixed>  $input
     */
    public static function createsContainer(array $input): bool
    {
        $gitRepo = $input['git_repo'] ?? null;

        return ($input['template'] ?? null) === 'dind' || (is_string($gitRepo) && trim($gitRepo) !== '');
    }

    /**
     * The project name alone, for a request that takes nothing else of a create.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: array<string, mixed>, 1: string}
     */
    public static function normalisedName(array $input): array
    {
        return self::namesTheProjectAsName($input)
            ? [['username' => $input['name']], 'name']
            : [[], 'username'];
    }

    /**
     * `name` is what every other client calls this field, so it is accepted as an alias of the
     * documented `username` rather than ignored, which would derive a name the caller never asked for.
     *
     * @param  array<string, mixed>  $input
     */
    private static function namesTheProjectAsName(array $input): bool
    {
        return ! array_key_exists('username', $input) && array_key_exists('name', $input);
    }

    /** MCP and the CLI skip the trimming middleware, and `example.com\n` must not be a second name for `example.com`. */
    private static function normalisedDomain(mixed $domain): mixed
    {
        return is_string($domain) ? strtolower(trim($domain)) : $domain;
    }

    /**
     * Some fields are checked for shape only: `stages` against the manifest grammar by DeployPlanInput, `recipe` against the
     * recipe registry, and `git_branch` by ProjectCreator's repository probe, the one check that leaves the host.
     *
     * @param  string  $nameField  what the caller called the project name
     * @param  mixed  $domain  the normalised `domain` field
     * @param  bool  $container  whether the create makes a container project ({@see createsContainer()})
     * @param  bool  $sshWithKey  the create carries a deploy key, so `git_repo` may be an SSH remote
     * @param  ?HostMemory  $memory  the reading {@see normalised()} took the default from
     * @return array<string, mixed>
     */
    public static function rules(string $nameField, mixed $domain, bool $container, bool $sshWithKey = false, mixed $tunnel = null, ?HostMemory $memory = null): array
    {
        return [
            'username' => self::nameRules($nameField),
            'domain' => 'string|regex:'.DomainName::REGEX,
            'domain_redirect_url' => ['url', 'nullable', new RedirectUrl],
            'email' => 'email',
            'disk_space_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero, new DiskSpaceAboveZero, 'max:'.ResourceLimit::MAX_DISK_SPACE_MB],
            'memory_limit' => ['integer', new AccountMemoryLimit($memory, $container)],
            'cpu_limit' => ['numeric', 'nullable', new UnlimitedOrAtLeastZero, new AccountCpuLimit],
            'device_read_bps' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'device_write_bps' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'bandwidth_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'mysql_databases_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'pgsql_databases_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'ftp_accounts_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'sftp_accounts_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'addon_domains_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'subdomains_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'inodes_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero, new InodesAboveZero, 'max:'.ResourceLimit::MAX_INODES],
            'php_fpm_pool_settings' => ['string', 'nullable', RuntimeSettingsLines::fpmPool(), new PhpFpmPoolSizes],
            'lsphp_settings' => ['string', 'nullable', RuntimeSettingsLines::lsphp(), new LsphpWorkerCount],
            'redis_config' => ['string', 'nullable', new RedisConfigValues],
            'dedicated_ipv4' => 'boolean|nullable',
            'dedicated_ipv6' => 'boolean|nullable',
            'template' => 'string|nullable',
            'tunnel' => [
                'string',
                'nullable',
                'in:'.implode(',', DomainPlan::TUNNELS),
                self::onlineTunnelServesTheDomain($domain),
            ],
            'git_repo' => ['nullable', ...self::gitRepositoryRules($sshWithKey)],
            'git_branch' => self::gitBranchRules(),
            'git_token' => self::gitTokenRules(),
            ...self::envVarRules(),
            'password' => ['string', 'nullable', 'min:1', 'max:255', 'not_regex:/\x00/', new SitePasswordLength],
            'stages' => 'array|nullable',
            'recipe' => 'string|nullable|max:64',
            'workload' => self::workloadRules($domain, $container, $tunnel),
        ];
    }

    /**
     * `web` or `worker`; a worker runs in a container and has no domain, so naming one with it, or a tunnel to one, is a
     * contradiction.
     *
     * @return array<int, mixed>
     */
    public static function workloadRules(mixed $domain = null, bool $container = true, mixed $tunnel = null): array
    {
        return ['string', 'nullable', 'in:'.implode(',', Workload::VALUES), self::workerFits($domain, $container, $tunnel)];
    }

    private static function workerFits(mixed $domain, bool $container, mixed $tunnel): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($domain, $container, $tunnel): void {
            if ($value !== Workload::WORKER) {
                return;
            }
            if (! $container) {
                $fail('A worker runs in a container project; a php_hosting project serves PHP over HTTP.');
            } elseif (is_string($domain) && $domain !== '') {
                $fail('A worker has no domain: leave the domain out, or create a web project.');
            } elseif (is_string($tunnel) && $tunnel !== '' && $tunnel !== DomainPlan::TUNNEL_NONE) {
                $fail('A worker has no domain to tunnel to: leave the tunnel out, or create a web project.');
            }
        };
    }

    /**
     * {@see NO_DOMAIN}: a container project served on the server's own address, so a domain, a tunnel or a worker
     * contradicts it.
     *
     * @return array<int, mixed>
     */
    public static function noDomainRules(mixed $domain, bool $container, mixed $tunnel, mixed $workload): array
    {
        return ['boolean', 'nullable', static function (string $attribute, mixed $value, \Closure $fail) use ($domain, $container, $tunnel, $workload): void {
            if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                return;
            }
            if (! $container) {
                $fail('A project with no domain is a container project served on the server\'s own address.');
            } elseif (is_string($domain) && $domain !== '') {
                $fail('A project with no domain takes no domain: leave one of them out.');
            } elseif ($tunnel === DomainPlan::TUNNEL_PANELALPHA) {
                $fail('A project with no domain has no domain to tunnel to: leave the tunnel out.');
            } elseif ($workload === Workload::WORKER) {
                $fail('A worker already has no domain: leave no-domain out.');
            }
        }];
    }

    /**
     * A project name's shape, without the `required` the caller decides: a
     * create may leave the name to the engine.
     *
     * @param  string  $nameField  what the caller called the project name
     * @return array<int, mixed>
     */
    public static function nameRules(string $nameField): array
    {
        return ['string', new ProjectName($nameField)];
    }

    /**
     * The keys a flat create body takes: every rule, and `name` for `username`.
     *
     * @return list<string>
     */
    public static function flatKeys(): array
    {
        return [...array_keys(self::rules('username', null, false)), 'name'];
    }

    /**
     * What each field holds, said in a refusal so a caller can fix the value
     * without reading the docs.
     *
     * @return array<string, array{expected: string, examples?: list<string>}>
     */
    public static function expectations(): array
    {
        $count = static fn (string $what, string $example): array => [
            'expected' => $what,
            'examples' => [$example],
        ];

        return [
            'username' => ['expected' => ProjectName::EXPECTED, 'examples' => ProjectName::EXAMPLES],
            'domain' => ['expected' => 'a hostname, lowercase, without scheme or path', 'examples' => ['shop.example.com']],
            'domain_redirect_url' => ['expected' => 'an absolute URL', 'examples' => ['https://example.com/']],
            'email' => ['expected' => 'an email address', 'examples' => ['ops@example.com']],
            'disk_space_limit' => $count('an integer number of MB, -1 for unlimited', '10240'),
            'memory_limit' => $count('an integer number of MB, '.ProjectMemory::MIN_MB.' or more, '.ProjectMemory::CONTAINER_MIN_MB
                .' or more for a container project; omitted, the server default', '512'),
            'cpu_limit' => $count('a number of CPU cores, fractions allowed, -1 for unlimited', '1.5'),
            'bandwidth_limit' => $count('an integer number of MB a month, -1 for unlimited', '100000'),
            'inodes_limit' => $count('an integer, -1 for unlimited', '500000'),
            'tunnel' => ['expected' => 'one of: '.implode(', ', DomainPlan::TUNNELS), 'examples' => DomainPlan::TUNNELS],
            'git_branch' => ['expected' => 'the name of a branch or tag in the repository', 'examples' => ['main', 'v1.2.0']],
            'env_vars' => ['expected' => 'an object of KEY: "value" strings, at most 200', 'examples' => ['{"APP_ENV": "production"}']],
            'password' => ['expected' => 'a string of 1-255 characters and at most 72 bytes'],
            'recipe' => ['expected' => 'a recipe name, at most 64 characters'],
            'workload' => ['expected' => 'one of: '.implode(', ', Workload::VALUES), 'examples' => [Workload::WORKER]],
            'template' => ['expected' => 'a template name; dind for a git_repo', 'examples' => ['dind']],
        ];
    }

    /**
     * The repository URL grammar, without the `nullable` or `required` the
     * caller decides: a create may omit it, an attach may not. An SSH remote
     * passes only when a deploy key comes with it.
     *
     * @return array<int, mixed>
     */
    public static function gitRepositoryRules(bool $sshWithKey = false): array
    {
        return ['string', 'max:'.GitRepoInput::MAX_LENGTH, new GitRepositoryUrl(false, $sshWithKey)];
    }

    /**
     * A branch or tag name in the repository.
     *
     * @return array<int, mixed>
     */
    public static function gitBranchRules(): array
    {
        return ['string', 'nullable', 'max:255', self::validRefName()];
    }

    /**
     * An HTTPS token, or a `vault:` reference to one.
     *
     * @return array<int, mixed>
     */
    public static function gitTokenRules(): array
    {
        return ['nullable', 'string', 'max:'.GitTokenInput::MAX_LENGTH, new GitAccessToken];
    }

    /**
     * The env override field, as every deploy endpoint declares it.
     *
     * @return array<string, mixed>
     */
    public static function envVarRules(): array
    {
        return [
            'env_vars' => ['array', 'nullable', 'max:200', new EnvVarKeys, new EnvVarKeysNotReserved, new EnvVarValues],
            'env_vars.*' => 'string|nullable|max:8192',
        ];
    }

    /**
     * A git source given to a project that exists: the repository required,
     * and the build options of the deploy it starts.
     *
     * @param  bool  $sshWithKey  a deploy key comes with it, so `git_repo` may be an SSH remote
     * @return array<string, mixed>
     */
    public static function attachRules(bool $sshWithKey = false): array
    {
        return [
            'git_repo' => ['required', ...self::gitRepositoryRules($sshWithKey)],
            'git_branch' => self::gitBranchRules(),
            'git_token' => self::gitTokenRules(),
            ...self::buildRules(),
        ];
    }

    /**
     * What a deploy of a project that exists takes beside its source.
     *
     * @return array<string, mixed>
     */
    public static function buildRules(): array
    {
        return [
            ...self::envVarRules(),
            'stages' => 'array|nullable',
            'recipe' => 'string|nullable|max:64',
            'workload' => ['nullable', self::workloadIsTheProjects()],
        ];
    }

    /** A project that exists changes its workload on itself, where the change redeploys it and its routes follow. */
    private static function workloadIsTheProjects(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            $fail('The workload of a project that exists is a setting of the project, not of its source: set the project\'s `workload`, which redeploys it with its routes following.');
        };
    }

    /**
     * A PanelAlpha Online tunnel serves the name it is attached to, so naming another domain
     * with one is a contradiction that would look like it worked; it is refused here, as is
     * asking for no tunnel on a name under panelalpha.online, which only that tunnel serves.
     */
    private static function onlineTunnelServesTheDomain(mixed $domain): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($domain): void {
            // Without the tunnel the name is never registered with PanelAlpha Online, and its public address serves
            // the proxy's error page while the project reports active.
            if ($value === DomainPlan::TUNNEL_NONE && is_string($domain) && DomainPlan::inOnlineZone($domain)) {
                $fail(
                    'A name under panelalpha.online is served only through its PanelAlpha Online tunnel, so the '
                    .'tunnel cannot be none for '.$domain.'. Leave the tunnel out or set it to panelalpha, or use a '
                    .'domain of your own.'
                );

                return;
            }
            if ($value !== DomainPlan::TUNNEL_PANELALPHA) {
                return;
            }
            if (is_string($domain) && $domain !== '' && DomainPlan::onlineLabel($domain) === null) {
                $fail(
                    'A PanelAlpha Online tunnel serves the name it is attached to, so the domain '
                    .'must be that name. Omit `domain` to have one allocated, or set a Cloudflare '
                    .'token on the project and use the tunnels endpoint for '.$domain.'.'
                );
            }
        };
    }

    private static function validRefName(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && $value !== '' && ! GitRef::isValidName($value)) {
                $fail("'{$value}' is not a valid branch or tag name.");
            }
        };
    }
}
