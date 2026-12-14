<?php

namespace App\System\Project\PhpHosting\WordPress;

/**
 * Moves a classic multisite's main site, every network and site on its host and every subdomain site under it in the
 * tables WordPress finds them by, or a copy redirects to the source or answers "site not found". `wp db query` edits them without booting WordPress on any host.
 */
final class MultisiteMainSite
{
    public const DOMAIN_CONSTANT = 'DOMAIN_CURRENT_SITE';

    private function __construct(
        private string $tablePrefix,
        private int $networkId,
        private int $mainSiteId,
        private ?string $domain,
    ) {}

    /**
     * The multisite wp-config.php describes, or null for a single site.
     *
     * @param  list<array<string, mixed>>  $configRows  Config::list('all')
     */
    public static function fromConfig(array $configRows): ?self
    {
        $values = self::valuesByName($configRows);
        if (! filter_var($values['MULTISITE'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        return new self(
            self::tablePrefix($values['table_prefix'] ?? 'wp_'),
            self::id($values['SITE_ID_CURRENT_SITE'] ?? 1),
            self::id($values['BLOG_ID_CURRENT_SITE'] ?? 1),
            is_string($values[self::DOMAIN_CONSTANT] ?? null) ? $values[self::DOMAIN_CONSTANT] : null,
        );
    }

    /** The host DOMAIN_CURRENT_SITE names, when wp-config.php defines it. */
    public function domain(): ?string
    {
        return $this->domain;
    }

    /**
     * The network tables first, then DOMAIN_CURRENT_SITE (a bare host, no scheme),
     * so the next WP-CLI run boots on the new host with tables that agree with it.
     *
     * @return array<string, string> {@see pointTablesAt()}
     */
    public function pointAt(WordPress $wordPress, string $host): array
    {
        $subsites = $this->pointTablesAt($wordPress->cli(), $host);
        if ($this->domain !== null) {
            $wordPress->config()->set(self::DOMAIN_CONSTANT, $host);
        }

        return $subsites;
    }

    /**
     * The main site's host, every row on it and every subdomain site under it, in the network tables; the siteurl row
     * keeps its scheme and path.
     *
     * @return array<string, string> subdomain site host before => after, for the addresses in the sites' own tables
     */
    public function pointTablesAt(WpCli $cli, string $host): array
    {
        $mainSiteHost = $this->mainSiteHost($cli);
        $subsites = $this->subsiteMoves($cli, $mainSiteHost, $host);
        $onMainSiteHost = $mainSiteHost === '' ? '' : ' OR domain = '.self::quoted($mainSiteHost);
        $statements = [
            sprintf('UPDATE `%s` SET domain = %s WHERE id = %d%s', $this->table('site'), self::quoted($host), $this->networkId, $onMainSiteHost),
            sprintf('UPDATE `%s` SET domain = %s WHERE blog_id = %d%s', $this->table('blogs'), self::quoted($host), $this->mainSiteId, $onMainSiteHost),
            ...$this->subsiteUpdates($subsites),
            ...$this->siteUrlUpdate($cli, $host),
        ];
        $cli->runOrFail(['db', 'query', implode('; ', $statements).';']);

        return $subsites;
    }

    private function mainSiteHost(WpCli $cli): string
    {
        return $this->firstValue($cli, sprintf(
            'SELECT domain FROM `%s` WHERE blog_id = %d',
            $this->table('blogs'),
            $this->mainSiteId,
        ));
    }

    /**
     * WordPress names a subdomain site `<slug>.<network host without www.>`, so each such site gets the same name
     * under the new host. A site on another host (a mapped domain) is its own.
     *
     * @return array<string, string> host before => after
     */
    private function subsiteMoves(WpCli $cli, string $mainSiteHost, string $host): array
    {
        $oldBase = self::withoutWww($mainSiteHost);
        $newBase = self::withoutWww($host);
        if ($oldBase === '' || $newBase === '' || strcasecmp($oldBase, $newBase) === 0) {
            return [];
        }

        $suffix = '.'.strtolower($oldBase);
        $result = $cli->runOrFail(['db', 'query', sprintf(
            "SELECT DISTINCT domain FROM `%s` WHERE domain LIKE %s ESCAPE '!'",
            $this->table('blogs'),
            self::quoted('%'.strtr($suffix, ['!' => '!!', '%' => '!%', '_' => '!_'])),
        ), '--skip-column-names']);

        $moves = [];
        foreach (explode("\n", trim($result['stdout'])) as $line) {
            $domain = trim($line);
            $lower = strtolower($domain);
            if ($lower === strtolower($mainSiteHost) || ! str_ends_with($lower, $suffix) || strlen($lower) === strlen($suffix)) {
                continue;
            }
            $moves[$domain] = substr($domain, 0, -strlen($suffix)).'.'.$newBase;
        }

        return $moves;
    }

    /**
     * @param  array<string, string>  $subsites
     * @return list<string>
     */
    private function subsiteUpdates(array $subsites): array
    {
        $statements = [];
        foreach ($subsites as $from => $to) {
            $statements[] = sprintf('UPDATE `%s` SET domain = %s WHERE domain = %s', $this->table('blogs'), self::quoted($to), self::quoted($from));
        }

        return $statements;
    }

    private static function withoutWww(string $host): string
    {
        return (string) preg_replace('/^www\./i', '', $host);
    }

    /** @return list<string> */
    private function siteUrlUpdate(WpCli $cli, string $host): array
    {
        $siteUrl = $this->networkSiteUrl($cli);
        if ($siteUrl === '') {
            return [];
        }

        return [sprintf(
            "UPDATE `%s` SET meta_value = %s WHERE site_id = %d AND meta_key = 'siteurl'",
            $this->table('sitemeta'),
            self::quoted(SiteCopy::withHost($siteUrl, $host)),
            $this->networkId,
        )];
    }

    private function networkSiteUrl(WpCli $cli): string
    {
        return $this->firstValue($cli, sprintf(
            "SELECT meta_value FROM `%s` WHERE site_id = %d AND meta_key = 'siteurl'",
            $this->table('sitemeta'),
            $this->networkId,
        ));
    }

    private function firstValue(WpCli $cli, string $select): string
    {
        $result = $cli->runOrFail(['db', 'query', $select, '--skip-column-names']);

        return trim(explode("\n", trim($result['stdout']))[0]);
    }

    private function table(string $name): string
    {
        return $this->tablePrefix.$name;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private static function valuesByName(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            $name = $row['name'] ?? $row['key'] ?? null;
            if (is_string($name)) {
                $values[$name] = $row['value'] ?? null;
            }
        }

        return $values;
    }

    private static function tablePrefix(mixed $prefix): string
    {
        if (! is_string($prefix) || preg_match('/^[A-Za-z0-9_]+$/', $prefix) !== 1) {
            throw new Exception('The multisite table prefix in wp-config.php is not letters, digits and underscores.');
        }

        return $prefix;
    }

    private static function id(mixed $id): int
    {
        $value = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false) {
            throw new Exception('The multisite network or main site ID in wp-config.php is not a positive number.');
        }

        return $value;
    }

    private static function quoted(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "''"], $value)."'";
    }
}
