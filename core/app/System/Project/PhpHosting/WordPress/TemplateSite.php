<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Lib\Backup\Template\AdminClaim;
use App\Lib\Backup\Template\WordPressAdmin;

/**
 * A WordPress made from a template: keys and salts of its own, so no cookie the template's site signed is valid here, and
 * the administrator the request named, picked by {@see AdminClaim}.
 */
final class TemplateSite
{
    public const array SALTS = [
        'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY',
        'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT',
    ];

    public const string ADMINISTRATOR = 'administrator';

    private const string FIELDS = 'ID,user_login,user_email';

    public function __construct(private WordPress $wordPress) {}

    /** Written into wp-config.php, as WordPress's own installer writes them. */
    public function renewSalts(): void
    {
        $config = $this->wordPress->config();
        foreach (self::SALTS as $name) {
            $config->set($name, self::salt());
        }
    }

    /** @return string the login that now holds the administrator role with the request's password */
    public function claimAdmin(WordPressAdmin $admin): string
    {
        $claim = AdminClaim::decide($this->userWith('user_email', $admin->email), $this->userWith('user_login', $admin->user), $admin);
        $users = $this->wordPress->users();
        if ($claim->id !== null) {
            $users->update($claim->id, $claim->update($admin));

            return $claim->login;
        }

        return $users->create([
            'login' => $admin->user,
            'email' => $admin->email,
            'password' => $admin->password,
            'role' => self::ADMINISTRATOR,
        ])['user'];
    }

    /** 64 characters from WordPress's own salt alphabet, without the quotes and backslash a wp-config.php line escapes. */
    public static function salt(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#%^&*()-_[]{}<>~+=,.;:/?|';
        $salt = '';
        for ($i = 0; $i < 64; $i++) {
            $salt .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $salt;
    }

    /**
     * The user whose $column is $value, compared as WordPress compares it, without case; the lowest ID when several match.
     *
     * @return array{ID: string, user_login: string, user_email: string}|null
     */
    private function userWith(string $column, string $value): ?array
    {
        $result = $this->wordPress->cli()->runOrFail([
            'user', 'list', '--search='.$value, '--search-columns='.$column, '--fields='.self::FIELDS, '--orderby=ID', '--order=ASC', '--format=json',
        ]);
        foreach (JsonOutput::decodeList($result['stdout']) as $row) {
            if (strcasecmp((string) ($row[$column] ?? ''), $value) === 0) {
                return ['ID' => (string) $row['ID'], 'user_login' => (string) $row['user_login'], 'user_email' => (string) $row['user_email']];
            }
        }

        return null;
    }
}
