<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\MissingBindFiles;
use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use PHPUnit\Framework\TestCase;

/**
 * What a compose project binds and the checkout does not have. Two failures on either side of this: a missing
 * file is an empty directory Compose leaves in its place, which Docker refuses to mount over a file (after the
 * whole build), and a missing directory is how most projects ship and Compose creating it is the deploy working. A
 * file the repository ships only as an example is created from it instead.
 */
class MissingBindFilesTest extends TestCase
{
    private const DIR = '/home/acme/project';

    /**
     * @param  list<string>  $files  relative paths in the checkout
     * @param  array<string, mixed>  $compose
     * @return array<string, string>
     */
    private function examples(array $compose, array $files): array
    {
        $present = array_flip(array_map(static fn (string $f): string => self::DIR.'/'.$f, $files));

        return MissingBindFiles::examples($compose, self::DIR, static fn (string $path): bool => isset($present[$path]));
    }

    public function test_a_missing_config_is_created_from_the_example_beside_it(): void
    {
        $found = $this->examples(
            ['services' => ['app' => ['volumes' => ['./config.yaml:/app/config.yaml', './data:/app/data']]]],
            ['config.example.yaml']
        );

        $this->assertSame([self::DIR.'/config.yaml' => self::DIR.'/config.example.yaml'], $found);
    }

    public function test_a_long_syntax_bind_and_a_suffixed_example_are_read(): void
    {
        $found = $this->examples(
            ['services' => ['caddy' => ['volumes' => [['type' => 'bind', 'source' => './caddy/Caddyfile', 'target' => '/etc/caddy/Caddyfile']]]]],
            ['caddy/Caddyfile.example']
        );

        $this->assertSame([self::DIR.'/caddy/Caddyfile' => self::DIR.'/caddy/Caddyfile.example'], $found);
    }

    /** A source that is a variable's default reads as two fields, not three, so the default's example is found. */
    public function test_a_missing_default_of_an_interpolated_bind_is_created_from_its_example(): void
    {
        $found = $this->examples(
            ['services' => ['backend' => ['volumes' => ['${COMPASS_CONFIG_FILE:-./self-host/compass.yaml}:/app/compass.yaml:ro']]]],
            ['self-host/compass.example.yaml']
        );

        $this->assertSame([self::DIR.'/self-host/compass.yaml' => self::DIR.'/self-host/compass.example.yaml'], $found);
    }

    public function test_a_file_the_repository_has_is_left_alone(): void
    {
        $this->assertSame([], $this->examples(
            ['services' => ['app' => ['volumes' => ['./config.yaml:/app/config.yaml:ro']]]],
            ['config.yaml', 'config.example.yaml']
        ));
    }

    public function test_without_an_example_nothing_is_created(): void
    {
        $this->assertSame([], $this->examples(
            ['services' => ['app' => ['volumes' => ['./blacklist.json:/app/backend/blacklist.json']]]],
            []
        ));
    }

    public function test_a_named_volume_a_directory_and_a_path_outside_the_checkout_are_not_files_to_create(): void
    {
        $this->assertSame([], $this->examples(
            ['services' => ['app' => ['volumes' => [
                'config.yaml:/app/config.yaml',
                './conf:/app/conf',
                './../secrets.yaml:/app/secrets.yaml',
                '/etc/app.conf:/app/app.conf',
            ]]]],
            ['config.example.yaml', 'conf.example', '../secrets.example.yaml']
        ));
    }

    public function test_a_missing_file_the_compose_file_binds_is_named(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'app' => ['volumes' => ['./cfg.docker.php:/var/www/html/cfg.php:ro']],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame(
            [['source' => 'cfg.docker.php', 'target' => '/var/www/html/cfg.php']],
            $missing
        );
    }

    /**
     * `./caddy-config/Caddyfile:/etc/caddy/Caddyfile` (github.com/Kpa-clawbot/CoreScope) has no extension on
     * either side, so nothing here tells it from a directory bind: it reaches `up`, and the refusal dockerd
     * prints names both paths for {@see DeployFailureExplainer::match()} to explain.
     */
    public function test_an_extensionless_name_alone_is_not_a_file(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'prod' => ['volumes' => ['./caddy-config/Caddyfile:/etc/caddy/Caddyfile:ro']],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame([], $missing);
    }

    public function test_a_missing_directory_source_is_left_to_compose(): void
    {
        // `./data` and `./media` are what Compose's create_host_path is for: refusing them would break a
        // project that deploys today.
        $missing = MissingBindFiles::of($this->compose([
            'db' => ['volumes' => ['./data:/var/lib/postgresql/data', './media:/app/media']],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame([], $missing);
    }

    public function test_a_file_the_checkout_has_is_not_named(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'app' => ['volumes' => ['./cfg.docker.php:/var/www/html/cfg.php:ro']],
        ]), '/home/u/project', static fn (string $path): bool => $path === '/home/u/project/cfg.docker.php');

        $this->assertSame([], $missing);
    }

    public function test_a_long_syntax_bind_of_a_missing_file_is_named(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'app' => ['volumes' => [[
                'type' => 'bind',
                'source' => './.env.local',
                'target' => '/app/.env.local',
                'read_only' => true,
            ]]],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame([['source' => '.env.local', 'target' => '/app/.env.local']], $missing);
    }

