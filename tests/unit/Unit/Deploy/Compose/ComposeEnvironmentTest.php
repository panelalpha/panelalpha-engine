<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeEnvironment;
use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Platform\Runtime\Php\PhpEnvironment;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\TestNetwork;

/**
 * What an account may set on the environment its own application runs with: compose's `environment:` block outranks
 * `.env`, so `env_vars` must reach it too (e.g. `APP_ENV=prod` for a Symfony app on the `php` platform).
 */
class ComposeEnvironmentTest extends TestCase
{
    public function test_the_account_outranks_what_the_platform_generated(): void
    {
        $decision = ComposeEnvironment::layer(
            ['env' => PhpEnvironment::for([], null, false)],
            [],
            ['APP_ENV' => 'prod']
        );

        $this->assertSame('prod', $decision['env']['APP_ENV']);
        $this->assertSame('stderr', $decision['env']['LOG_CHANNEL'], 'the rest of the platform env survives');
    }

    public function test_the_app_config_outranks_the_platform_and_the_account_outranks_it(): void
    {
        $decision = ComposeEnvironment::layer(
            ['env' => ['APP_ENV' => 'production', 'LOG_LEVEL' => 'warning']],
            ['APP_ENV' => 'prod', 'LOG_LEVEL' => 'notice'],
            ['LOG_LEVEL' => 'debug']
        );

        $this->assertSame('prod', $decision['env']['APP_ENV'], 'the app config had the only word on it');
        $this->assertSame('debug', $decision['env']['LOG_LEVEL'], 'the account had the last word');
    }

    /**
     * An empty field in the panel means "keep what the project shipped", which
     * is the rule ProjectEnvironment already applies to the same values on
     * their way into .env. An app config is a file its author wrote, so an empty
     * string there is a value.
     */
    public function test_an_empty_account_value_keeps_the_generated_one(): void
    {
        $decision = ComposeEnvironment::layer(
            ['env' => ['APP_ENV' => 'production']],
            [],
            ['APP_ENV' => '']
        );

        $this->assertSame('production', $decision['env']['APP_ENV']);
    }

    /**
     * github.com/themarshallproject/klaxon with `DATABASE_URL=postgres://…@localhost/klaxon` set on the account: the
     * engine started a Postgres as `db` for that value and pointed the generated env at it, and the account's literal
     * localhost, laid over it, made the release connect to its own container and be refused.
     */
    public function test_an_account_url_the_engine_moved_to_its_companion_keeps_the_companion(): void
    {
        $account = ['DATABASE_URL' => 'postgres://klaxon:secret@localhost/klaxon', 'SECRET_KEY_BASE' => 'kept'];
        $decision = ['env' => ['DATABASE_URL' => 'postgres://klaxon:secret@db:5432/klaxon', 'DB_HOST' => 'db']];

        $this->assertSame(['DATABASE_URL'], ComposeEnvironment::movedToSidecars($decision, $account));
        $layered = ComposeEnvironment::layer($decision, [], $account);

        $this->assertSame('postgres://klaxon:secret@db:5432/klaxon', $layered['env']['DATABASE_URL']);
        $this->assertSame('kept', $layered['env']['SECRET_KEY_BASE'], 'the rest of the account still outranks');
    }

    /** With no companion for it, a localhost address is the account's to set, as before. */
    public function test_an_account_url_with_no_companion_still_outranks(): void
    {
        $account = ['DATABASE_URL' => 'postgres://klaxon:secret@localhost/klaxon'];

        $this->assertSame([], ComposeEnvironment::movedToSidecars(['env' => []], $account));
        $this->assertSame(
            'postgres://klaxon:secret@localhost/klaxon',
            ComposeEnvironment::layer(['env' => ['DATABASE_URL' => 'postgres://other:x@db:5432/other']], [], $account)['env']['DATABASE_URL']
        );
    }

    public function test_an_empty_app_config_value_is_a_value(): void
    {
        $decision = ComposeEnvironment::layer(
            ['env' => ['LOG_CHANNEL' => 'stderr']],
            ['LOG_CHANNEL' => ''],
            []
        );

        $this->assertSame('', $decision['env']['LOG_CHANNEL']);
    }

    /**
     * PA_DOCROOT is read by the generated Apache config and PA_DEPLOY_PHASE
     * decides install from upgrade; an account that moved either would get a
     * container that misbehaves with nothing in the log to say why.
     */
    public function test_the_entrypoints_own_variables_are_not_overridable(): void
    {
        $decision = ComposeEnvironment::layer(
            ['env' => ['PA_DOCROOT' => '/app/public', 'PA_DEPLOY_PHASE' => 'install']],
            ['PA_DOCROOT' => '/app'],
            ['PA_DEPLOY_PHASE' => 'upgrade']
        );

        $this->assertSame('/app/public', $decision['env']['PA_DOCROOT']);
        $this->assertSame('install', $decision['env']['PA_DEPLOY_PHASE']);
    }

