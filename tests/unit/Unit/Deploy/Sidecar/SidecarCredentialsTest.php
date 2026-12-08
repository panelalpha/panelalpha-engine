<?php

namespace Tests\Unit\Deploy\Sidecar;

use App\Lib\Deploy\Compose\ComposePlaceholders;
use App\Lib\Deploy\Sidecar\SidecarCredentials;
use App\Lib\Deploy\Sidecar\SidecarPasswords;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * Unit tests for SidecarCredentials.
 *
 * The class has no Laravel dependencies, so this test extends the plain
 * PHPUnit TestCase — no app boot required. Engine data (ports, drivers,
 * schemes) comes from the real resources/sidecars/dialects.php catalogue,
 * so these tests double as a check that postgres/redis stay wired the way
 * the rest of the deploy pipeline expects.
 */
class SidecarCredentialsTest extends TestCase
{
    public function test_env_for_sidecar_derives_laravel_and_dsn_variables_for_a_known_driver_engine(): void
    {
        $service = [
            'image' => 'postgres:16-alpine',
            'environment' => [
                'POSTGRES_USER' => 'app',
                'POSTGRES_PASSWORD' => 'secret',
                'POSTGRES_DB' => 'appdb',
            ],
        ];

        $env = SidecarCredentials::envForSidecar('database', $service, [5432]);

        $this->assertSame('database', $env['POSTGRES_HOST']);
        $this->assertSame('5432', $env['POSTGRES_PORT']);
        $this->assertSame('app', $env['POSTGRES_USER']);
        $this->assertSame('secret', $env['POSTGRES_PASSWORD']);
        $this->assertSame('appdb', $env['POSTGRES_DB']);
        $this->assertSame('postgres://app:secret@database:5432/appdb', $env['POSTGRES_URL']);

        // Laravel-shaped spellings, derived from the same dialect entry.
        $this->assertSame('pgsql', $env['DB_CONNECTION']);
        $this->assertSame('database', $env['DB_HOST']);
        $this->assertSame('5432', $env['DB_PORT']);
        $this->assertSame('appdb', $env['DB_DATABASE']);
        $this->assertSame('app', $env['DB_USERNAME']);
        $this->assertSame('secret', $env['DB_PASSWORD']);
        $this->assertSame('postgres://app:secret@database:5432/appdb', $env['DATABASE_URL']);
    }

    public function test_env_for_sidecar_url_encodes_special_characters_in_credentials(): void
    {
        $service = [
            'image' => 'postgres:16-alpine',
            'environment' => [
                'POSTGRES_USER' => 'app',
                'POSTGRES_PASSWORD' => 'p@ss w/ord',
                'POSTGRES_DB' => 'appdb',
            ],
        ];

        $env = SidecarCredentials::envForSidecar('database', $service, [5432]);

        $this->assertSame(
            'postgres://app:p%40ss%20w%2Ford@database:5432/appdb',
            $env['POSTGRES_URL']
        );
    }

    public function test_env_for_sidecar_no_driver_engine_gets_framework_env_but_no_db_fields(): void
    {
        // redis has a scheme and a port but no `driver` entry: it should get a
        // connection URL and its own dialect env, never Laravel's DB_* keys.
        $env = SidecarCredentials::envForSidecar('cache', ['image' => 'redis:7-alpine']);

        $this->assertSame('cache', $env['REDIS_HOST']);
        $this->assertSame('6379', $env['REDIS_PORT']);
        $this->assertSame('redis://cache:6379/0', $env['REDIS_URL']);
        $this->assertSame('redis', $env['QUEUE_CONNECTION']);
        $this->assertSame('redis', $env['CACHE_STORE']);
        $this->assertSame('redis', $env['CACHE_DRIVER']);
        $this->assertArrayNotHasKey('DB_CONNECTION', $env);
        $this->assertArrayNotHasKey('DATABASE_URL', $env);
    }

    public function test_env_for_sidecar_unknown_engine_still_gets_host_and_credentials_under_its_own_prefix(): void
    {
        // An engine with no dialect entry still reaches the application: host,
        // port (when known) and its own declared variables, nothing invented.
        $service = [
            'image' => 'ghcr.io/acme/foo:1',
            'environment' => [
                'FOO_USER' => 'x',
                'FOO_PASSWORD' => 'y',
            ],
        ];

        $env = SidecarCredentials::envForSidecar('foo', $service);

        $this->assertSame([
            'FOO_HOST' => 'foo',
            'FOO_USER' => 'x',
            'FOO_PASSWORD' => 'y',
        ], $env);
    }

