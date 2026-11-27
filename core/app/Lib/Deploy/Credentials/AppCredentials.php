<?php

namespace App\Lib\Deploy\Credentials;

/**
 * The values behind a {@see CredentialSpec}: generated once, kept encrypted on the project, rewritten into
 * the account on every deploy. Stored as `{fields: {NAME: {kind, value}}, login_path, created_at}`; a spec with a
 * `database_volume` adds it, its `password_reset`, and `seeded` once a deploy has decided whether the app's
 * database was created with these values.
 */
final class AppCredentials
{
    /** Relative to the account home: outside ~/project, which every deploy wipes. */
    public const ENV_FILE = '.panelalpha/app-credentials.env';

    /**
     * Beside {@see ENV_FILE} while the app's database was created with the passwords in it, so a copy of the home or
     * a lost record keeps knowing it ({@see vouchedFor()}).
     */
    public const SEEDED_MARKER = '.panelalpha/app-credentials.seeded';

    public const PASSWORD_LENGTH = 24;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    private const SYMBOLS = '-_!';

    /** Shorter secrets are not masked in logs: they would garble every line. */
    public const MIN_MASKED_LENGTH = 4;

    /**
     * The stored credentials after this deploy: stored values kept, new fields adopted or generated,
     * the project's env_vars winning, undeclared fields dropped.
     *
     * @param  ?array<string, mixed>  $stored
     * @param  array<string, string>  $envVars
     * @param  \Closure(string): ?array<string, string>  $readAdopt  the dotenv at a home-relative path, or null
     * @return array{stored: ?array<string, mixed>, generated: list<string>, adopted: list<string>, overridden: list<string>}
     */
    public static function reconcile(
        ?CredentialSpec $spec,
        ?array $stored,
        array $envVars,
        \Closure $readAdopt,
        ?string $now = null,
        ?string $publicHost = null,
        ?string $projectEmail = null
    ): array {
        $result = ['stored' => null, 'generated' => [], 'adopted' => [], 'overridden' => []];
        if ($spec === null) {
            return $result;
        }

        $fields = self::reconciledFields($spec, $stored, $envVars, $readAdopt, $publicHost, $projectEmail, $result);

        $result['stored'] = [
            'fields' => $fields,
            'login_path' => $spec->loginPath,
            'created_at' => is_string($stored['created_at'] ?? null) ? $stored['created_at'] : ($now ?? date('c')),
        ];
        if ($spec->writtenByApp !== null) {
            $result['stored']['written_by_app'] = $spec->writtenByApp;
        }
        if ($spec->databaseVolume !== null) {
            $result['stored'] += self::seedState($spec, $stored, $fields);
        }

        return $result;
    }

    /**
     * A decision stands while the password stays the same; one that changes after it was decided is not the one the
     * existing database holds.
     *
     * @param  ?array<string, mixed>  $stored
     * @param  array<string, array{kind: string, value: string}>  $fields
     * @return array<string, mixed>
     */
    private static function seedState(CredentialSpec $spec, ?array $stored, array $fields): array
    {
        $state = array_filter(
            ['database_volume' => $spec->databaseVolume, 'password_reset' => $spec->passwordReset],
            static fn (?string $value): bool => $value !== null
        );
        $seeded = $stored['seeded'] ?? null;
        if (is_bool($seeded)) {
            $state['seeded'] = $seeded && ! self::passwordChanged(self::fields($stored), $fields);
        }

        return $state;
    }

    /**
     * @param  array<string, array{kind: string, value: string}>  $before
     * @param  array<string, array{kind: string, value: string}>  $after
     */
    private static function passwordChanged(array $before, array $after): bool
    {
        foreach ($after as $name => $field) {
            if ($field['kind'] === CredentialSpec::KIND_PASSWORD && ($before[$name]['value'] ?? null) !== $field['value']) {
                return true;
            }
        }

        return false;
    }

    /**
     * The volume whose creation still has to be compared with the stored login; null when nothing waits for it.
     *
     * @param  ?array<string, mixed>  $stored
     */
    public static function undecidedDatabaseVolume(?array $stored): ?string
    {
        $volume = $stored['database_volume'] ?? null;

        return is_string($volume) && $volume !== '' && ! is_bool($stored['seeded'] ?? null) ? $volume : null;
    }

