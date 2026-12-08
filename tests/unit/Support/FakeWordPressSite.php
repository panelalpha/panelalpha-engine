<?php

namespace Tests\Support;

use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\PhpHosting\WordPress\WordPress;
use App\System\Project\PhpHosting\WordPress\WpCli;
use App\System\Services\Webserver;
use Mockery;

/** A WordPress install in memory: answers the WP-CLI config, option, search-replace, db query and cache calls it receives. */
final class FakeWordPressSite
{
    /** @var list<list<string>> */
    public array $calls = [];

    /** @var list<string> SQL received by `wp db query` */
    public array $queries = [];

    /** What a SELECT through `wp db query` answers: the network's siteurl row. */
    public string $networkSiteUrl = '';

    /** What a SELECT of the main site's {prefix}blogs row answers: its host. */
    public string $mainSiteHost = '';

    /** Network tables holding real rows: when set, `wp db query` runs on them instead. */
    public ?\PDO $networkTables = null;

    /** What `core is-installed` answers: an installed site, one that is not, no WordPress at all, or WP-CLI's own result. */
    public bool|\RuntimeException|array $installed = true;

    /** @var list<bool|\RuntimeException|array{exit_code: int, stdout: string, stderr: string}> answered first, one per call */
    public array $installedFirst = [];

    /**
     * @param array<string, mixed>  $constants wp-config.php
     * @param array<string, string> $options   the database
     * @param array<string, string> $variables wp-config.php, such as table_prefix
     */
    public function __construct(
        public array $constants,
        public array $options,
        public array $variables = [],
        public string $home = '/home/site',
    ) {
    }

    public function wordPress(?string $path = null): WordPress
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'site';
        $project = Mockery::mock(Project::class);
        $home = $this->home;
        $project->shouldReceive('homeDirPath')->andReturn($home);
        $project->shouldReceive('resolvePath')->andReturnUsing(
            static fn (string $path): string => str_starts_with($path, rtrim($home, '/').'/') ? $path : rtrim($home, '/').'/'.ltrim($path, '/'),
        );
        $project->shouldReceive('runWpCli')->andReturnUsing(fn (array $args): array => $this->answer($args));
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn('/site.test/public_html');
        $user->shouldReceive('project')->andReturn($project);
        $user->shouldReceive('getMainDomain')->andReturn($domain);