    public function test_env_for_sidecar_is_empty_when_no_prefix_can_be_named(): void
    {
        $this->assertSame([], SidecarCredentials::envForSidecar('9', ['image' => 'ghcr.io/acme/2:1']));
    }

    public function test_env_for_sidecar_carries_a_literal_requirepass_into_the_url(): void
    {
        $env = SidecarCredentials::envForSidecar('cache', [
            'image' => 'redis:7-alpine',
            'command' => ['redis-server', '--requirepass', '"s3cret"'],
        ]);

        $this->assertSame('redis://:s3cret@cache:6379/0', $env['REDIS_URL']);
    }

    public function test_env_for_sidecar_names_the_prefix_most_variables_share(): void
    {
        $env = SidecarCredentials::envForSidecar('search', [
            'image' => 'ghcr.io/acme/search:1',
            'environment' => ['MEILI_ENV' => 'production', 'MEILI_NO_ANALYTICS' => '${NO_ANALYTICS:-true}', 'TZ' => 'UTC'],
        ]);

        $this->assertSame([
            'MEILI_HOST' => 'search',
            'MEILI_ENV' => 'production',
            'MEILI_NO_ANALYTICS' => 'true',
        ], $env);
    }

    public function test_pin_sidecar_credentials_resolves_unset_compose_defaults_for_init_variables(): void
    {
        $service = [
            'image' => 'postgres:16-alpine',
            'environment' => [
                'POSTGRES_USER=${POSTGRES_USER:-app}',
                'POSTGRES_PASSWORD=${POSTGRES_PASSWORD}',
                'POSTGRES_DB=mydb',
            ],
        ];

        $pinned = SidecarCredentials::pinSidecarCredentials('database', $service);

        $this->assertSame([
            'POSTGRES_USER' => 'app',
            'POSTGRES_PASSWORD' => 'app',
            'POSTGRES_DB' => 'mydb',
        ], $pinned['environment']);
    }

    /** osm-export-tool's db checks `pg_isready -U ${POSTGRES_USER}` with nothing setting the variable: `-U app`, not `-U`. */
    public function test_a_healthcheck_reads_the_credentials_the_container_was_given(): void
    {
        $passwords = SidecarPasswords::derived('account-seed');
        $service = [
            'image' => 'postgis/postgis:16-3.4',
            'environment' => ['POSTGRES_USER=${POSTGRES_USER}', 'POSTGRES_PASSWORD=${DB_PASSWORD}', 'POSTGRES_DB=${POSTGRES_DB}'],
            'healthcheck' => ['test' => ['CMD-SHELL', 'pg_isready -U ${POSTGRES_USER} -d $POSTGRES_DB && psql "postgres://$${POSTGRES_USER}:${DB_PASSWORD}@localhost"']],
        ];

        $pinned = SidecarCredentials::pinSidecarCredentials('db', $service, [], $passwords);

        $password = $passwords->for('POSTGRES_PASSWORD');
        $this->assertSame(
            ['CMD-SHELL', 'pg_isready -U app -d app && psql "postgres://$${POSTGRES_USER}:'.str_replace('$', '$$', $password).'@localhost"'],
            $pinned['healthcheck']['test']
        );
    }

    public function test_a_healthcheck_on_a_variable_the_file_sets_itself_is_left_alone(): void
    {
        $service = [
            'image' => 'postgres:16',
            'environment' => ['POSTGRES_USER' => 'keycloak', 'POSTGRES_PASSWORD' => 'secret'],
            'healthcheck' => ['test' => 'pg_isready -U ${PGUSER:-keycloak}'],
        ];

        $pinned = SidecarCredentials::pinSidecarCredentials('db', $service, [], SidecarPasswords::derived('s'));

        $this->assertSame('pg_isready -U ${PGUSER:-keycloak}', $pinned['healthcheck']['test']);
    }

