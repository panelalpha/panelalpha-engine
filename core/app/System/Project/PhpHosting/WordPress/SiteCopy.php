<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Models\User;
use App\System\Services\Mysql\DatabaseCopyResult;

/**
 * A classic WordPress moved by staging, copy or push, which would otherwise keep the source's database, domain and
 * wp-config.php. Every step reads wp-config.php or runs without plugins and themes, so a broken plugin cannot stop it.
 */
final class SiteCopy
{
    private const URL_CONSTANTS = ['WP_HOME', 'WP_SITEURL'];

    /** @var \Closure(User, string|null): WordPress */
    private \Closure $wordPress;

    /** @param (callable(User, string|null): WordPress)|null $wordPress builds WordPress at the install directory given */
    public function __construct(?callable $wordPress = null)
    {
        $this->wordPress = \Closure::fromCallable(
            $wordPress ?? static fn (User $user, ?string $path): WordPress => WordPress::for($user, $path, skipPlugins: true),
        );
    }

    /**
     * After a staging or copy: the copy's wp-config.php uses the database copied for it, and the site answers as the
     * copy's domain. Without an install given, WordPress is read where the project's own record says.
     */
    public function pointCopyAtItself(User $copy, ?DatabaseCopyResult $databases, ?Install $install = null): void
    {
        $wordPress = ($this->wordPress)($copy, $install?->dir);
        if ($databases === null) {
            throw new Exception('A WordPress copy needs its own databases; without them it would use the source\'s.');
        }

        $this->useCopiedDatabase($wordPress->config(), $databases);
        if (self::wasNeverInstalled($wordPress)) {
            $this->answerAs($wordPress, [], (string) $copy->domain);

            return;
        }
        $this->answerAs($wordPress, $this->hosts($wordPress), (string) $copy->domain);
        $wordPress->cache()->flush();
    }

    /** Asked once wp-config.php uses the copied database: one without the tables names no host and has no cache to flush. */
    private static function wasNeverInstalled(WordPress $wordPress): bool
    {
        return InstallAnswer::from($wordPress->cli())->state === InstallState::NotInstalled;
    }

    /**
     * Before a push: what the target's install keeps. An address on a host of the source is not the target's own (an
     * earlier push stopped before it rewrote it), so it is kept on the target's domain instead.
     */
    public function beforePush(User $source, User $target, Install $targetInstall, Install $sourceInstall): KeptSite
    {
        $options = ($this->wordPress)($target, $targetInstall->dir)->options();
        $sourceHosts = $this->hosts(($this->wordPress)($source, $sourceInstall->dir));
        $domain = (string) $target->domain;

        return new KeptSite(
            $targetInstall,
            self::offSourceHosts($options->get('home')['value'], $sourceHosts, $domain),
            self::offSourceHosts($options->get('siteurl')['value'], $sourceHosts, $domain),
            $options->get('blog_public')['value'],
            $sourceHosts,
            $domain,
        );
    }

    /** @param list<string> $sourceHosts */
    private static function offSourceHosts(string $url, array $sourceHosts, string $domain): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($domain === '' || $host === '' || $host === strtolower($domain)
            || ! in_array($host, array_map('strtolower', $sourceHosts), true)) {
            return $url;
        }

