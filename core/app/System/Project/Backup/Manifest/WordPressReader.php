<?php

namespace App\System\Project\Backup\Manifest;

use App\Lib\Project\ClassicAppType;
use App\Models\User;
use App\System\Project\PhpHosting\WordPress\WordPress;
use App\System\Project\PhpHosting\WordPress\WordPressNotFound;

/** What the manifest reads of a project's WordPress, through WP-CLI without its plugins and themes. */
class WordPressReader
{
    private const string WOOCOMMERCE = 'woocommerce';

    /** A container's database may still be starting when the stack was started again for the upload. */
    private const int CONTAINER_ATTEMPTS = 24;

    private const int CONTAINER_RETRY_SECONDS = 5;

    public function option(User $user, string $option): string
    {
        return $this->attempts($user, fn (): string => $this->wordPress($user)->options()->get($option)['value']);
    }

    /** The core version read from wp-includes/version.php, which needs no database; null when the project has no WordPress. */
    public function version(User $user): ?string
    {
        try {
            $result = $this->wordPress($user)->cli()->run(['core', 'version']);
        } catch (WordPressNotFound) {
            return null;
        }
        $version = trim($result['stdout']);

        return $result['exit_code'] === 0 && $version !== '' ? $version : null;
    }

    /** The installed WooCommerce's version, null when it is not installed. */
    public function woocommerceVersion(User $user): ?string
    {
        $result = $this->wordPress($user)->cli()->run(['plugin', 'get', self::WOOCOMMERCE, '--field=version']);
        $version = trim($result['stdout']);

        return $result['exit_code'] === 0 && $version !== '' ? $version : null;
    }

    protected function wordPress(User $user): WordPress
    {
        return WordPress::for($user, ClassicAppType::installPathOf($user), skipPlugins: true);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private function attempts(User $user, callable $read): mixed
    {
        $attempts = $user->project()->runsInDind() ? self::CONTAINER_ATTEMPTS : 1;
        for ($attempt = 1; ; $attempt++) {
            try {
                return $read();
            } catch (\RuntimeException $e) {
                if ($attempt >= $attempts || $e instanceof WordPressNotFound) {
                    throw $e;
                }
                sleep(self::CONTAINER_RETRY_SECONDS);
            }
        }
    }
}
