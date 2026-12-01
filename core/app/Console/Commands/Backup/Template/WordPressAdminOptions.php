<?php

namespace App\Console\Commands\Backup\Template;

use App\Lib\Backup\Template\Template;
use App\Lib\Backup\Template\WordPressAdmin;
use Illuminate\Validation\ValidationException;

/** The administrator a template command names for a WordPress with --admin-user and --admin-email. */
trait WordPressAdminOptions
{
    /**
     * A WordPress template needs its administrator; the password is asked for, never taken as an option.
     *
     * @throws ValidationException when a WordPress template is given no administrator
     */
    private function admin(Template $template): ?WordPressAdmin
    {
        if (! $template->manifest->isWordPress()) {
            return null;
        }
        $user = trim((string) $this->option('admin-user'));
        $email = trim((string) $this->option('admin-email'));
        if ($user === '' || $email === '') {
            throw ValidationException::withMessages(['admin-user' => ["Template '{$template->name()}' is a WordPress: pass --admin-user and --admin-email."]]);
        }

        return new WordPressAdmin($user, $email, (string) $this->secret('The administrator\'s password (at least 8 characters)'));
    }
}