    /**
     * The app took the stored password when it created its database after the login was first stored: a database
     * that is older was set up with whatever password it had then.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public static function decideSeeded(array $stored, string $databaseCreatedAt): array
    {
        $loginStored = strtotime(is_string($stored['created_at'] ?? null) ? $stored['created_at'] : '');
        $databaseCreated = strtotime($databaseCreatedAt);
        $stored['seeded'] = $loginStored !== false && $databaseCreated !== false && $databaseCreated >= $loginStored;

        return $stored;
    }

    /**
     * A copy's data was not created by the copy: it knows the login was seeded only when the project it copies did.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public static function copied(array $stored): array
    {
        $stored['seeded'] = ($stored['seeded'] ?? null) === true;

        return $stored;
    }

    /**
     * An undecided login is seeded when the account's {@see SEEDED_MARKER} stands beside an env file holding the
     * same passwords: the home was copied, or the record lost, after a deploy saw the database created with them.
     *
     * @param  array<string, mixed>  $stored
     * @param  ?array<string, string>  $markedEnvFile  {@see ENV_FILE} as the marker found it; null without a marker
     * @return array<string, mixed>
     */
    public static function vouchedFor(array $stored, ?array $markedEnvFile): array
    {
        if ($markedEnvFile === null || self::undecidedDatabaseVolume($stored) === null) {
            return $stored;
        }
        foreach (self::fields($stored) as $name => $field) {
            if ($field['kind'] === CredentialSpec::KIND_PASSWORD && ($markedEnvFile[$name] ?? null) !== $field['value']) {
                return $stored;
            }
        }
        $stored['seeded'] = true;

        return $stored;
    }

    /** @param  ?array<string, mixed>  $stored */
    public static function seeded(?array $stored): bool
    {
        return ($stored['seeded'] ?? null) === true;
    }

    /**
     * @param  ?array<string, mixed>  $stored
     * @param  array<string, string>  $envVars
     * @param  array{stored: ?array<string, mixed>, generated: list<string>, adopted: list<string>, overridden: list<string>}  $result
     * @return array<string, array{kind: string, value: string}>
     */
    private static function reconciledFields(
        CredentialSpec $spec,
        ?array $stored,
        array $envVars,
        \Closure $readAdopt,
        ?string $publicHost,
        ?string $projectEmail,
        array &$result
    ): array {
        $previous = is_array($stored['fields'] ?? null) ? $stored['fields'] : [];
        $adoptable = null;
        $fields = [];
        foreach ($spec->fields as $name => $field) {
            $kind = $field['kind'];
            $kept = $previous[$name] ?? null;
            $override = (string) ($envVars[$name] ?? '');
            if ($override !== '' && self::deliverable($override)) {
                $value = $override;
                $result['overridden'][] = $name;
            } elseif (self::keeps($kept, $kind)) {
                $value = $kept['value'];
            } else {
                $adoptable ??= self::adoptable($spec, $readAdopt);
                [$value, $origin] = self::newValue($name, $field, $adoptable, $publicHost, $projectEmail);
                $result[$origin][] = $name;
            }
            $fields[$name] = ['kind' => $kind, 'value' => $value];
        }

        return $fields;
    }

    private static function keeps(mixed $kept, string $kind): bool
    {
        return is_array($kept) && ($kept['kind'] ?? null) === $kind
            && is_string($kept['value'] ?? null) && self::deliverable($kept['value']);
    }

    /**
     * After the app started: the stored fields its `written_by_app` file sets, with the file's values. A field the
     * project's env_vars set keeps that value; one the file leaves out or cannot be delivered keeps the stored one.
     *
     * @param  ?array<string, mixed>  $stored
     * @param  array<string, string>  $envVars
     * @param  \Closure(string): ?array<string, string>  $read  a dotenv file relative to the account home; null when missing
     * @return array{stored: ?array<string, mixed>, adopted: list<string>, missing: bool}
     */
    public static function adoptWrittenByApp(?array $stored, array $envVars, \Closure $read): array
    {
        $path = is_string($stored['written_by_app'] ?? null) ? $stored['written_by_app'] : null;
        if ($stored === null || $path === null) {
            return ['stored' => $stored, 'adopted' => [], 'missing' => false];
        }
        $written = $read($path);
        if ($written === null) {
            return ['stored' => $stored, 'adopted' => [], 'missing' => true];
        }

        $adopted = [];
        foreach (self::fields($stored) as $name => $field) {
            $value = (string) ($written[$name] ?? '');
            if ($value === '' || ! self::deliverable($value) || (string) ($envVars[$name] ?? '') !== '') {
                continue;
            }
            if ($value !== $field['value']) {
                $stored['fields'][$name] = ['kind' => $field['kind'], 'value' => $value];
                $adopted[] = $name;
            }
        }

        return ['stored' => $stored, 'adopted' => $adopted, 'missing' => false];
    }

