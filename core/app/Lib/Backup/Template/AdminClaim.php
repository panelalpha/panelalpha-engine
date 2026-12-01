<?php

namespace App\Lib\Backup\Template;

use App\System\Project\PhpHosting\WordPress\TemplateSite;

/**
 * Which user of a WordPress made from a template becomes the administrator the request names, and what it gets. Only
 * that user is touched, and a login is never renamed:
 *
 * 1. a user with the e-mail gets the password and the administrator role;
 * 2. else a user with the login gets the e-mail, the password and the role;
 * 3. else a new administrator is created under the login.
 */
final readonly class AdminClaim
{
    public const string BY_EMAIL = 'email';

    public const string BY_LOGIN = 'login';

    public const string NEW_USER = 'new';

    /** @param  ?string  $id  the existing user's ID, null for a new one */
    private function __construct(
        public string $rule,
        public ?string $id,
        public string $login,
    ) {}

    /**
     * @param  array{ID: string, user_login: string}|null  $byEmail  the user whose e-mail is the request's
     * @param  array{ID: string, user_login: string}|null  $byLogin  the user whose login is the request's
     */
    public static function decide(?array $byEmail, ?array $byLogin, WordPressAdmin $admin): self
    {
        if ($byEmail !== null) {
            return new self(self::BY_EMAIL, $byEmail['ID'], $byEmail['user_login']);
        }
        if ($byLogin !== null) {
            return new self(self::BY_LOGIN, $byLogin['ID'], $byLogin['user_login']);
        }

        return new self(self::NEW_USER, null, $admin->user);
    }

    /** @return array<string, string> what `wp user update` sets on the existing user */
    public function update(WordPressAdmin $admin): array
    {
        return [
            ...($this->rule === self::BY_LOGIN ? ['email' => $admin->email] : []),
            'password' => $admin->password,
            'role' => TemplateSite::ADMINISTRATOR,
        ];
    }
}