    public function test_pin_sidecar_credentials_gives_an_unset_password_the_accounts_own(): void
    {
        $passwords = SidecarPasswords::derived('account-seed');
        $service = [
            'image' => 'mariadb:11',
            'environment' => ['MYSQL_PASSWORD' => '${DB_PASSWORD}'],
        ];

        $env = SidecarCredentials::pinSidecarCredentials('db', $service, [], $passwords)['environment'];

        // Names stay `app`; only secrets change.
        $this->assertSame('app', $env['MYSQL_USER']);
        $this->assertSame('app', $env['MYSQL_DATABASE']);
        $this->assertSame($passwords->for('MYSQL_PASSWORD'), $env['MYSQL_PASSWORD']);
        $this->assertSame($passwords->for('MYSQL_ROOT_PASSWORD'), $env['MYSQL_ROOT_PASSWORD']);
        $this->assertNotSame($env['MYSQL_PASSWORD'], $env['MYSQL_ROOT_PASSWORD']);
    }

    /**
     * jpatokal/openflights: `MYSQL_ALLOW_EMPTY_PASSWORD=yes` is the repository saying its database's root
     * credential is an empty password, and its initdb script seeds the schema as passwordless root. A
     * generated root password written over the waiver is a credential that script never learns — it is
     * refused with `ERROR 1045`, the entrypoint aborts and the sidecar never turns healthy.
     */
    public function test_pin_sidecar_credentials_writes_no_root_password_when_the_service_allows_an_empty_one(): void
    {
        $service = [
            'image' => 'mysql:8.4',
            'environment' => ['MYSQL_ALLOW_EMPTY_PASSWORD' => 'yes'],
        ];

        $env = SidecarCredentials::pinSidecarCredentials('db', $service, [3306], SidecarPasswords::derived('account-seed'))['environment'];

        $this->assertSame('yes', $env['MYSQL_ALLOW_EMPTY_PASSWORD']);
        $this->assertArrayNotHasKey('MYSQL_ROOT_PASSWORD', $env);
        $this->assertArrayNotHasKey('MARIADB_ROOT_PASSWORD', $env);
    }

    /** A random root password is the author's too: nothing may be generated for it. */
    public function test_pin_sidecar_credentials_writes_no_root_password_when_the_service_randomises_it(): void
    {
        $service = [
            'image' => 'mariadb:11',
            'environment' => ['MARIADB_RANDOM_ROOT_PASSWORD' => 'yes'],
        ];

        $env = SidecarCredentials::pinSidecarCredentials('db', $service, [3306], SidecarPasswords::derived('account-seed'))['environment'];

        $this->assertArrayNotHasKey('MARIADB_ROOT_PASSWORD', $env);
        $this->assertArrayNotHasKey('MYSQL_ROOT_PASSWORD', $env);
        // The application's own user is not a root credential and is still settled.
        $this->assertSame(
            SidecarPasswords::derived('account-seed')->for('MYSQL_PASSWORD'),
            $env['MYSQL_PASSWORD']
        );
    }

    /** A `_FILE` waiver is not one of those: its value is inlined, so the variable is written as usual. */
    public function test_pin_sidecar_credentials_still_writes_a_password_for_a_service_that_names_a_file(): void
    {
        $service = [
            'image' => 'mysql:8.4',
            'environment' => ['MYSQL_ROOT_PASSWORD_FILE' => '/run/secrets/root'],
        ];

        $env = SidecarCredentials::pinSidecarCredentials('db', $service, [3306], SidecarPasswords::derived('account-seed'))['environment'];

        $this->assertArrayHasKey('MYSQL_ROOT_PASSWORD', $env);
        $this->assertArrayNotHasKey('MYSQL_ROOT_PASSWORD_FILE', $env);
    }

    public function test_pin_sidecar_credentials_keeps_a_compose_default_password(): void
    {
        $service = [
            'image' => 'postgres:16',
            'environment' => ['POSTGRES_PASSWORD' => '${POSTGRES_PASSWORD:-chosen}'],
        ];

        $env = SidecarCredentials::pinSidecarCredentials('db', $service, [], SidecarPasswords::derived('s'))['environment'];

        $this->assertSame('chosen', $env['POSTGRES_PASSWORD']);
    }