    /**
     * These name the port compose publishes and the health check probes. An
     * account that moved them would get a container nothing can reach.
     */
    public function test_the_published_port_is_not_overridable(): void
    {
        $decision = ComposeEnvironment::layer(
            ['env' => []],
            [],
            ['PORT' => '9000', 'HOST' => TestNetwork::LOOPBACK, 'HOSTNAME' => 'localhost', 'DB_PASSWORD' => 'theirs']
        );

        $this->assertSame(['DB_PASSWORD' => 'theirs'], $decision['env']);
    }

    /**
     * `PATH=/x-bin:$PATH` reached `environment:` as `/x-bin:$$PATH`, which Compose keeps literal: the image's own path
     * was gone and the app crash-looped on `nginx: not found`. The app config still sets it.
     */
    public function test_the_account_does_not_replace_the_images_path(): void
    {
        $decision = ComposeEnvironment::layer(
            ['env' => ['APP_ENV' => 'production']],
            [],
            ['PATH' => '/x-bin:$PATH', 'APP_ENV' => 'staging']
        );

        $this->assertSame(['APP_ENV' => 'staging'], $decision['env']);
        $this->assertTrue(ComposeEnvironment::isReservedForAccount('PATH'));
        $this->assertFalse(ComposeEnvironment::isReserved('PATH'));
        $this->assertSame(
            '/app/bin:/usr/bin',
            ComposeEnvironment::layer(['env' => []], ['PATH' => '/app/bin:/usr/bin'], [])['env']['PATH']
        );
    }

    public function test_a_decision_with_nothing_to_override_is_untouched(): void
    {
        $decision = ['env' => null, 'image' => 'nginx:alpine'];

        $this->assertSame($decision, ComposeEnvironment::layer($decision, [], []));
    }

    public function test_the_override_reaches_the_generated_compose_file(): void
    {
        $yaml = DeployCompose::framework(
            ComposeEnvironment::layer(
                ['runtime' => 'php', 'image' => 'php:8.4-apache', 'env' => ['APP_ENV' => 'production']],
                [],
                ['APP_ENV' => 'prod']
            ),
            8000,
            'https://phpapp.example.test'
        );

        $environment = Yaml::parse($yaml)['services']['app']['environment'];

        $this->assertSame('prod', $environment['APP_ENV']);
        $this->assertSame('8000', $environment['PORT'], 'the engine still names the port it publishes');
    }

    public function test_a_dollar_in_an_account_value_is_kept_literal_by_compose(): void
    {
        $yaml = DeployCompose::framework(
            ComposeEnvironment::layer(
                ['runtime' => 'php', 'image' => 'php:8.4-apache', 'env' => ['TZ' => '${TZ:-UTC}']],
                [],
                ['DB_PASSWORD' => 'pa$word', 'DSN' => 'mysql://u:${x}@db/app']
            ),
            8000,
            'https://phpapp.example.test'
        );

        $environment = Yaml::parse($yaml)['services']['app']['environment'];

        $this->assertSame('pa$$word', $environment['DB_PASSWORD']);
        $this->assertSame('mysql://u:$${x}@db/app', $environment['DSN']);
        $this->assertSame('${TZ:-UTC}', $environment['TZ'], 'what the platform generated is not the account\'s to escape');
    }

    /**
     * A recipe's `${PA_PUBLIC_HOST}` reached the generated compose
     * literally and Compose interpolated it to ''.
     */
    public function test_the_public_address_placeholders_are_resolved_for_a_generated_compose(): void
    {
        $decision = ComposeEnvironment::withPublicAddress(
            ['env' => [
                'SESSION_DOMAIN' => '${PA_PUBLIC_HOST}',
                'SANCTUM_STATEFUL_DOMAINS' => '${PA_PUBLIC_HOST},localhost',
                'MAIL_LINK' => '${PA_PUBLIC_URL:-http://localhost}/mail',
                'APP_ENV' => 'production',
            ]],
            'https://crater.example.test/'
        );

        $environment = Yaml::parse(DeployCompose::framework($decision, 8000, 'https://crater.example.test'))['services']['app']['environment'];

        $this->assertSame('crater.example.test', $environment['SESSION_DOMAIN']);
        $this->assertSame('crater.example.test,localhost', $environment['SANCTUM_STATEFUL_DOMAINS']);
        $this->assertSame('https://crater.example.test/mail', $environment['MAIL_LINK']);
        $this->assertSame('production', $environment['APP_ENV']);
    }

    public function test_without_a_public_url_the_env_is_left_alone(): void
    {
        $decision = ['env' => ['SESSION_DOMAIN' => '${PA_PUBLIC_HOST}']];

        $this->assertSame($decision, ComposeEnvironment::withPublicAddress($decision, null));
        $this->assertSame(['runtime' => 'php'], ComposeEnvironment::withPublicAddress(['runtime' => 'php'], 'https://a.test'));
    }
}
