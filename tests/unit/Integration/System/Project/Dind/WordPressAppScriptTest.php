<?php

namespace Tests\Integration\System\Project\Dind;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The mu-plugin's users:delete always hands wp_delete_user() a reassignment,
 * the caller's or the first administrator, and refuses when there is nobody or
 * the user is the last administrator; users:add takes only a role the site has,
 * and install runs only on a site not installed yet, with an administrator
 * WordPress creates.
 */
class WordPressAppScriptTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/pa-appscript-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/wp-content/mu-plugins', 0777, true);
        mkdir($this->tmp.'/wp-admin/includes', 0777, true);
        copy($this->pluginSource(), $this->tmp.'/wp-content/mu-plugins/panelalpha-app.php');
        file_put_contents($this->tmp.'/wp-load.php', self::WP_LOAD);
        file_put_contents($this->tmp.'/wp-admin/includes/user.php', self::USER_INCLUDES);
        file_put_contents($this->tmp.'/wp-admin/includes/upgrade.php', self::UPGRADE_INCLUDES);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->tmp]))->run();
        parent::tearDown();
    }

    public function test_an_explicit_reassign_id_is_handed_to_wordpress(): void
    {
        $this->state(admins: [1], users: [1, 7]);

        $process = $this->runScript('users:delete', '7', '1');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame([7, 1], $this->deleted());
    }

    public function test_a_missing_reassign_id_falls_back_to_the_first_administrator(): void
    {
        $this->state(admins: [5, 6], users: [5, 6, 7]);

        $this->runScript('users:delete', '7');

        $this->assertSame([7, 5], $this->deleted());
    }

    public function test_an_unusable_reassign_id_falls_back_to_an_administrator(): void
    {
        $this->state(admins: [5], users: [5, 7]);

        $this->runScript('users:delete', '7', '99');

        $this->assertSame([7, 5], $this->deleted());
    }

    public function test_the_deleted_user_is_not_left_as_their_own_reassign_target(): void
    {
        $this->state(admins: [5], users: [5, 7]);

        $this->runScript('users:delete', '7', '7');

        $this->assertSame([7, 5], $this->deleted());
    }

    public function test_without_an_administrator_the_delete_is_refused(): void
    {
        $this->state(admins: [], users: [7]);

        $process = $this->runScript('users:delete', '7');

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('reassign', $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->tmp.'/deleted.json');
    }

    public function test_the_last_administrator_is_not_deleted_even_with_a_reassign_target(): void
    {
        $this->state(admins: [1], users: [1, 7]);

        $process = $this->runScript('users:delete', '1', '7');

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString("last administrator", $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->tmp.'/deleted.json');
    }

    public function test_a_capability_spelled_administrator_in_another_case_is_no_administrator(): void
    {
        $this->state(admins: [1], users: [1, 7], caseVariants: [7]);

        $process = $this->runScript('users:delete', '1');

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString("last administrator", $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->tmp.'/deleted.json');
    }

    public function test_a_new_user_with_a_role_the_site_lacks_is_refused_before_it_is_created(): void
    {
        $this->state(admins: [1], users: [1]);

        foreach (['superadmin', 'Administrator'] as $role) {
            $process = $this->runScript('users:add', 'x', 'x@example.test', 'secret-pass', $role);

            $this->assertSame(1, $process->getExitCode(), $role);
            $this->assertStringContainsString("no role '{$role}'", $process->getErrorOutput());
        }
        $this->assertFileDoesNotExist($this->tmp.'/created.json');
    }

    public function test_a_new_user_gets_a_role_the_site_has(): void
    {
        $this->state(admins: [1], users: [1]);

        $process = $this->runScript('users:add', 'x', 'x@example.test', 'secret-pass', 'editor');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(['x', 'editor'], json_decode((string) file_get_contents($this->tmp.'/created.json'), true));
    }

    public function test_an_installed_site_refuses_another_install(): void
    {
        $this->state(admins: [1], users: [1]);

        $process = $this->runScript('install', 'https://shop.example.test', 'Shop', 'admin2', 'a@example.test', 'secret-pass');

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('already installed', $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->tmp.'/installed.json');
    }

    public function test_a_site_not_installed_yet_is_installed(): void
    {
        $this->state(admins: [], users: [], installed: false);

        $process = $this->runScript('install', 'https://shop.example.test', 'Shop', 'admin', 'a@example.test', 'secret-pass');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(['Shop', 'admin'], json_decode((string) file_get_contents($this->tmp.'/installed.json'), true));
    }

    /** WordPress refused these administrators, wp_install() ignored it, and the site was installed with no user. */
    public function test_an_install_with_an_administrator_wordpress_would_refuse_is_refused_before_it_runs(): void
    {
        $longEmail = str_repeat('a', 60).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.com';
        foreach ([
            'admin_user' => [str_repeat('a', 61), 'a@example.test'],
            'admin_user ' => ['...', 'a@example.test'],
            'admin_user  ' => ['ąę', 'a@example.test'],
            'admin_email' => ['admin', $longEmail],
            'admin_email ' => ['admin', 'not-an-address'],
        ] as $field => [$user, $email]) {
            $this->state(admins: [], users: [], installed: false);

            $process = $this->runScript('install', 'https://shop.example.test', 'Shop', $user, $email, 'secret-pass');

            $this->assertSame(1, $process->getExitCode(), $field);
            $this->assertStringContainsString(trim($field), $process->getErrorOutput());
            $this->assertFileDoesNotExist($this->tmp.'/installed.json');
        }
    }

    public function test_an_install_that_created_no_administrator_fails(): void
    {
        $this->state(admins: [], users: [], installed: false, refuseAdmin: true);

        $process = $this->runScript('install', 'https://shop.example.test', 'Shop', 'admin', 'a@example.test', 'secret-pass');

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('created no administrator: Sorry, that username is not allowed.', $process->getErrorOutput());
    }

    private const WP_LOAD = <<<'PHP'
        <?php
        define('ABSPATH', __DIR__.'/');
        $GLOBALS['pa_state'] = json_decode((string) file_get_contents(__DIR__.'/state.json'), true) ?: [];
        function is_blog_installed(): bool { return $GLOBALS['pa_state']['installed'] ?? true; }
        class WP_Error
        {
            public function __construct(private string $message) {}
            public function get_error_message(): string { return $this->message; }
        }
        function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
        function sanitize_user(string $username, bool $strict = false): string
        {
            $username = strip_tags($username);
            if ($strict) {
                $username = preg_replace('|[^a-z0-9 _.\-@]|i', '', $username);
            }
            return preg_replace('|\s+|', ' ', trim($username));
        }
        function sanitize_title(string $title): string
        {
            $title = preg_replace('/[^a-z0-9 _-]/', '', strtolower($title));
            return trim(preg_replace('|-+|', '-', preg_replace('/\s+/', '-', $title)), '-');
        }
        function is_email(string $email)
        {
            return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : false;
        }
        function pa_user(int $id): object
        {
            $caps = $GLOBALS['pa_state']['caps'][$id] ?? [];
            return (object) ['ID' => $id, 'roles' => array_values(array_intersect($caps, array_keys(wp_roles()->roles)))];
        }
        function get_users(array $args = []): array
        {
            $users = [];
            foreach ($GLOBALS['pa_state']['users'] ?? [] as $id) {
                $matches = array_filter($GLOBALS['pa_state']['caps'][$id] ?? [], fn ($cap) => strcasecmp($cap, $args['role'] ?? '') === 0);
                if ($matches !== [] && ! in_array($id, $args['exclude'] ?? [], true)) {
                    $users[] = pa_user($id);
                }
            }
            return $users;
        }
        function get_user_by(string $field, int $value)
        {
            return in_array($value, $GLOBALS['pa_state']['users'] ?? [], true) ? pa_user($value) : false;
        }
        function wp_roles(): object
        {
            return new class {
                public array $roles = ['administrator' => [], 'editor' => [], 'subscriber' => []];
                public function is_role(string $role): bool { return isset($this->roles[$role]); }
            };
        }
        function wp_create_user(string $login, string $password, string $email): int
        {
            $GLOBALS['pa_created'] = $login;
            return 9;
        }
        class WP_User
        {
            public function __construct(public int $ID) {}
            public function set_role(string $role): void
            {
                file_put_contents(__DIR__.'/created.json', json_encode([$GLOBALS['pa_created'], $role]));
            }
        }
        function update_option(string $name, $value): bool { return true; }
        function wp_slash($value) { return $value; }
        PHP;

    private const USER_INCLUDES = <<<'PHP'
        <?php
        function wp_delete_user(int $id, ?int $reassign = null): bool
        {
            file_put_contents(dirname(__DIR__, 2).'/deleted.json', json_encode([$id, $reassign]));
            return true;
        }
        PHP;

    private const UPGRADE_INCLUDES = <<<'PHP'
        <?php
        function wp_install(string $title, string $user, string $email, bool $public, string $deprecated = '', string $password = ''): array
        {
            file_put_contents(dirname(__DIR__, 2).'/installed.json', json_encode([$title, $user]));
            if ($GLOBALS['pa_state']['refuse_admin'] ?? false) {
                return ['user_id' => new WP_Error('Sorry, that username is not allowed.')];
            }
            $GLOBALS['pa_state']['users'][] = 1;
            return ['user_id' => 1];
        }
        PHP;

    /**
     * @param  list<int>  $admins
     * @param  list<int>  $users
     * @param  list<int>  $caseVariants  users whose capability key is "Administrator", which is no role
     */
    private function state(array $admins, array $users, array $caseVariants = [], bool $installed = true, bool $refuseAdmin = false): void
    {
        $caps = [];
        foreach ($users as $id) {
            $caps[$id] = [in_array($id, $admins, true) ? 'administrator' : (in_array($id, $caseVariants, true) ? 'Administrator' : 'subscriber')];
        }
        file_put_contents($this->tmp.'/state.json', json_encode(['users' => $users, 'caps' => $caps, 'installed' => $installed, 'refuse_admin' => $refuseAdmin]));
    }

    /** @return array{int, int|null} */
    private function deleted(): array
    {
        return json_decode((string) file_get_contents($this->tmp.'/deleted.json'), true);
    }

    private function runScript(string ...$args): Process
    {
        $process = new Process([PHP_BINARY, $this->tmp.'/wp-content/mu-plugins/panelalpha-app.php', ...$args]);
        $process->run();

        return $process;
    }

    private function pluginSource(): string
    {
        return dirname(__DIR__, 6).'/core/resources/wordpress/panelalpha-app.php';
    }
}