    /** `${VAR-default}` is a Compose operator too: its default is what runs, not the literal. */
    public function test_pin_sidecar_credentials_keeps_a_dash_default_password(): void
    {
        $service = [
            'image' => 'postgres:16',
            'environment' => ['POSTGRES_PASSWORD' => '${POSTGRES_PASSWORD-chosen}'],
        ];

        $env = SidecarCredentials::pinSidecarCredentials('db', $service, [], SidecarPasswords::derived('s'))['environment'];

        $this->assertSame('chosen', $env['POSTGRES_PASSWORD']);
    }

    /** `${VAR-default}` in a password must reach DATABASE_URL resolved, not URL-encoded. */
    public function test_env_for_sidecar_resolves_a_dash_default_password_into_the_url(): void
    {
        $service = [
            'image' => 'postgres:16',
            'environment' => [
                'POSTGRES_USER' => 'app',
                'POSTGRES_PASSWORD' => '${DB_PASSWORD-secret}',
                'POSTGRES_DB' => 'app',
            ],
        ];

        $env = SidecarCredentials::envForSidecar('database', $service, [5432]);

        $this->assertSame('postgres://app:secret@database:5432/app', $env['POSTGRES_URL']);
        $this->assertSame('postgres://app:secret@database:5432/app', $env['DATABASE_URL']);
        $this->assertStringNotContainsString('%24', $env['DATABASE_URL'], 'the reference was not URL-encoded in');
    }

    /** A bare `$VAR` resolves the same way: its (unset) value, not the literal. */
    public function test_env_for_sidecar_leaves_the_url_out_for_a_bare_password_reference(): void
    {
        $service = [
            'image' => 'postgres:16',
            'environment' => [
                'POSTGRES_USER' => 'app',
                'POSTGRES_PASSWORD' => '${DB_PASSWORD:?DB_PASSWORD must be set}',
                'POSTGRES_DB' => 'app',
            ],
        ];

        $env = SidecarCredentials::envForSidecar('database', $service, [5432]);

        $this->assertArrayNotHasKey('POSTGRES_URL', $env);
        $this->assertArrayNotHasKey('DATABASE_URL', $env, 'a URL carrying an unresolved password is left out, not URL-encoded');
        // The password itself is still handed on as Compose wrote it; the app
        // can settle the reference, the engine cannot.
        $this->assertSame('${DB_PASSWORD:?DB_PASSWORD must be set}', $env['POSTGRES_PASSWORD']);
    }

    public function test_pin_sidecar_credentials_is_a_no_op_for_an_engine_without_a_driver(): void
    {
        $service = ['image' => 'redis:7-alpine', 'environment' => ['FOO' => 'bar']];

        $this->assertSame($service, SidecarCredentials::pinSidecarCredentials('cache', $service));
    }

    public function test_env_from_dropped_app_service_only_copies_self_hosting_flags(): void
    {
        $service = [
            'environment' => [
                'SELF_HOSTED=true',
                'SECRET_KEY=irrelevant',
            ],
        ];

        $this->assertSame(
            ['SELF_HOSTED' => 'true'],
            SidecarCredentials::envFromDroppedAppService($service)
        );
        $this->assertSame([], SidecarCredentials::envFromDroppedAppService(['environment' => ['OTHER=1']]));
    }

    public function test_env_from_workstation_app_service_carries_its_whole_environment(): void
    {
        // utask reads its whole configuration from CFG_*; dropping it leaves
        // an app that dies on `configstore: get "callback-config"`.
        $service = [
            'build' => '.',
            'environment' => [
                'CONFIGURATION_FROM' => 'env:CFG',
                'CFG_CALLBACK_CONFIG' => '{"base_url": "http://localhost:8081", "retries": 3}',
                'CFG_LOG_LEVEL' => '${LOG_LEVEL:-info}',
                'CFG_SOURCE' => '${SOURCE}',
                'CFG_DSN' => 'postgres://u:${DB_PASS}@db/app',
                'PORT' => '8081',
                'PA_DOCROOT' => '/srv',
                'WORKERS' => 4,
            ],
        ];

        $this->assertSame([
            'CONFIGURATION_FROM' => 'env:CFG',
            'CFG_CALLBACK_CONFIG' => '{"base_url": "http://localhost:8081", "retries": 3}',
            'CFG_LOG_LEVEL' => 'info',
            'WORKERS' => '4',
        ], SidecarCredentials::envFromWorkstationAppService($service));
    }

