<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Rules\WpCliArgument;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Password set takes the caller's value; nothing generates and prints one. An operation naming a user WordPress
 * does not have answers 404, and a password is as long as the API's password rule allows.
 */
final class Users
{
    /** The shortest password this sets, the API's rule for the same operations. */
    public const MIN_PASSWORD_LENGTH = 8;

    private const ADMINISTRATOR = 'administrator';

    /** How long the administrators lock lives if its holder dies; longer than the WP-CLI calls it covers. */
    public const LOCK_SECONDS = 120;

    /** How long a delete or demotion waits for the one before it; tests shorten it with config `wordpress.users_lock_wait_seconds`. */
    public const LOCK_WAIT_SECONDS = 60;

    /**
     * The fields a list may name. WP-CLI reads any other name as a user property or, failing that, as user meta, so
     * `user_pass`, `user_activation_key`, `session_tokens` or a plugin's two-factor secret would come back in clear.
     */
    public const LIST_FIELDS = ['ID', 'id', 'user_login', 'display_name', 'user_email', 'user_registered', 'roles', 'user_url', 'user_nicename'];

    /**
     * @param  string|null  $project  the project whose deletes and demotions run one at a time; null runs them unlocked
     */
    public function __construct(
        private WpCli $cli,
        private ?string $project = null,
    ) {}

    /**
     * @param  string|null  $role  only users with this role; null = all
     * @param  string|null  $fields  comma-separated WP-CLI fields; null = the WP-CLI default set
     * @return list<array<string, mixed>>
     */
    public function list(?string $role = null, ?string $fields = null): array
    {
        $args = ['user', 'list', '--format=json'];
        if ($role !== null) {
            $args[] = '--role='.$role;
        }
        if ($fields !== null) {
            $refused = self::refusedListFields($fields);
            if ($refused !== []) {
                throw new Exception('A user list cannot return '.implode(', ', $refused).'; the fields it returns are '.implode(', ', self::LIST_FIELDS).'.');
            }
            $args[] = '--fields='.$fields;
        }
        $result = $this->cli->runOrFail($args);

        return JsonOutput::decodeList($result['stdout']);
    }

    /**
     * The names in a comma-separated field list that {@see LIST_FIELDS} does not hold.
     *
     * @return list<string>
     */
    public static function refusedListFields(string $fields): array
    {
        return array_values(array_diff(explode(',', $fields), self::LIST_FIELDS));
    }

    /**
     * @param array{
     *     login: string,
     *     email: string,
     *     password: string,
     *     role?: string|null,
     *     display_name?: string|null,
     *     first_name?: string|null,
     *     last_name?: string|null,
     *     send_email?: bool,
     * } $fields
     * @return array{user: string, message: string}
     */
    public function create(array $fields): array
    {
        $login = self::storedLogin($fields['login']);
        self::assertPasswordLength($fields['password']);
        $args = ['user', 'create', WpCli::positional($login), WpCli::positional($fields['email']), '--user_pass='.$fields['password']];
        if (! empty($fields['role'])) {
            $args[] = '--role='.$fields['role'];
        }
        if (! empty($fields['display_name'])) {
            $args[] = '--display_name='.$fields['display_name'];
        }
        if (! empty($fields['first_name'])) {
            $args[] = '--first_name='.$fields['first_name'];
        }
        if (! empty($fields['last_name'])) {
            $args[] = '--last_name='.$fields['last_name'];
        }
        if (! empty($fields['send_email'])) {
            $args[] = '--send-email';
        }
        $result = $this->cli->runOrFail($args);

        return $this->mutationBody($login, $result['stdout']);
    }