        return new WordPress($user, WpCli::for($user, $path, system: $this->nginxHost(), skipPlugins: true));
    }

    /** @return list<list<string>> the search-replace calls, in order */
    public function searchReplaces(): array
    {
        return array_values(array_filter($this->calls, static fn (array $args): bool => $args[0] === 'search-replace'));
    }

    private function nginxHost(): System
    {
        $webserver = Mockery::mock(Webserver::class);
        $webserver->shouldReceive('phpServingWebserver')->andReturn('nginx');
        $system = Mockery::mock(System::class);
        $system->shouldReceive('webserver')->andReturn($webserver);

        return $system;
    }

    /**
     * @param list<string> $args
     *
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function answer(array $args): array
    {
        $this->calls[] = $args;
        $words = array_values(array_filter($args, static fn (string $arg): bool => !str_starts_with($arg, '--')));

        return match ([$words[0] ?? '', $words[1] ?? '']) {
            ['config', 'get'] => $this->read($this->constants, $words[2], $args),
            ['config', 'set'] => $this->write($this->constants, $words[2], $words[3]),
            ['config', 'list'] => $this->ok((string) json_encode($this->constantRows())),
            ['option', 'get'] => $this->read($this->options, $words[2], $args),
            ['option', 'update'] => $this->write($this->options, $words[2], $this->optionValue($args, $words[3])),
            ['search-replace', $words[1] ?? ''] => $this->searchReplace($words[1], $words[2], $args),
            ['db', 'query'] => $this->query($words[2]),
            ['cache', 'flush'] => $this->ok('Success: The cache was flushed.'),
            ['core', 'is-installed'] => $this->isInstalled(),
            default => ['exit_code' => 1, 'stdout' => '', 'stderr' => 'unexpected: ' . implode(' ', $args)],
        };
    }

    /** @return list<array{name: string, value: mixed, type: string}> */
    private function constantRows(): array
    {
        $rows = [];
        foreach ($this->constants as $name => $value) {
            $rows[] = ['name' => $name, 'value' => $value, 'type' => 'constant'];
        }
        foreach ($this->variables as $name => $value) {
            $rows[] = ['name' => $name, 'value' => $value, 'type' => 'variable'];
        }

        return $rows;
    }

    /** @return array{exit_code: int, stdout: string, stderr: string} */
    private function query(string $sql): array
    {
        $this->queries[] = $sql;

        return $this->ok($this->networkTables === null ? $this->selected($sql) : $this->runOnNetworkTables($sql));
    }

    private function selected(string $sql): string
    {
        $value = match (true) {
            !str_starts_with($sql, 'SELECT') => '',
            str_contains($sql, 'blogs`') => $this->mainSiteHost,
            default => $this->networkSiteUrl,
        };

        return $value === '' ? '' : $value . "\n";
    }

    private function runOnNetworkTables(string $sql): string
    {
        if (!str_starts_with($sql, 'SELECT')) {
            $this->networkTables->exec($sql);

            return '';
        }
        $rows = $this->networkTables->query($sql)->fetchAll(\PDO::FETCH_NUM);

        return implode('', array_map(static fn (array $row): string => implode("\t", $row) . "\n", $rows));
    }

    /**
     * What `config get` or `option get` prints: the value as sent, or JSON under --format=json.
     *
     * @param array<string, string> $store
     * @param list<string> $args
     *
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function read(array $store, string $name, array $args): array
    {
        if (!isset($store[$name])) {
            return ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: '{$name}' not found."];
        }

        $value = in_array('--format=json', $args, true) ? (string) json_encode($store[$name]) : $store[$name];

        return $this->ok($value . "\n");
    }

    /**
     * @param array<string, string> $store
     *
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function write(array &$store, string $name, string $value): array
    {
        $store[$name] = $value;

        return $this->ok('Success');
    }

    /**
     * @param list<string> $args
     *
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function searchReplace(string $search, string $replacement, array $args): array
    {
        if ($search === $replacement) {
            // As WP-CLI 2.8: a warning on stderr, nothing on stdout, and exit 0.
            return ['exit_code' => 0, 'stdout' => '', 'stderr' => "Warning: Replacement value '{$replacement}' is identical to search value '{$search}'. Skipping operation."];
        }
        $delimiter = $this->flagValue($args, '--regex-delimiter=') ?? '/';
        foreach ($this->options as $name => $value) {
            $this->options[$name] = in_array('--regex', $args, true)
                ? (string) preg_replace($delimiter . $search . $delimiter, $replacement, $value)
                : str_replace($search, $replacement, $value);
        }

        return $this->ok('Success');
    }

    /**
     * What `option update` stores: the value as sent, or decoded under --format=json.
     *
     * @param list<string> $args
     */
    private function optionValue(array $args, string $value): string
    {
        return in_array('--format=json', $args, true) ? (string) json_decode($value) : $value;
    }

    /** @param list<string> $args */
    private function flagValue(array $args, string $flag): ?string
    {
        foreach ($args as $arg) {
            if (str_starts_with($arg, $flag)) {
                return substr($arg, strlen($flag));
            }
        }

        return null;
    }

    /** @return array{exit_code: int, stdout: string, stderr: string} */
    private function isInstalled(): array
    {
        $installed = $this->installedFirst === [] ? $this->installed : array_shift($this->installedFirst);
        if ($installed instanceof \RuntimeException) {
            throw $installed;
        }
        if (is_array($installed)) {
            return $installed;
        }

        return $installed ? $this->ok('') : ['exit_code' => 1, 'stdout' => '', 'stderr' => ''];
    }

    /** @return array{exit_code: int, stdout: string, stderr: string} */
    private function ok(string $stdout): array
    {
        return ['exit_code' => 0, 'stdout' => $stdout, 'stderr' => ''];
    }
}