    /**
     * A first-stored field may already be seeded: in the file the engine wrote ({@see ENV_FILE}, read first,
     * so a lost record survives) or in the recipe's own older one.
     *
     * @return array<string, string>
     */
    private static function adoptable(CredentialSpec $spec, \Closure $readAdopt): array
    {
        return ($readAdopt(self::ENV_FILE) ?? [])
            + ($spec->adoptFrom === null ? [] : ($readAdopt($spec->adoptFrom) ?? []));
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, string>  $adoptable
     * @return array{0: string, 1: 'adopted'|'generated'}
     */
    private static function newValue(string $name, array $field, array $adoptable, ?string $publicHost, ?string $projectEmail): array
    {
        $kind = $field['kind'];
        $found = (string) ($adoptable[$name] ?? '');
        if ($found !== '' && self::deliverable($found)) {
            return [$found, 'adopted'];
        }

        $value = $kind === CredentialSpec::KIND_PASSWORD
            ? self::generatePassword($field['symbol'])
            : self::filled($field['value'] ?? CredentialSpec::DEFAULTS[$kind], $publicHost, $projectEmail);

        return [$value, 'generated'];
    }

    /**
     * A declared value with its placeholders filled; stored, so filled only once.
     * An address the env file cannot carry (a quote is legal in an email) falls back too.
     */
    private static function filled(string $value, ?string $publicHost, ?string $projectEmail): string
    {
        $email = $projectEmail !== null && $projectEmail !== '' && self::deliverable($projectEmail)
            ? $projectEmail
            : 'admin-{random}@{host}';
        $value = str_replace('{email}', $email, $value);

        return str_replace(
            ['{random}', '{host}'],
            [bin2hex(random_bytes(4)), ($publicHost !== null && $publicHost !== '') ? strtolower($publicHost) : 'example.com'],
            $value
        );
    }

    /**
     * 24 characters of [A-Za-z0-9] with an upper, a lower and a digit; `$symbol`
     * adds one of -_! anywhere but first, where a CLI would read it as an option.
     */
    public static function generatePassword(bool $symbol = false): string
    {
        do {
            $password = '';
            for ($i = 0; $i < self::PASSWORD_LENGTH; $i++) {
                $password .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (preg_match('/[A-Z]/', $password) !== 1
            || preg_match('/[a-z]/', $password) !== 1
            || preg_match('/[0-9]/', $password) !== 1);

        if ($symbol) {
            $at = random_int(1, self::PASSWORD_LENGTH);
            $password = substr($password, 0, $at).self::SYMBOLS[random_int(0, strlen(self::SYMBOLS) - 1)].substr($password, $at);
        }

        return $password;
    }

    /**
     * Single-quoted: literal to Compose's env_file reader and to `. file` in sh,
     * which is why a value with a quote or a newline is never delivered.
     *
     * @param  array<string, mixed>  $stored
     */
    public static function envFile(array $stored): string
    {
        $lines = ['# Written by the engine on every deploy; the project\'s app credentials list the same values.'];
        foreach (self::fields($stored) as $name => $field) {
            $lines[] = $name."='".$field['value']."'";
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * The values a log must never show: the passwords. A username is public by nature.
     *
     * @param  ?array<string, mixed>  $stored
     * @return list<string>
     */
    public static function secretValues(?array $stored): array
    {
        $values = [];
        foreach (self::fields($stored) as $field) {
            if ($field['kind'] === CredentialSpec::KIND_PASSWORD && strlen($field['value']) >= self::MIN_MASKED_LENGTH) {
                $values[] = $field['value'];
            }
        }

        return $values;
    }

    /**
     * What GET /projects/{username} says: that credentials exist and where to get them. Never a value.
     *
     * @param  ?array<string, mixed>  $stored
     * @return array{available: bool, fields: list<array{name: string, kind: string}>, login_url: ?string, endpoint: string}
     */
    public static function pointer(?array $stored, ?string $publicUrl, string $username): array
    {
        $fields = [];
        foreach (self::fields($stored) as $name => $field) {
            $fields[] = ['name' => $name, 'kind' => $field['kind']];
        }

        return [
            'available' => $fields !== [],
            'fields' => $fields,
            'login_url' => $fields === [] ? null : self::loginUrl($publicUrl, $stored['login_path'] ?? null),
            'endpoint' => '/api/projects/'.$username.'/app-credentials',
        ];
    }

    /**
     * What GET /projects/{username}/app-credentials returns. A password the app may not have taken
     * ({@see passwordUnconfirmed()}) is left out, and `note` says what to use instead.
     *
     * @param  ?array<string, mixed>  $stored
     * @param  ?CredentialSpec  $declared  the recipe's spec, for a record stored before it named its database volume
     * @return array{available: bool, login_url: ?string, created_at: ?string, fields: list<array{name: string, kind: string, value: string}>, note: ?string}
     */
    public static function reveal(?array $stored, ?string $publicUrl, ?CredentialSpec $declared = null): array
    {
        $unconfirmed = self::passwordUnconfirmed($stored, $declared);
        $fields = [];
        foreach (self::fields($stored) as $name => $field) {
            if (! $unconfirmed || $field['kind'] !== CredentialSpec::KIND_PASSWORD) {
                $fields[] = ['name' => $name, 'kind' => $field['kind'], 'value' => $field['value']];
            }
        }
        if ($fields === [] && ! $unconfirmed) {
            return ['available' => false, 'login_url' => null, 'created_at' => null, 'fields' => [], 'note' => null];
        }

        return [
            'available' => true,
            'login_url' => self::loginUrl($publicUrl, $stored['login_path'] ?? null),
            'created_at' => is_string($stored['created_at'] ?? null) ? $stored['created_at'] : null,
            'fields' => $fields,
            'note' => $unconfirmed ? self::unconfirmedNote($stored, $declared) : null,
        ];
    }

    /**
     * Declared with a database volume and not yet seen to be the one the app's database was created with.
     *
     * @param  ?array<string, mixed>  $stored
     */
    public static function passwordUnconfirmed(?array $stored, ?CredentialSpec $declared = null): bool
    {
        $volume = $stored['database_volume'] ?? $declared?->databaseVolume;
        $hasPassword = array_filter(
            self::fields($stored),
            static fn (array $field): bool => $field['kind'] === CredentialSpec::KIND_PASSWORD
        ) !== [];

        return $hasPassword && is_string($volume) && ($stored['seeded'] ?? null) !== true;
    }

    /** @param  ?array<string, mixed>  $stored */
    private static function unconfirmedNote(?array $stored, ?CredentialSpec $declared): string
    {
        $command = $stored['password_reset'] ?? $declared?->passwordReset;
        $reset = is_string($command) && $command !== '' ? 'reset it with `'.$command.'`' : 'the app\'s own password reset';
        $why = ($stored['seeded'] ?? null) === false
            ? 'This app was installed before PanelAlpha set its admin login'
            : 'PanelAlpha has not yet seen this app create its database with the generated admin password; the next deploy checks';

        return $why.'; use the password you set, or '.$reset.'.';
    }

    public static function loginUrl(?string $publicUrl, mixed $path): ?string
    {
        if ($publicUrl === null || $publicUrl === '') {
            return null;
        }

        return rtrim($publicUrl, '/').(is_string($path) && $path !== '' ? $path : '/');
    }

    /**
     * The well-formed stored fields, whatever an older or hand-edited record holds.
     *
     * @param  ?array<string, mixed>  $stored
     * @return array<string, array{kind: string, value: string}>
     */
    private static function fields(?array $stored): array
    {
        $fields = [];
        foreach (is_array($stored['fields'] ?? null) ? $stored['fields'] : [] as $name => $field) {
            if (is_string($name) && is_array($field) && is_string($field['kind'] ?? null)
                && is_string($field['value'] ?? null) && self::deliverable($field['value'])) {
                $fields[$name] = ['kind' => $field['kind'], 'value' => $field['value']];
            }
        }

        return $fields;
    }

    private static function deliverable(string $value): bool
    {
        return $value !== '' && strpbrk($value, "'\n\r\0") === false;
    }
}
