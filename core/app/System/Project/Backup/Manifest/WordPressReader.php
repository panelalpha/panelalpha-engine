<?php

namespace App\System\Project\Backup\Manifest;

use App\Lib\Project\ClassicAppType;
use App\Models\User;
use App\System\Project\PhpHosting\WordPress\InstallAnswer;
use App\System\Project\PhpHosting\WordPress\InstallState;
use App\System\Project\PhpHosting\WordPress\WordPress;
use App\System\Project\PhpHosting\WordPress\WordPressNotFound;
use App\System\Projects;

/** What the manifest reads of a project's WordPress, through WP-CLI without its plugins and themes. */
class WordPressReader
{
    private const string WOOCOMMERCE = 'woocommerce';

    /** A container's database may still be starting when the stack was started again for the upload. */
    private const int CONTAINER_ATTEMPTS = 24;

    private const int CONTAINER_RETRY_SECONDS = 5;

    public function option(User $user, string $option): string
    {
        return $this->wordPress($user)->options()->get($option)['value'];
    }

    /** False at once for one that was never installed; a container's is asked again while it does not answer, then throws. */
    public function isInstalled(User $user): bool
    {
        $attempts = Projects::isDind($user) ? self::CONTAINER_ATTEMPTS : 1;
        for ($attempt = 1; ; $attempt++) {
            $answer = $this->installAnswer($user);
            if ($answer->state !== InstallState::NotAnswering) {
                return $answer->isInstalled();
            }
            if ($attempt >= $attempts) {
                throw new \RuntimeException(self::neverAnswered($answer));
            }
            $this->pause();
        }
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

    protected function installAnswer(User $user): InstallAnswer
    {
        return InstallAnswer::from($this->wordPress($user)->cli());
    }

    protected function pause(): void
    {
        sleep(self::CONTAINER_RETRY_SECONDS);
    }

    private static function neverAnswered(InstallAnswer $answer): string
    {
        $said = $answer->said === '' ? '' : ': '.$answer->said;

        return 'WordPress did not answer whether it is installed'.$said;
    }
}