    /**
     * `./data/nginx:/etc/nginx/conf.d` (github.com/wmnnd/nginx-certbot) and `./init:/docker-entrypoint-initdb.d`:
     * a `.d` target is a directory by convention, so neither a missing nor a present source is a file to add.
     */
    public function test_a_dot_d_target_is_a_directory_not_a_file(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'nginx' => ['volumes' => ['./data/nginx:/etc/nginx/conf.d', './sites:/etc/nginx/sites.d/']],
            'db' => ['volumes' => [['type' => 'bind', 'source' => './init', 'target' => '/docker-entrypoint-initdb.d']]],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame([], $missing);
    }

    public function test_a_file_bound_into_a_dot_d_directory_is_still_a_file(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'nginx' => ['volumes' => ['./nginx/app.conf:/etc/nginx/conf.d/default.conf:ro']],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame([['source' => 'nginx/app.conf', 'target' => '/etc/nginx/conf.d/default.conf']], $missing);
    }

    /**
     * `./packages/web/.db:/var/lib/postgresql/data` (github.com/mikearnaldi/accountability) was refused on 2.5.3 with
     * "Add `packages/web/.db` to the project": `.db` is a hidden directory name, not a `db` extension, and Compose
     * creating it is the database's data directory. `/root/.ssh` and `/app/.next` are directories the same way.
     */
    public function test_a_bare_hidden_name_is_not_a_file(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'postgres' => ['volumes' => ['./packages/web/.db:/var/lib/postgresql/data']],
            'app' => ['volumes' => ['./ssh:/root/.ssh:ro', './.next:/app/.next', ['type' => 'bind', 'source' => './.cache', 'target' => '/home/node/.cache']]],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame([], $missing);
    }

    /** A well-known dotfile, a hidden name with an extension, or an extension on the other side is still a file. */
    public function test_a_dotfile_or_a_hidden_name_with_an_extension_is_still_a_file(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'app' => ['volumes' => [
                './.env:/app/.env:ro',
                './nginx/.htpasswd:/etc/nginx/htpasswd:ro',
                './.env.local:/app/env',
                './.db:/app/data/app.sqlite',
            ]],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame([
            ['source' => '.db', 'target' => '/app/data/app.sqlite'],
            ['source' => '.env', 'target' => '/app/.env'],
            ['source' => '.env.local', 'target' => '/app/env'],
            ['source' => 'nginx/.htpasswd', 'target' => '/etc/nginx/htpasswd'],
        ], $missing);
    }

    public function test_a_directory_target_keeps_its_trailing_slash_and_is_not_a_file(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'app' => ['volumes' => ['./config:/etc/app.d/']],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame([], $missing);
    }

    public function test_what_is_not_the_checkouts_to_add(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'app' => ['volumes' => [
                'dbdata:/var/lib/mysql',                        // a named volume
                '/etc/hosts:/etc/hosts:ro',                    // outside the checkout
                '~/backup.sql:/backup.sql:ro',                 // the account's home
                '${CONFIG:-./config.json}:/app/config.json',   // an unexpanded variable
                './../secrets.json:/app/secrets.json',         // climbs out
                './panelalpha.passwd:/etc/passwd:ro',          // an engine artifact
                '.panelalpha/data.json:/app/data.json',        // likewise
            ]],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame([], $missing);
    }

    public function test_a_service_a_profile_does_not_start_is_not_read(): void
    {
        // `profiles: [redis]` without COMPOSE_PROFILES: the deploy never starts it, so it never mounts this.
        $missing = MissingBindFiles::of($this->compose([
            'redis' => ['profiles' => ['redis'], 'volumes' => ['./redis.conf:/redis.conf:ro']],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame([], $missing);
    }

    public function test_every_missing_file_is_named_once_in_source_order(): void
    {
        $missing = MissingBindFiles::of($this->compose([
            'b' => ['volumes' => ['./z.conf:/etc/z.conf', './a.json:/app/a.json']],
            'a' => ['volumes' => ['./a.json:/app/other.json']],
        ]), '/home/u/project', static fn (string $path): bool => false);

        $this->assertSame(
            [
                ['source' => 'a.json', 'target' => '/app/a.json'],
                ['source' => 'z.conf', 'target' => '/etc/z.conf'],
            ],
            $missing
        );
    }

    public function test_the_sentence_names_the_file_and_what_to_do(): void
    {
        $this->assertSame(
            'The compose file binds `cfg.docker.php` onto `/var/www/html/cfg.php`, and the project has no '
                .'`cfg.docker.php`: Docker creates a directory in its place, which cannot be mounted over a file. '
                .'Add `cfg.docker.php` to the project — often by copying the example the repository ships — then '
                .'deploy again.',
            MissingBindFiles::sentence('cfg.docker.php', '/var/www/html/cfg.php')
        );
        $this->assertStringStartsWith(
            'The compose file binds `cfg.docker.php`, and the project has no `cfg.docker.php`',
            MissingBindFiles::sentence('cfg.docker.php')
        );
    }

    /**
     * @param  array<string, mixed>  $services
     * @return array<string, mixed>
     */
    private function compose(array $services): array
    {
        return ['services' => $services];
    }
}