        return self::withHost($url, $domain);
    }

    /**
     * A whole-database push replaces the target's tables with the source's, under the source's table prefix, while the
     * target keeps its own wp-config.php: with another $table_prefix its WordPress would not find the pushed tables.
     *
     * @return string|null why the push is refused, or null when both use the same prefix
     */
    public function tablePrefixMismatch(User $source, User $target, Install $sourceInstall, Install $targetInstall): ?string
    {
        $from = self::tablePrefix(($this->wordPress)($source, $sourceInstall->dir));
        $to = self::tablePrefix(($this->wordPress)($target, $targetInstall->dir));
        if ($from === $to) {
            return null;
        }

        return "WordPress in '{$source->username}' uses the table prefix '{$from}' and WordPress in '{$target->username}' "
            ."uses '{$to}', so '{$target->username}' would not use the pushed tables. Give both the same \$table_prefix, "
            .'or push selected tables.';
    }

    private static function tablePrefix(WordPress $wordPress): string
    {
        foreach ($wordPress->config()->list('variable') as $row) {
            if (($row['name'] ?? $row['key'] ?? null) === 'table_prefix' && is_string($row['value'] ?? null)) {
                return $row['value'];
            }
        }

        return 'wp_';
    }

    /**
     * After a pushed database the target answers on its own addresses again, on the domain it has now (the target as
     * read after the copy). A multisite cannot boot until its own host and the pushed network tables agree, so those
     * are rewritten first; a push of some tables rewrites only those.
     *
     * @param  list<array{database: string, name: string}>|null  $tables
     */
    public function afterPushedDatabase(User $target, KeptSite $kept, ?array $tables = null): void
    {
        $kept = $kept->onDomain((string) $target->domain);
        $wordPress = ($this->wordPress)($target, $kept->install->dir);
        $subsites = $this->pointMultisiteTablesAtTarget($wordPress, $kept);
        $rewrite = HostRewrite::ofPushedTables($wordPress, $tables);
        $rewrite->run($kept->sourceHosts, $kept->host());
        $rewrite->move($subsites);
        $options = $wordPress->options();
        $options->set('home', $kept->home);
        $options->set('siteurl', $kept->siteUrl);
        $options->set('blog_public', $kept->blogPublic);
        $wordPress->cache()->flush();
    }

    private function useCopiedDatabase(Config $config, DatabaseCopyResult $databases): void
    {
        $name = (string) $config->get('DB_NAME')['value'];
        $user = (string) $config->get('DB_USER')['value'];
        $copiedName = $databases->databases[$name] ?? null;
        $copiedUser = $databases->users[$user] ?? null;
        $password = $copiedUser === null ? null : ($databases->passwords[$copiedUser] ?? null);
        if ($copiedName === null || $copiedUser === null || $password === null) {
            throw new Exception(
                "WordPress uses database '{$name}' as '{$user}', which the project does not own, so the copy "
                .'would keep using it.'
            );
        }

        $config->set('DB_NAME', $copiedName);
        $config->set('DB_USER', $copiedUser);
        $config->set('DB_PASSWORD', $password);
    }

    /** @return array<string, string> the subdomain sites moved, host before => after */
    private function pointMultisiteTablesAtTarget(WordPress $wordPress, KeptSite $kept): array
    {
        $multisite = MultisiteMainSite::fromConfig($wordPress->config()->list('all'));

        return $multisite?->pointTablesAt($wordPress->cli(), $multisite->domain() ?? $kept->host()) ?? [];
    }

    /**
     * The search-replace boots WordPress, which on a multisite finds its main site by DOMAIN_CURRENT_SITE in the network
     * tables, so it runs while both still name the source's host; they follow, then the subdomain sites' own addresses
     * (WordPress now boots on the new host), then the URL constants.
     *
     * @param  list<string>  $hosts
     */
    private function answerAs(WordPress $wordPress, array $hosts, string $domain): void
    {
        $rewrite = new HostRewrite($wordPress);
        $rewrite->run($hosts, $domain);
        $config = $wordPress->config()->list('all');
        $rewrite->move(MultisiteMainSite::fromConfig($config)?->pointAt($wordPress, $domain) ?? []);
        foreach ($this->urlConstants($config) as $name => $url) {
            $wordPress->config()->set($name, self::withHost($url, $domain));
        }
    }

    /**
     * The hosts WordPress answers on, from home and siteurl (or the WP_HOME
     * and WP_SITEURL constants that override them).
     *
     * @return list<string>
     */
    private function hosts(WordPress $wordPress): array
    {
        $hosts = [];
        foreach (['home', 'siteurl'] as $option) {
            $host = (string) parse_url($wordPress->options()->get($option)['value'], PHP_URL_HOST);
            if ($host !== '') {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    /**
     * @param  list<array<string, mixed>>  $configRows
     * @return array<string, string> constant => URL, for the URL constants wp-config.php defines
     */
    private function urlConstants(array $configRows): array
    {
        $defined = [];
        foreach ($configRows as $row) {
            $name = $row['name'] ?? $row['key'] ?? null;
            if (in_array($name, self::URL_CONSTANTS, true) && is_string($row['value'] ?? null)) {
                $defined[$name] = $row['value'];
            }
        }

        return $defined;
    }

    public static function withHost(string $url, string $host): string
    {
        return (string) preg_replace('~^([a-z][a-z0-9+.-]*://)[^/:?#]+~i', '${1}'.$host, $url);
    }
}
