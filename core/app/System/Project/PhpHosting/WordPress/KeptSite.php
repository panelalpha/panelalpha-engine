<?php

namespace App\System\Project\PhpHosting\WordPress;

/**
 * What a push target's WordPress keeps through the push: its install with its own wp-config.php,
 * the addresses it answers on, and whether search engines may index it.
 */
final class KeptSite
{
    /**
     * @param  list<string>  $sourceHosts  the hosts the pushed database answers on
     * @param  string  $domain  the target's domain when the push started
     */
    public function __construct(
        public readonly Install $install,
        public readonly string $home,
        public readonly string $siteUrl,
        public readonly string $blogPublic,
        public readonly array $sourceHosts,
        public readonly string $domain = '',
    ) {}

    public function host(): string
    {
        return (string) parse_url($this->home, PHP_URL_HOST);
    }

    /**
     * The kept addresses on the target's current domain. A domain change accepted while the push ran has already
     * rewritten the target's old database, which the push then replaced; writing back the addresses read at the start
     * would leave WordPress on a host the project no longer has. Only a host that is the old domain, or its www name,
     * follows the change: any other host the site chose is its own.
     */
    public function onDomain(string $current): self
    {
        $host = self::movedHost($this->host(), $this->domain, $current);
        if ($host === null) {
            return $this;
        }

        return new self(
            $this->install,
            SiteCopy::withHost($this->home, $host),
            self::onHost($this->siteUrl, $this->domain, $current),
            $this->blogPublic,
            $this->sourceHosts,
            $current,
        );
    }

    private static function onHost(string $url, string $old, string $current): string
    {
        $host = self::movedHost((string) parse_url($url, PHP_URL_HOST), $old, $current);

        return $host === null ? $url : SiteCopy::withHost($url, $host);
    }

    private static function movedHost(string $host, string $old, string $current): ?string
    {
        $old = strtolower($old);
        $current = strtolower($current);
        if ($old === '' || $current === '' || $old === $current) {
            return null;
        }

        return match (strtolower($host)) {
            $old => $current,
            'www.'.$old => 'www.'.$current,
            default => null,
        };
    }
}