    /**
     * ifmeorg/ifme's dev compose points bundler at its own volume; carried to the Rails build, which installed its gems
     * elsewhere, the app restarted on `bundler: command not found: puma`.
     */
    public function test_env_from_workstation_app_service_leaves_toolchain_paths_to_the_build(): void
    {
        $service = ['environment' => [
            'BUNDLE_PATH=/bundle/vendor',
            'GEM_HOME=/bundle',
            'path=/workstation/bin',
            'NODE_PATH=/app/client/node_modules',
            'PSQL_HOST=db',
        ]];

        $this->assertSame(['PSQL_HOST' => 'db'], SidecarCredentials::envFromWorkstationAppService($service));
    }

    public function test_published_secrets_in_flags_a_literal_secret_like_key(): void
    {
        $service = ['environment' => [
            'APP_SECRET' => '94bad46abe2c1d9f',
            'LOG_LEVEL' => 'debug',
            'JWT_SECRET' => '${JWT_SECRET:?set it}',
        ]];

        // Only the literal: a reference and a non-secret key are left alone.
        $this->assertSame(['APP_SECRET'], SidecarCredentials::publishedSecretsIn($service));
    }

    public function test_published_secrets_in_is_empty_with_nothing_secret_like(): void
    {
        $service = ['environment' => ['CONFIGURATION_FROM' => 'env:CFG', 'WORKERS' => 4]];

        $this->assertSame([], SidecarCredentials::publishedSecretsIn($service));
    }

    public function test_env_from_workstation_app_service_reads_the_list_form(): void
    {
        $service = ['environment' => ['CONFIGURATION_FROM=env:CFG', 'HOST=' . TestNetwork::ANY, 'PASSTHROUGH', 'CFG_A=${A:-x}']];

        $this->assertSame(
            ['CONFIGURATION_FROM' => 'env:CFG', 'CFG_A' => 'x'],
            SidecarCredentials::envFromWorkstationAppService($service)
        );
    }

    public function test_a_required_secret_is_generated_the_way_compose_placeholders_generates_it(): void
    {
        // Only credentials are invented; a required hostname is left out so
        // the app says what it needs instead of starting pointed at nothing.
        $service = ['environment' => [
            'JWT_SECRET' => '${JWT_SECRET:?JWT_SECRET must be set}',
            'API_HOST' => '${API_HOST:?set the host}',
        ]];

        $this->assertSame(
            ['JWT_SECRET' => ComposePlaceholders::generatedSecret('JWT_SECRET', 'seed')],
            SidecarCredentials::envFromWorkstationAppService($service, 'seed')
        );
        $this->assertSame([], SidecarCredentials::envFromWorkstationAppService($service));
    }

    public function test_a_sidecars_required_secret_matches_the_harvested_one(): void
    {
        $sidecar = SidecarCredentials::withRequiredSecrets(
            ['POSTGRES_PASSWORD=${DB_PASSWORD:?required}', 'POSTGRES_USER=app'],
            'seed'
        );
        $app = SidecarCredentials::envFromWorkstationAppService(
            ['environment' => ['DB_PASSWORD' => '${DB_PASSWORD:?required}']],
            'seed'
        );

        $this->assertSame($app['DB_PASSWORD'], $sidecar['POSTGRES_PASSWORD']);
        $this->assertSame('app', $sidecar['POSTGRES_USER']);
        // Nothing to settle: the environment is handed back in its own form.
        $this->assertSame(['A=1'], SidecarCredentials::withRequiredSecrets(['A=1'], 'seed'));
    }

    public function test_environment_map_normalises_list_and_mapping_forms(): void
    {
        $this->assertSame(
            ['A' => '1', 'B' => '2'],
            SidecarCredentials::environmentMap(['A=1', 'B=2'])
        );
        $this->assertSame(
            ['A' => '1', 'B' => '2'],
            SidecarCredentials::environmentMap(['A' => '1', 'B' => 2])
        );
        $this->assertSame([], SidecarCredentials::environmentMap(null));
        $this->assertSame([], SidecarCredentials::environmentMap('not-an-array'));
    }
}
