<?php

namespace App\Lib\Backup\Template;

use Illuminate\Support\Facades\Crypt;

/** The administrator a request names for a WordPress made from a template. The password is never stored or shown. */
final readonly class WordPressAdmin
{
    public function __construct(
        public string $user,
        public string $email,
        public string $password,
    ) {}

    /** @param  array<string, mixed>  $fields  `admin_user`, `admin_email` and `admin_password` */
    public static function of(array $fields): self
    {
        return new self(
            trim((string) ($fields['admin_user'] ?? '')),
            trim((string) ($fields['admin_email'] ?? '')),
            (string) ($fields['admin_password'] ?? ''),
        );
    }

    /** @return array{admin_user: string, admin_email: string, admin_password: string} the fields a queued job carries, the password sealed with APP_KEY */
    public function sealed(): array
    {
        return ['admin_user' => $this->user, 'admin_email' => $this->email, 'admin_password' => Crypt::encryptString($this->password)];
    }

    /** @param  array<string, mixed>|null  $sealed  what {@see sealed()} gave */
    public static function unsealed(?array $sealed): ?self
    {
        if ($sealed === null) {
            return null;
        }

        return self::of([...$sealed, 'admin_password' => Crypt::decryptString((string) ($sealed['admin_password'] ?? ''))]);
    }
}
