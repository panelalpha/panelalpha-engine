<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * One-time SSO URL `{siteurl}/?panelalpha_sso={token}` for a WordPress user, on PHP hosting or in a container, once the
 * engine must-use plugin is on the install. Does not install the panel connector and does not emit controlpanel_sso.
 */
final class Sso
{
    public function __construct(
        private WpCli $cli,
        private User $user,
        private ?EnsuresMustUsePlugin $mustUsePlugin = null,
    ) {}

    /**
     * The token has the same shape as panelalpha-app.php users:sso (DinD).
     *
     * @return array{url: string}
     */
    public function create(string $wpUser): array
    {
        $this->muPlugin()->ensure($this->cli->runsInContainer() ? '' : $this->cli->resolvePath());

        $expires = time() + 60;
        $token = (string) $expires.'_'.Str::random(64);

        $this->cli->runOrFail(
            ['user', 'meta', 'update', WpCli::positional($wpUser), 'panelalpha_sso', sha1($token)],
        );

        $siteurl = trim($this->cli->runOrFail(
            ['option', 'get', 'siteurl'],
        )['stdout']);

        if ($siteurl === '') {
            throw new Exception('WP-CLI did not return siteurl.', 500);
        }

        return [
            'url' => self::withToken($siteurl, $token),
        ];
    }

    /**
     * The token is a parameter of its own: appended as text, a siteurl with a query would take it into that query's
     * last value.
     */
    private static function withToken(string $siteurl, string $token): string
    {
        $fragment = strpos($siteurl, '#');
        $url = $fragment === false ? $siteurl : substr($siteurl, 0, $fragment);
        if (! str_contains($url, '?')) {
            $url = rtrim($url, '/').'/?';
        } elseif (! str_ends_with($url, '?') && ! str_ends_with($url, '&')) {
            $url .= '&';
        }

        return $url.'panelalpha_sso='.$token.($fragment === false ? '' : substr($siteurl, $fragment));
    }

    private function muPlugin(): EnsuresMustUsePlugin
    {
        $plugin = new MustUsePlugin($this->user);

        return $this->mustUsePlugin ??= $this->cli->runsInContainer()
            ? new ContainerMustUsePlugin($this->cli, $plugin)
            : $plugin;
    }
}
