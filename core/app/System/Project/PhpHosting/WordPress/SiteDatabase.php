<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Lib\Project\ClassicAppType;
use App\Models\User;
use App\System\Projects;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The MySQL database a PHP hosting project's WordPress runs on: DB_NAME of the wp-config.php it loads. The panel
 * creates that database under a generated name and writes it there, so the engine has no other record of which
 * database the site needs.
 */
class SiteDatabase
{
    /**
     * Null for a container project (its site uses the deploy's application database), a project read as plain PHP,
     * one without WordPress, or a wp-config.php WP-CLI cannot read: a database is only kept from deletion when the
     * site is known to use it.
     */
    public function nameOf(User $user): ?string
    {
        return $this->constant($user, 'DB_NAME');
    }

    /**
     * The MySQL user the site connects as (DB_USER of the same wp-config.php), null in the same cases as nameOf():
     * renamed, the site answers 500 until wp-config.php names it again.
     */
    public function userOf(User $user): ?string
    {
        return $this->constant($user, 'DB_USER');
    }

    /** DB_PASSWORD of the same wp-config.php, null in the same cases as nameOf() and when it is empty. */
    public function passwordOf(User $user): ?string
    {
        return $this->constant($user, 'DB_PASSWORD');
    }

    /** Sets DB_PASSWORD of the site's wp-config.php to $password. */
    public function usePassword(User $user, string $password): void
    {
        WordPress::for($user, ClassicAppType::installPathOf($user), skipPlugins: true)
            ->config()
            ->set('DB_PASSWORD', $password);
    }

    /** Sets DB_NAME of the site's wp-config.php to $database. */
    public function pointAt(User $user, string $database): void
    {
        WordPress::for($user, ClassicAppType::installPathOf($user), skipPlugins: true)
            ->config()
            ->set('DB_NAME', $database);
    }

    private function constant(User $user, string $name): ?string
    {
        if (Projects::isDind($user) || ClassicAppType::of($user) === ClassicAppType::PHP) {
            return null;
        }

        try {
            $value = WordPress::for($user, ClassicAppType::installPathOf($user), skipPlugins: true)
                ->config()
                ->get($name)['value'];
        } catch (WordPressNotFound) {
            return null;
        } catch (Throwable $e) {
            Log::warning('Could not read '.$name.' of the WordPress of project '.$user->username.': '.$e->getMessage());

            return null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