    /**
     * @param array{
     *     email?: string|null,
     *     role?: string|null,
     *     display_name?: string|null,
     *     first_name?: string|null,
     *     last_name?: string|null,
     *     password?: string|null,
     * } $fields
     * @return array{user: string, message: string}
     *
     * The password goes in the same `user update`, so the profile and the
     * password change together or not at all.
     */
    public function update(string $user, array $fields): array
    {
        // A name WP-CLI would read as an option is refused before the delete/demotion lock is waited for.
        WpCli::positional($user);
        $password = is_string($fields['password'] ?? null) && $fields['password'] !== '' ? $fields['password'] : null;
        if ($password !== null) {
            self::assertPasswordLength($password);
        }
        $role = is_string($fields['role'] ?? null) && $fields['role'] !== '' ? $fields['role'] : null;

        // `--role` replaces every role the user has, so any other role can take administrator away.
        return $this->administratorsHeld(
            $role !== null && $role !== self::ADMINISTRATOR,
            fn (): array => $this->updateNow($user, $fields, $password),
        );
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{user: string, message: string}
     */
    private function updateNow(string $user, array $fields, ?string $password): array
    {
        $id = $this->assertExists($user);
        $args = ['user', 'update', WpCli::positional($user)];
        if (array_key_exists('email', $fields) && is_string($fields['email']) && $fields['email'] !== '') {
            $args[] = '--user_email='.$fields['email'];
        }
        if (array_key_exists('role', $fields) && is_string($fields['role']) && $fields['role'] !== '') {
            $this->assertRoleExists($fields['role']);
            if ($fields['role'] !== self::ADMINISTRATOR) {
                $this->assertNotLastAdministrator($id);
            }
            $args[] = '--role='.$fields['role'];
        }
        if (array_key_exists('display_name', $fields) && is_string($fields['display_name']) && $fields['display_name'] !== '') {
            $args[] = '--display_name='.$fields['display_name'];
        }
        if (array_key_exists('first_name', $fields) && is_string($fields['first_name']) && $fields['first_name'] !== '') {
            $args[] = '--first_name='.$fields['first_name'];
        }
        if (array_key_exists('last_name', $fields) && is_string($fields['last_name']) && $fields['last_name'] !== '') {
            $args[] = '--last_name='.$fields['last_name'];
        }
        if ($password !== null) {
            $args[] = '--user_pass='.$password;
        }
        $result = $this->cli->runOrFail($args);

        return $this->mutationBody($user, $result['stdout']);
    }

    /**
     * @return array{user: string, message: string}
     */
    public function delete(string $user, ?string $reassign = null): array
    {
        WpCli::positional($user);

        return $this->administratorsHeld(true, function () use ($user, $reassign): array {
            $this->assertNotLastAdministrator($this->assertExists($user));
            $args = ['user', 'delete', WpCli::positional($user), '--yes'];
            if (is_string($reassign) && $reassign !== '') {
                $args[] = '--reassign='.$reassign;
            }
            $result = $this->cli->runOrFail($args);

            return $this->mutationBody($user, $result['stdout']);
        });
    }

    /**
     * The last-administrator check reads the administrators and then changes a user. Two deletes or demotions sent
     * together both read two administrators and both go ahead, leaving none; holding one lock per project across the
     * read and the change makes the second one read what the first left. A change still waiting after
     * {@see LOCK_WAIT_SECONDS} is answered 409.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function administratorsHeld(bool $removesAdministrator, callable $work): mixed
    {
        if (! $removesAdministrator || $this->project === null) {
            return $work();
        }
        $wait = (int) config('wordpress.users_lock_wait_seconds', self::LOCK_WAIT_SECONDS);

        try {
            return Cache::lock(self::lockKey($this->project), self::LOCK_SECONDS)->block($wait, $work);
        } catch (LockTimeoutException) {
            throw new Exception("Another user delete or role change is still running on project '{$this->project}''s WordPress; try again.", 409);
        }
    }

    public static function lockKey(string $project): string
    {
        return 'wp-administrators:'.strtolower($project);
    }

    /**
     * Set the WordPress user password to a caller-provided value.
     *
     * @return array{user: string, message: string}
     */
    public function setPassword(string $user, string $password): array
    {
        self::assertPasswordLength($password);
        $this->assertExists($user);
        $result = $this->cli->runOrFail(
            ['user', 'update', WpCli::positional($user), '--user_pass='.$password],
        );

        return $this->mutationBody($user, $result['stdout']);
    }

    /**
     * WP-CLI's `user update` and `user delete` only warn about a login or ID no user has, and answer 0.
     *
     * @return string the user's ID
     */
    private function assertExists(string $user): string
    {
        $result = $this->cli->run(['user', 'get', WpCli::positional($user), '--field=ID']);
        if ($result['exit_code'] !== 0) {
            throw new Exception($this->cli->failureMessage($result), 404);
        }

        return trim($result['stdout']);
    }

    /** WP-CLI's `user update` only warns about a role the site does not have, answers 0 and leaves the user with none. */
    private function assertRoleExists(string $role): void
    {
        $result = $this->cli->run(['role', 'exists', WpCli::positional($role)]);
        if ($result['exit_code'] !== 0) {
            throw new Exception($this->cli->failureMessage($result), 422);
        }
    }

    /** A site without an administrator locks its owner out of wp-admin: deleting or demoting the last one is refused. */
    private function assertNotLastAdministrator(string $id): void
    {
        $administrators = array_values(array_filter(
            $this->list(self::ADMINISTRATOR, 'ID,roles'),
            static fn (array $row): bool => in_array(self::ADMINISTRATOR, array_map('trim', explode(',', (string) ($row['roles'] ?? ''))), true),
        ));
        if (count($administrators) === 1 && (string) ($administrators[0]['ID'] ?? '') === $id) {
            throw new Exception("User {$id} is the site's last administrator. Make another user an administrator first.", 409);
        }
    }

    /**
     * A login WordPress keeps as it is given: it trims it and drops what {@see WpCliArgument::LOGIN} refuses.
     */
    private static function storedLogin(string $login): string
    {
        $login = trim(WpCli::positional($login));
        if (preg_match('~^'.WpCliArgument::LOGIN.'$~D', $login) !== 1) {
            throw new Exception("The login must be letters, digits, spaces and _ . @ -: '{$login}' is not.", 422);
        }

        return $login;
    }

    private static function assertPasswordLength(string $password): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new Exception('The password must be at least '.self::MIN_PASSWORD_LENGTH.' characters.', 422);
        }
    }

    /**
     * @return array{user: string, message: string}
     */
    private function mutationBody(string $user, string $stdout): array
    {
        return [
            'user' => $user,
            'message' => trim($stdout),
        ];
    }
}
