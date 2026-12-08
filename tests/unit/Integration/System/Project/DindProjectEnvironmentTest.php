<?php

namespace Tests\Integration\System\Project;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\Compose\ComposePlaceholders;
use App\Lib\Deploy\EnvFile;
use App\Models\User as ModelsUser;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\TestNetwork;
use Tests\TestCase;

class DindProjectEnvironmentTest extends TestCase
{
    private string $tmpRoot;
    private string $homeRoot;
    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');

        $this->tmpRoot = sys_get_temp_dir() . '/pa-dind-env-' . bin2hex(random_bytes(4));
        $this->homeRoot = $this->tmpRoot . '/home';
        $this->projectDir = $this->homeRoot . '/alice/project';
        mkdir($this->projectDir, 0777, true);
        mkdir($this->tmpRoot . '/users/alice', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpRoot);
        parent::tearDown();
    }

    public function test_apply_writes_env_from_example_and_fills_blank_app_key(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "APP_NAME=Demo\nAPP_KEY=\nAPP_DEBUG=true\n");

        $model = $this->dindModel();
        $this->dind($model)->applyProjectEnvVars();

        $this->assertFileExists($this->projectDir . '/.env.default');
        $this->assertFileExists($this->projectDir . '/.env');

        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame('Demo', $env['APP_NAME']);
        $this->assertNotSame('', $env['APP_KEY']);
        $this->assertStringStartsWith('base64:', $env['APP_KEY']);
        $this->assertFalse($model->usedCustomEnvVars());
    }

    /** LinkAce ships no .env.example: key:generate found no APP_KEY line to fill. */
    public function test_a_laravel_project_without_a_template_gets_an_app_key_line(): void
    {
        $model = $this->dindModel(['deploy_strategy' => 'laravel']);
        $this->forcedEnvironment($model, tracked: false)->apply();
        $first = $this->vars((string) file_get_contents($this->projectDir . '/.env'))['APP_KEY'] ?? '';

        $this->assertStringStartsWith('base64:', $first);
        $this->assertSame(32, strlen(base64_decode(substr($first, 7))));

        // A reclone lands here again: the same key, not a new one.
        unlink($this->projectDir . '/.env');
        $this->forcedEnvironment($model, tracked: false)->apply();
        $this->assertSame($first, $this->vars((string) file_get_contents($this->projectDir . '/.env'))['APP_KEY']);
    }

    public function test_a_laravel_template_without_the_line_and_a_blank_untracked_env_get_one(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "APP_NAME=Demo\n");
        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'laravel']), tracked: false)->apply();
        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame('Demo', $env['APP_NAME']);
        $this->assertStringStartsWith('base64:', $env['APP_KEY']);

        // An archive's .env left from a deploy before this fix: empty, untracked.
        file_put_contents($this->projectDir . '/.env', "APP_KEY=\n");
        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'laravel']), tracked: false)->apply();
        $this->assertSame($env['APP_KEY'], $this->vars((string) file_get_contents($this->projectDir . '/.env'))['APP_KEY']);
    }

    public function test_an_app_key_line_is_left_alone_where_it_is_not_ours(): void
    {
        // A key the project's .env already has.
        file_put_contents($this->projectDir . '/.env', "APP_KEY=base64:mine\n");
        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'laravel']), tracked: false)->apply();
        $this->assertSame("APP_KEY=base64:mine\n", file_get_contents($this->projectDir . '/.env'));

        // A .env the repository tracks.
        file_put_contents($this->projectDir . '/.env', "APP_NAME=Tracked\n");
        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'laravel']), tracked: true)->apply();
        $this->assertSame("APP_NAME=Tracked\n", file_get_contents($this->projectDir . '/.env'));

        // Not Laravel.
        unlink($this->projectDir . '/.env');
        file_put_contents($this->projectDir . '/.env.example', "APP_NAME=Demo\n");
        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'php']), tracked: false)->apply();
        $this->assertArrayNotHasKey('APP_KEY', $this->vars((string) file_get_contents($this->projectDir . '/.env')));

        // The account's own key wins.
        unlink($this->projectDir . '/.env');
        $model = $this->dindModel(['deploy_strategy' => 'laravel', 'env_vars' => ['APP_KEY' => 'base64:account']]);
        $this->forcedEnvironment($model, tracked: false)->apply();
        $this->assertSame('base64:account', $this->vars((string) file_get_contents($this->projectDir . '/.env'))['APP_KEY']);
    }

    /** Lovable apps commit a .env with their VITE_ keys only; the server's JWT_SECRET is in .env.example alone. */
    public function test_the_secrets_a_committed_env_leaves_out_are_generated(): void
    {
        $committed = "VITE_SUPABASE_URL=https://abc.supabase.co\n";
        $example = "PORT=3000\nJWT_SECRET=change-this-to-a-secure-random-string\nSESSION_SECRET=s3cr3t-from-the-readme\n"
            . "STRIPE_SECRET_KEY=sk_test_x\nDATABASE_URL=postgres://localhost/app\nVITE_SUPABASE_URL=\nNODE_ENV=production\n";
        foreach ([false, true] as $tracked) {
            file_put_contents($this->projectDir . '/.env', $committed);
            file_put_contents($this->projectDir . '/.env.example', $example);
            @unlink($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES);

            $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'express']), $tracked)->apply();
            $added = $this->vars((string) file_get_contents($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES));

            $this->assertSame($committed, file_get_contents($this->projectDir . '/.env'));
            $this->assertSame(['JWT_SECRET', 'SESSION_SECRET'], array_keys($added));
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32,}$/', $added['JWT_SECRET']);
            $this->assertNotSame('s3cr3t-from-the-readme', $added['SESSION_SECRET']);
        }

        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'express']), false)->apply();
        $this->assertSame($added['JWT_SECRET'], $this->vars((string) file_get_contents($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES))['JWT_SECRET']);
    }

    public function test_the_account_and_a_projects_own_compose_file_keep_their_env(): void
    {
        file_put_contents($this->projectDir . '/.env', "A=1\n");
        file_put_contents($this->projectDir . '/.env.example', "A=1\nJWT_SECRET=changeme\n");

        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'express', 'env_vars' => ['JWT_SECRET' => 'mine']]), false)->apply();
        $this->assertSame('mine', $this->vars((string) file_get_contents($this->projectDir . '/.env'))['JWT_SECRET']);
        $this->assertFileDoesNotExist($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES);

        file_put_contents($this->projectDir . '/.env', "A=1\n");
        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'compose']), false)->apply();
        $this->assertFileDoesNotExist($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES);
    }

    public function test_a_utf16_example_is_read_as_text(): void
    {
        // DumbPad ships .env.example as UTF-16LE with a BOM and CRLF; copied
        // byte for byte, compose refused `.env` on "\x00".
        $utf16 = "\xFF\xFE" . mb_convert_encoding("# DumbPad\r\nPORT=3000\r\n\r\nDUMBPAD_PIN=\r\n", 'UTF-16LE', 'UTF-8');
        file_put_contents($this->projectDir . '/.env.example', $utf16);

        $this->dind($this->dindModel())->applyProjectEnvVars();

        $contents = (string) file_get_contents($this->projectDir . '/.env');
        $this->assertStringNotContainsString("\0", $contents);
        $this->assertSame('3000', $this->vars($contents)['PORT']);
    }

    public function test_apply_comments_out_example_lines_compose_would_refuse(): void
    {
        // saltcorn: a .env.example meant to be `source`d.
        file_put_contents(
            $this->projectDir . '/.env.example',
            "unset DATABASE_URL SQLITE_FILEPATH\nexport SALTCORN_SESSION_SECRET='hrh64b45b3'\n"
        );

        $model = $this->dindModel(['env_vars' => ['EXTRA' => '1']]);
        $this->dind($model)->applyProjectEnvVars();

        foreach (['.env.default', '.env'] as $file) {
            $contents = (string) file_get_contents($this->projectDir . '/' . $file);
            $this->assertStringContainsString("# unset DATABASE_URL SQLITE_FILEPATH\n", $contents, $file);
            $this->assertSame([], EnvFile::withoutComposeRejectedLines($contents)[1], $file);
        }
        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame('hrh64b45b3', $env['SALTCORN_SESSION_SECRET']);
        $this->assertSame('1', $env['EXTRA']);
    }

    /**
     * SmartSchoolAI/ai-to-pptx commits a `.env` with INI `;` comments. Compose refuses the file ("unexpected character
     * \";\" in variable name") and no recipe starts; Next.js, which reads it at build time, skips those lines.
     */
    private const INI_COMMENTED_ENV = "; \u{53D1}\u{5E03}\u{7248}\u{672C}\n; APP_URL = '/api/'\n\n; local\nAPP_URL = \"http://localhost:80/api/\"\nlogoUrl = '/images/logo.png'\n";

    public function test_a_tracked_env_compose_refuses_is_read_through_a_copy_and_left_as_committed(): void
    {
        file_put_contents($this->projectDir . '/.env', self::INI_COMMENTED_ENV);
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, <<<'YAML'
        services:
          app:
            image: acme/app
            env_file: .env
          worker:
            image: acme/app
            env_file:
              - path: ./.env
                required: false
          db:
            image: mariadb
            env_file: .env.db
        YAML);

        $model = $this->dindModel(['env_vars' => ['EXTRA' => '1']]);
        $environment = $this->forcedEnvironment($model, tracked: true);
        $logger = DeployLogger::start('alice');
        try {
            $environment->apply();
            $lines = array_column($logger->read()['lines'], 'msg');
        } finally {
            $logger->finish(DeployLogger::STATUS_SUCCESS);
            DeployLogger::deleteUserLogs('alice');
        }

        $this->assertSame(self::INI_COMMENTED_ENV, file_get_contents($this->projectDir . '/.env'));
        $copyPath = $this->projectDir . '/' . EngineArtifacts::ENV_COMPOSE;
        $copy = (string) file_get_contents($copyPath);
        $this->assertSame([], EnvFile::withoutComposeRejectedLines($copy)[1]);
        $this->assertStringStartsWith("# ; ", $copy);
        $this->assertSame('http://localhost:80/api/', $this->vars($copy)['APP_URL']);
        $this->assertSame('600', sprintf('%o', fileperms($copyPath) & 0777));

        $compose = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        $this->assertSame([EngineArtifacts::ENV_COMPOSE, EngineArtifacts::ENV_OVERRIDES], $compose['services']['app']['env_file']);
        $this->assertSame(
            [['path' => EngineArtifacts::ENV_COMPOSE, 'required' => false], EngineArtifacts::ENV_OVERRIDES],
            $compose['services']['worker']['env_file']
        );
        $this->assertSame('.env.db', $compose['services']['db']['env_file']);
        $this->assertSame(
            [$copyPath, $this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES],
            (new Dind\Paths($this->dind($model)))->envFiles()
        );
        $this->assertStringContainsString(
            'Commented out .env line(s) 1, 2, 4 in ' . EngineArtifacts::ENV_COMPOSE,
            implode("\n", $lines)
        );

        // Applied again, as on an env var change: the run file is not renamed twice and the overrides stay attached.
        $environment->apply();
        $compose = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        $this->assertSame([EngineArtifacts::ENV_COMPOSE, EngineArtifacts::ENV_OVERRIDES], $compose['services']['app']['env_file']);

        // A later commit fixes .env: Compose reads it again and the copy goes.
        file_put_contents($this->projectDir . '/.env', "APP_URL=http://localhost/api/\n");
        $environment->apply();
        $this->assertFileDoesNotExist($copyPath);
        $compose = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        $this->assertSame(['.env', EngineArtifacts::ENV_OVERRIDES], $compose['services']['app']['env_file']);
        $this->assertSame([['path' => '.env', 'required' => false], EngineArtifacts::ENV_OVERRIDES], $compose['services']['worker']['env_file']);
    }

    public function test_an_untracked_env_compose_refuses_has_those_lines_commented_out(): void
    {
        file_put_contents($this->projectDir . '/.env', self::INI_COMMENTED_ENV);
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, <<<'YAML'
        services:
          app:
            image: acme/app
            env_file: .env
        YAML);

        $model = $this->dindModel();
        $this->dind($model)->applyProjectEnvVars();

        $env = (string) file_get_contents($this->projectDir . '/.env');
        $this->assertSame([], EnvFile::withoutComposeRejectedLines($env)[1]);
        $this->assertStringContainsString("# ; APP_URL = '/api/'\n", $env);
        $this->assertSame('http://localhost:80/api/', $this->vars($env)['APP_URL']);
        $this->assertFileDoesNotExist($this->projectDir . '/' . EngineArtifacts::ENV_COMPOSE);
        $compose = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        $this->assertSame('.env', $compose['services']['app']['env_file']);
    }

    public function test_apply_merges_non_empty_overrides_onto_example_base(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "APP_NAME=Demo\nAPP_KEY=\n");

        $model = $this->dindModel(['env_vars' => ['APP_NAME' => 'Custom', 'EMPTY' => '']]);
        $this->dind($model)->applyProjectEnvVars();

        $default = $this->vars((string) file_get_contents($this->projectDir . '/.env.default'));
        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));

        $this->assertSame('Demo', $default['APP_NAME']);
        $this->assertSame('Custom', $env['APP_NAME']);
        $this->assertArrayNotHasKey('EMPTY', $env);
        $this->assertTrue($model->usedCustomEnvVars());
    }

    /**
     * An archive project keeps ~/project, and its .env, across redeploys: an
     * env var removed since the last deploy must leave .env too, back to the
     * base value or out entirely, while the ones still set and the file's own
     * lines stay.
     */
    public function test_a_removed_env_var_leaves_an_env_that_survives_redeploys(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "APP_NAME=Demo\nMODE=base\n");
        $model = $this->dindModel(['env_vars' => ['MODE' => 'custom', 'TOREMOVE' => 'keepme-1', 'KEEPME' => 'stay']]);
        $this->forcedEnvironment($model, tracked: false)->apply();
        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame(['custom', 'keepme-1', 'stay'], [$env['MODE'], $env['TOREMOVE'], $env['KEEPME']]);

        // No reclone: the archive's directory, with an edit the operator made in place.
        file_put_contents($this->projectDir . '/.env', "EDITED=1\n", FILE_APPEND);
        $model->setDetails(['env_vars' => ['KEEPME' => 'stay']]);
        $this->forcedEnvironment($model, tracked: false)->apply();

        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        // Re-merged after the base, so KEEPME moves to the end: order is not the point.
        $this->assertEquals(['APP_NAME' => 'Demo', 'MODE' => 'base', 'KEEPME' => 'stay', 'EDITED' => '1'], $env);
        $default = $this->vars((string) file_get_contents($this->projectDir . '/.env.default'));
        $this->assertSame(['APP_NAME' => 'Demo', 'MODE' => 'base', 'EDITED' => '1'], $default);

        $model->setDetails(['env_vars' => []]);
        $this->forcedEnvironment($model, tracked: false)->apply();
        $this->assertSame(
            ['APP_NAME' => 'Demo', 'MODE' => 'base', 'EDITED' => '1'],
            $this->vars((string) file_get_contents($this->projectDir . '/.env'))
        );
    }

    /**
     * Every deploy re-clones ~/project, so the key written from
     * .env.example has to be the same one each time or every session dies.
     */
    public function test_a_redeploy_from_env_example_keeps_the_same_app_key(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "APP_NAME=Demo\nAPP_KEY=\n");
        $this->dind($this->dindModel())->applyProjectEnvVars();
        $first = $this->vars((string) file_get_contents($this->projectDir . '/.env'))['APP_KEY'];

        $this->reclone("APP_NAME=Demo\nAPP_KEY=\n");
        $this->dind($this->dindModel())->applyProjectEnvVars();
        $second = $this->vars((string) file_get_contents($this->projectDir . '/.env'))['APP_KEY'];

        $this->assertSame($first, $second);
        $this->assertSame(32, strlen((string) base64_decode(substr($first, 7), true)));
        // The value a compose project's APP_KEY placeholder already gets.
        $seed = hash_hmac('sha256', 'compose-placeholders:alice', (string) config('app.key'));
        $this->assertSame(ComposePlaceholders::publishedSecret('APP_KEY', $seed), $first);
    }

    public function test_two_accounts_from_the_same_template_get_different_keys(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "APP_KEY=\n");
        mkdir($this->homeRoot . '/bob/project', 0777, true);
        mkdir($this->tmpRoot . '/users/bob', 0777, true);
        file_put_contents($this->homeRoot . '/bob/project/.env.example', "APP_KEY=\n");

        $this->dind($this->dindModel())->applyProjectEnvVars();
        $this->dind($this->dindModel([], 'bob'))->applyProjectEnvVars();

        $this->assertNotSame(
            $this->vars((string) file_get_contents($this->projectDir . '/.env'))['APP_KEY'],
            $this->vars((string) file_get_contents($this->homeRoot . '/bob/project/.env'))['APP_KEY']
        );
    }

    /** A key set in the panel is the account's answer and outranks the derived one. */
    public function test_an_app_key_set_in_the_panel_still_wins(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "APP_KEY=SomeRandomString\n");
        $mine = 'base64:' . base64_encode(str_repeat('m', 32));

        $this->dind($this->dindModel(['env_vars' => ['APP_KEY' => $mine]]))->applyProjectEnvVars();

        $this->assertSame($mine, $this->vars((string) file_get_contents($this->projectDir . '/.env'))['APP_KEY']);
    }

    /** A .env already in the checkout (a prepare hook wrote it) keeps its key. */
    public function test_an_env_written_before_apply_keeps_its_key(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "APP_KEY=\n");
        file_put_contents($this->projectDir . '/.env', "APP_KEY=base64:kept\n");

        $this->dind($this->dindModel())->applyProjectEnvVars();

        $this->assertSame('base64:kept', $this->vars((string) file_get_contents($this->projectDir . '/.env'))['APP_KEY']);
    }

    /**
     * Plainpad (app_root: server) restores its own key into server/.env in the
     * install stage. That only works while the root .env, the env_file, names
     * no APP_KEY for the container to hold instead.
     */
    public function test_an_app_root_layout_puts_no_app_key_in_the_container_env(): void
    {
        mkdir($this->projectDir . '/server');
        file_put_contents($this->projectDir . '/server/.env.example', "APP_NAME=Plainpad\nAPP_KEY={KEY}\n");
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, "services:\n  app:\n    image: php:8-cli\n    env_file:\n      - .env\n");

        $this->dind($this->dindModel())->applyProjectEnvVars();

        $this->assertSame('', file_get_contents($this->projectDir . '/.env'));
        $this->assertFileExists($this->projectDir . '/server/.env');
    }

    public function test_apply_creates_the_env_file_a_generated_run_file_names(): void
    {
        // A PHP-plain archive: no .env, no .env.example, no compose file of its own.
        // The engine's run file still names `.env`, and compose refuses to start without it.
        file_put_contents(
            $this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE,
            "services:
  app:
    image: php:8-cli
    env_file:
      - .env
"
        );

        $this->dind($this->dindModel())->applyProjectEnvVars();

        $this->assertFileExists($this->projectDir . '/.env');
        $this->assertSame('', file_get_contents($this->projectDir . '/.env'));
    }

    /**
     * A nested .env.example gets the root copy's secrets rule. Plainpad's
     * Laravel API is server/ (its app_root) and its template ships
     * APP_KEY={KEY}; a well-known signing key is replaced the same way.
     */
    public function test_a_nested_env_example_does_not_keep_its_published_secrets(): void
    {
        mkdir($this->projectDir . '/server');
        file_put_contents(
            $this->projectDir . '/server/.env.example',
            "APP_NAME=Plainpad\nAPP_KEY={KEY}\nSECRET_KEY=changeme\nDB_HOST=" . TestNetwork::LOOPBACK . "\n"
        );

        $dind = $this->dind($this->dindModel());
        $dind->applyProjectEnvVars();

        $env = $this->vars((string) file_get_contents($this->projectDir . '/server/.env'));
        $this->assertStringStartsWith('base64:', $env['APP_KEY']);
        $this->assertSame(32, strlen((string) base64_decode(substr($env['APP_KEY'], 7), true)));
        // Seeded like the root copy, so a redeploy keeps the key.
        $this->assertSame(
            ComposePlaceholders::publishedSecret('APP_KEY', $dind->strategy()->secrets()->for('compose-placeholders')),
            $env['APP_KEY']
        );
        $this->assertNotSame('changeme', $env['SECRET_KEY']);
        $this->assertNotSame('', $env['SECRET_KEY']);
        $this->assertSame('Plainpad', $env['APP_NAME']);
        $this->assertSame(TestNetwork::LOOPBACK, $env['DB_HOST']);
    }

    /**
     * A PHP project's frontend compiles before the env stage. TuraIDC's site package asserts
     * VITE_CONSOLE_SITE_URL, which its own frontend-user-v3-www/.env.example sets: the nested
     * copies come first, the root .env is still made from its template by apply().
     */
    public function test_nested_copies_for_a_build_leave_the_root_env_to_apply(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "APP_NAME=Root\n");
        mkdir($this->projectDir . '/www');
        file_put_contents($this->projectDir . '/www/.env.example', "VITE_CONSOLE_SITE_URL=http://localhost:5173/console\n");

        $dind = $this->dind($this->dindModel());
        $dind->environment()->materializeNestedEnvExamplesForBuild($this->projectDir, null);

        $this->assertSame(
            'http://localhost:5173/console',
            $this->vars((string) file_get_contents($this->projectDir . '/www/.env'))['VITE_CONSOLE_SITE_URL']
        );
        $this->assertFileDoesNotExist($this->projectDir . '/.env');

        file_put_contents($this->projectDir . '/www/.env', "VITE_CONSOLE_SITE_URL=https://console.example.test\n");
        $dind->applyProjectEnvVars();

        $this->assertSame('Root', $this->vars((string) file_get_contents($this->projectDir . '/.env'))['APP_NAME']);
        $this->assertSame("VITE_CONSOLE_SITE_URL=https://console.example.test\n", file_get_contents($this->projectDir . '/www/.env'));
    }

    /**
     * Ignidash: compose starts `convex-init` from `env_file: .env.local`, the repository ships its stack
     * template as the file to copy there, and the initializer refuses a blank BETTER_AUTH_SECRET -- an
     * empty `.env.local` failed the whole deploy before the app was ever started.
     */
    public function test_a_compose_env_file_from_a_stack_template_gets_its_blank_secrets(): void
    {
        file_put_contents(
            $this->projectDir.'/.env.selfhost.example',
            "# Copy this file to .env.local\nSELF_HOSTED=true\nBETTER_AUTH_SECRET=\n"
        );
        file_put_contents(
            $this->projectDir.'/docker-compose.yml',
            "services:\n  convex-init:\n    image: acme/convex-init\n    env_file:\n      - .env.local\n"
        );

        $this->dind($this->dindModel(['deploy_strategy' => 'compose']))->applyProjectEnvVars();

        $env = $this->vars((string) file_get_contents($this->projectDir.'/.env.local'));
        $this->assertSame('true', $env['SELF_HOSTED']);
        $this->assertGreaterThanOrEqual(32, strlen((string) $env['BETTER_AUTH_SECRET']));
    }

    /** A nested file copied from a real .env (not a template) is left exactly as it is. */
    public function test_a_nested_copy_of_a_real_env_is_not_rewritten(): void
    {
        file_put_contents($this->projectDir . '/.env', "APP_KEY=base64:theirs\nSECRET_KEY=changeme\n");
        file_put_contents($this->projectDir . '/package.json', '{"scripts":{"dev":"next dev --env-file=.env.local"}}');

        $this->dind($this->dindModel())->applyProjectEnvVars();

        $this->assertSame(
            "APP_KEY=base64:theirs\nSECRET_KEY=changeme\n",
            file_get_contents($this->projectDir . '/.env.local')
        );
        $this->assertSame("APP_KEY=base64:theirs\nSECRET_KEY=changeme\n", file_get_contents($this->projectDir . '/.env'));
    }

    /**
     * ADR-0001 D3: a tracked `.env` is the client's. The overrides go to
     * `.env.panelalpha` instead, attached only to the service whose own
     * `env_file` already loads `.env` -- not the database sidecar, which
     * never did.
     */
    public function test_tracked_env_stays_untouched_and_overrides_go_to_env_panelalpha(): void
    {
        $envContents = "APP_NAME=Demo\nAPP_KEY=base64:committedbytheclient\n";
        file_put_contents($this->projectDir . '/.env', $envContents);
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, <<<'YAML'
        services:
          app:
            image: acme/app
            env_file: .env
          db:
            image: mariadb
            env_file: .env.db
        YAML);

        $model = $this->dindModel(['env_vars' => ['APP_NAME' => 'Custom']]);
        $this->forcedEnvironment($model, tracked: true)->apply();

        $this->assertSame($envContents, file_get_contents($this->projectDir . '/.env'));

        $overrides = $this->vars((string) file_get_contents(
            $this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES
        ));
        $this->assertSame('Custom', $overrides['APP_NAME']);

        $compose = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        $this->assertSame(['.env', EngineArtifacts::ENV_OVERRIDES], $compose['services']['app']['env_file']);
        $this->assertSame('.env.db', $compose['services']['db']['env_file']);
        $this->assertTrue($model->usedCustomEnvVars());
        $this->assertSame(['APP_NAME'], Dind\ProjectEnvironment::appliedKeys($model));
    }

    /** With no service loading `.env`, `.env.panelalpha` reaches nothing, so no key counts as applied. */
    public function test_tracked_overrides_no_service_loads_are_not_applied(): void
    {
        file_put_contents($this->projectDir . '/.env', "APP_NAME=Demo\n");
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, <<<'YAML'
        services:
          app:
            image: acme/app
        YAML);

        $model = $this->dindModel(['env_vars' => ['APP_NAME' => 'Custom']]);
        $this->forcedEnvironment($model, tracked: true)->apply();

        $this->assertSame([], Dind\ProjectEnvironment::appliedKeys($model));
    }

    /**
     * Saltcorn, Spoolman, OpenProject: a recipe's compose replaces the repository's, and its app service loads
     * `.env.panelalpha` in place of the `.env` seeded from the repository's `.env.example`. The env_vars go there
     * too, so they still reach the app, and `.env` keeps them for interpolation.
     */
    public function test_a_recipe_compose_gets_the_env_vars_in_env_panelalpha(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "PORT=3000\n");
        file_put_contents($this->projectDir . '/' . EngineArtifacts::APP_CONFIG_COMPOSE, "services:\n  app:\n    image: acme/app\n");
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, <<<'YAML'
        services:
          app:
            image: acme/app
            env_file:
              - ../.panelalpha/acme/app.env
              - path: .env.panelalpha
                required: false
        YAML);

        $model = $this->dindModel(['deploy_strategy' => 'compose', 'env_vars' => ['WORKERS' => '2']]);
        $this->forcedEnvironment($model, tracked: false)->apply();

        $engine = $this->vars((string) file_get_contents($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES));
        $this->assertSame('2', $engine['WORKERS']);
        $this->assertArrayNotHasKey('PORT', $engine);
        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame('2', $env['WORKERS']);

        $compose = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        $this->assertSame(
            ['../.panelalpha/acme/app.env', ['path' => EngineArtifacts::ENV_OVERRIDES, 'required' => false]],
            $compose['services']['app']['env_file']
        );
    }

    /** The repository's own compose file still gets its env_vars in `.env`, with no `.env.panelalpha`. */
    public function test_without_a_recipe_compose_untracked_env_vars_stay_in_env_only(): void
    {
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, "services:\n  app:\n    image: acme/app\n    env_file: .env\n");

        $model = $this->dindModel(['deploy_strategy' => 'compose', 'env_vars' => ['WORKERS' => '2']]);
        $this->forcedEnvironment($model, tracked: false)->apply();

        $this->assertSame('2', $this->vars((string) file_get_contents($this->projectDir . '/.env'))['WORKERS']);
        $engine = (string) @file_get_contents($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES);
        $this->assertArrayNotHasKey('WORKERS', $this->vars($engine));
    }

    /**
     * The pre-ADR-0001 behaviour: an untracked `.env` (or no git at all) is
     * still merged in place, and no `.env.panelalpha` is created.
     */
    public function test_untracked_env_is_merged_as_before(): void
    {
        file_put_contents($this->projectDir . '/.env', "APP_NAME=Demo\nAPP_KEY=base64:generated\n");
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, <<<'YAML'
        services:
          app:
            image: acme/app
            env_file: .env
        YAML);

        $model = $this->dindModel(['env_vars' => ['APP_NAME' => 'Custom']]);
        $this->forcedEnvironment($model, tracked: false)->apply();

        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame('Custom', $env['APP_NAME']);
        $this->assertFileDoesNotExist($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES);

        $compose = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        $this->assertSame('.env', $compose['services']['app']['env_file']);
        $this->assertSame(['APP_NAME'], Dind\ProjectEnvironment::appliedKeys($model));
    }

    /**
     * anchr: the app loads `.env` before the recipe's stored credentials, so a template's blank cannot replace them;
     * an env var the account set still has to win over both, so it is also loaded last.
     */
    public function test_overrides_also_go_after_a_recipe_env_file_that_follows_env(): void
    {
        file_put_contents($this->projectDir . '/.env', "ANCHR_DB_PASSWORD=\nANCHR_ALLOW_SIGNUP=true\n");
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, <<<'YAML'
        services:
          anchr:
            image: anchr
            env_file:
              - .env
              - ../.panelalpha/anchr/app.env
          mongo:
            image: mongo
            env_file:
              - ../.panelalpha/anchr/mongo.env
        YAML);

        $model = $this->dindModel(['env_vars' => ['ANCHR_ALLOW_SIGNUP' => 'false']]);
        $this->forcedEnvironment($model, tracked: false)->apply();

        $this->assertSame('false', $this->vars((string) file_get_contents($this->projectDir . '/.env'))['ANCHR_ALLOW_SIGNUP']);
        $overrides = $this->vars((string) file_get_contents($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES));
        $this->assertSame('false', $overrides['ANCHR_ALLOW_SIGNUP']);
        $compose = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        $this->assertSame(
            ['.env', '../.panelalpha/anchr/app.env', EngineArtifacts::ENV_OVERRIDES],
            $compose['services']['anchr']['env_file']
        );
        $this->assertSame(['../.panelalpha/anchr/mongo.env'], $compose['services']['mongo']['env_file']);
        $this->assertSame(['ANCHR_ALLOW_SIGNUP'], Dind\ProjectEnvironment::appliedKeys($model));
    }

    /** Nothing set by the account: the recipe's file after `.env` stays the last word. */
    public function test_no_overrides_leave_a_recipe_env_file_last(): void
    {
        file_put_contents($this->projectDir . '/.env', "ANCHR_DB_PASSWORD=\n");
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, <<<'YAML'
        services:
          anchr:
            image: anchr
            env_file:
              - .env
              - ../.panelalpha/anchr/app.env
        YAML);

        $this->forcedEnvironment($this->dindModel(), tracked: false)->apply();

        $this->assertFileDoesNotExist($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES);
        $compose = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        $this->assertSame(['.env', '../.panelalpha/anchr/app.env'], $compose['services']['anchr']['env_file']);
    }

    /**
     * Clearing every env_vars field is itself a redeploy: the next apply()
     * has to remove `.env.panelalpha` and detach it from the run file again,
     * not leave a stale override in force.
     */
    public function test_removing_all_env_vars_removes_env_panelalpha_and_its_env_file_entry(): void
    {
        file_put_contents($this->projectDir . '/.env', "APP_NAME=Demo\n");
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, <<<'YAML'
        services:
          app:
            image: acme/app
            env_file: .env
        YAML);

        $this->forcedEnvironment(
            $this->dindModel(['env_vars' => ['APP_NAME' => 'Custom']]),
            tracked: true
        )->apply();
        $this->assertFileExists($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES);

        $this->forcedEnvironment($this->dindModel(['env_vars' => []]), tracked: true)->apply();

        $this->assertFileDoesNotExist($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES);
        $compose = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        // detach() drops the entry rather than collapsing a lone survivor back
        // to a bare scalar, so the round trip leaves a one-item list.
        $this->assertSame(['.env'], $compose['services']['app']['env_file']);
    }

    /**
     * kaneo: postgres reads its password from `.env` through
     * `env_file:`, the repo ships no `.env.example`, and an empty `.env`
     * left the database refusing its first start. The generated value goes
     * to `.env.panelalpha`, attached after `.env` wherever `.env` is loaded,
     * never into `.env`, which a build context carries into the image.
     */
    public function test_compose_database_password_read_through_env_file_is_generated_into_env_panelalpha(): void
    {
        file_put_contents($this->projectDir . '/compose.yml', $compose = <<<'YAML'
        services:
          postgres:
            image: postgres:16-alpine
            env_file:
              - .env
          kaneo:
            image: ghcr.io/usekaneo/kaneo:latest
            env_file:
              - .env
        YAML);
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, $compose);

        $model = $this->dindModel(['deploy_strategy' => 'compose']);
        $dind = $this->dind($model);
        $dind->applyProjectEnvVars();

        $this->assertArrayNotHasKey('POSTGRES_PASSWORD', $this->vars((string) @file_get_contents($this->projectDir . '/.env')));
        $engine = $this->vars((string) file_get_contents($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES));
        $this->assertSame(
            ComposePlaceholders::generatedSecret(
                'POSTGRES_PASSWORD',
                $dind->strategy()->secrets()->for('compose-placeholders')
            ),
            $engine['POSTGRES_PASSWORD']
        );
        $this->assertSame('0600', $this->mode(EngineArtifacts::ENV_OVERRIDES));
        $run = Yaml::parseFile($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE);
        $this->assertSame(['.env', EngineArtifacts::ENV_OVERRIDES], $run['services']['postgres']['env_file']);
        $this->assertSame(['.env', EngineArtifacts::ENV_OVERRIDES], $run['services']['kaneo']['env_file']);

        // A redeploy keeps the same value, and still keeps it out of .env.
        $this->forcedEnvironment($model, tracked: false)->apply();
        $this->assertSame($engine, $this->vars((string) file_get_contents($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES)));
        $this->assertArrayNotHasKey('POSTGRES_PASSWORD', $this->vars((string) @file_get_contents($this->projectDir . '/.env')));
    }

    /**
     * The vd420 case: `DB_PASSWORD: ${DB_PASSWORD:?}` in `environment:`, a
     * build that copies its context into a docroot. The account's own
     * env_vars still go to `.env`; only what the engine generated is kept out.
     */
    public function test_a_generated_required_secret_stays_out_of_env_and_the_customers_values_stay_in(): void
    {
        file_put_contents($this->projectDir . '/docker-compose.yml', <<<'YAML'
        services:
          web:
            build: .
            environment:
              DB_PASSWORD: ${DB_PASSWORD:?}
              SITE_NAME: ${SITE_NAME:-demo}
        YAML);

        $model = $this->dindModel(['deploy_strategy' => 'compose', 'env_vars' => ['SITE_NAME' => 'Mine']]);
        $this->forcedEnvironment($model, tracked: false)->apply();

        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame('Mine', $env['SITE_NAME']);
        $this->assertArrayNotHasKey('DB_PASSWORD', $env);
        $this->assertStringNotContainsString('DB_PASSWORD', (string) @file_get_contents($this->projectDir . '/.env.default'));
        $engine = $this->vars((string) file_get_contents($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES));
        $this->assertSame(['DB_PASSWORD'], array_keys($engine));
        $this->assertSame(48, strlen($engine['DB_PASSWORD']));

        // A password set in the panel is the account's own: it goes to .env, nothing is generated.
        $model = $this->dindModel(['deploy_strategy' => 'compose', 'env_vars' => ['DB_PASSWORD' => 'hunter2']]);
        $this->forcedEnvironment($model, tracked: false)->apply();
        $this->assertSame('hunter2', $this->vars((string) file_get_contents($this->projectDir . '/.env'))['DB_PASSWORD']);
        $this->assertFileDoesNotExist($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES);
    }

    /** borgwarehouse ships `.env.sample`, and its compose file requires every key in it. */
    public function test_a_env_sample_template_seeds_env_like_env_example(): void
    {
        file_put_contents($this->projectDir . '/docker-compose.yml', <<<'YAML'
        services:
          borgwarehouse:
            image: borgwarehouse/borgwarehouse
            ports:
              - '${WEB_SERVER_PORT:?WEB_SERVER_PORT variable missing}:${WEB_SERVER_PORT}'
            volumes:
              - ${CONFIG_PATH:?CONFIG_PATH variable missing}:/home/borgwarehouse/app/config
        YAML);
        file_put_contents($this->projectDir . '/.env.sample', "WEB_SERVER_PORT=3000\nCONFIG_PATH=./config\n");

        $this->dind($this->dindModel(['deploy_strategy' => 'compose']))->applyProjectEnvVars();

        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame('3000', $env['WEB_SERVER_PORT']);
        $this->assertSame('./config', $env['CONFIG_PATH']);
    }

    /** onetimesecret: `${VAR:?}` in an included file's `command:`. */
    public function test_compose_required_variables_in_an_included_file_are_generated_beside_an_existing_env(): void
    {
        mkdir($this->projectDir . '/docker/compose', 0777, true);
        file_put_contents($this->projectDir . '/docker-compose.yml', "include:\n  - path: docker/compose/simple.yml\n");
        file_put_contents($this->projectDir . '/docker/compose/simple.yml', <<<'YAML'
        services:
          maindb:
            image: valkey/valkey:8.1
            command: valkey-server --requirepass ${VALKEY_PASSWORD:?VALKEY_PASSWORD must be set}
        YAML);
        file_put_contents($this->projectDir . '/.env', "SMTP_HOST=\n");

        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'compose']), tracked: false)->apply();

        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame('', $env['SMTP_HOST']);
        $this->assertArrayNotHasKey('VALKEY_PASSWORD', $env);
        $engine = $this->vars((string) file_get_contents($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES));
        $this->assertSame(48, strlen($engine['VALKEY_PASSWORD']));
    }

    /**
     * The run file inlines the same generated value first and says so; one
     * value is one log line, not one per file it lands in.
     */
    public function test_a_generated_compose_secret_already_logged_is_not_logged_again(): void
    {
        file_put_contents($this->projectDir . '/docker-compose.yml', <<<'YAML'
        services:
          maindb:
            image: valkey/valkey:8.1
            command: valkey-server --requirepass ${VALKEY_PASSWORD:?VALKEY_PASSWORD must be set}
        YAML);

        $generatedLines = function (bool $runFileLoggedIt): array {
            @unlink($this->projectDir . '/.env');
            @unlink($this->projectDir . '/.env.default');
            $dind = $this->dind($this->dindModel(['deploy_strategy' => 'compose']));
            if ($runFileLoggedIt) {
                $dind->strategy()->secrets()->notYetAnnounced(['VALKEY_PASSWORD']);
            }
            $logger = DeployLogger::start('alice');
            try {
                (new class ($dind) extends Dind\ProjectEnvironment {
                    protected function envIsTracked(): bool
                    {
                        return false;
                    }
                })->apply();
                $lines = array_column($logger->read()['lines'], 'msg');
            } finally {
                $logger->finish(DeployLogger::STATUS_SUCCESS);
                DeployLogger::deleteUserLogs('alice');
            }

            return array_values(array_filter($lines, static fn (string $l): bool => str_contains($l, 'Generated them')));
        };

        $notLoggedYet = $generatedLines(false);
        $this->assertCount(1, $notLoggedYet);
        $this->assertStringContainsString('VALKEY_PASSWORD', $notLoggedYet[0]);
        $this->assertSame([], $generatedLines(true));
    }

    /**
     * TaskingAI: docker/docker-compose.yml with docker/.env.example beside it.
     * Run from the root, compose only reads the root .env.
     */
    public function test_a_nested_compose_files_env_is_carried_into_the_root_env(): void
    {
        mkdir($this->projectDir . '/docker');
        $compose = $this->projectDir . '/docker/docker-compose.yml';
        file_put_contents($compose, <<<'YAML'
        services:
          api:
            image: taskingai/api
            environment:
              OBJECT_STORAGE_TYPE: ${OBJECT_STORAGE_TYPE}
              POSTGRES_PASSWORD: ${POSTGRES_PASSWORD:?}
        YAML);
        file_put_contents($this->projectDir . '/docker/.env.example', "OBJECT_STORAGE_TYPE=local\nPOSTGRES_PASSWORD=\n");

        $this->dind($this->dindModel(['deploy_strategy' => 'compose']))->applyProjectEnvVars($compose);

        $this->assertFileExists($this->projectDir . '/docker/.env');
        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame('local', $env['OBJECT_STORAGE_TYPE']);
        $this->assertArrayHasKey('POSTGRES_PASSWORD', $env);
    }

    public function test_the_root_env_wins_over_a_nested_compose_files_env(): void
    {
        mkdir($this->projectDir . '/docker');
        $compose = $this->projectDir . '/docker/docker-compose.yml';
        file_put_contents($compose, "services:\n  api:\n    image: acme/api\n");
        file_put_contents($this->projectDir . '/docker/.env', "MODE=nested\nONLY_NESTED=1\n");

        $model = $this->dindModel(['deploy_strategy' => 'compose', 'env_vars' => ['MODE' => 'mine']]);
        $this->forcedEnvironment($model, tracked: false)->apply($compose);

        $env = $this->vars((string) file_get_contents($this->projectDir . '/.env'));
        $this->assertSame('mine', $env['MODE']);
        $this->assertSame('1', $env['ONLY_NESTED']);
    }

    /**
     * A new nested .env copy is 0644: an image that COPYs it and runs as a
     * non-root user reads it there. One a hook made 0600 is never widened, and
     * neither is the root .env a nested file adds to.
     */
    public function test_nested_env_copies_and_a_carried_root_env_are_never_widened(): void
    {
        mkdir($this->projectDir . '/server');
        file_put_contents($this->projectDir . '/server/.env.example', "APP_NAME=Plainpad\nAPP_KEY={KEY}\n");

        $this->dind($this->dindModel())->applyProjectEnvVars();
        $this->assertSame('0644', $this->mode('server/.env'));

        chmod($this->projectDir . '/server/.env', 0600);
        $this->dind($this->dindModel())->applyProjectEnvVars();
        $this->assertSame('0600', $this->mode('server/.env'));

        // A root .env a hook made 0600 keeps it while a nested compose .env is carried in.
        mkdir($this->projectDir . '/docker');
        $compose = $this->projectDir . '/docker/docker-compose.yml';
        file_put_contents($compose, "services:\n  api:\n    image: acme/api\n");
        file_put_contents($this->projectDir . '/docker/.env', "ONLY_NESTED=1\n");
        file_put_contents($this->projectDir . '/.env', "APP_NAME=Demo\n");
        chmod($this->projectDir . '/.env', 0600);

        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'compose']), tracked: false)->apply($compose);

        $this->assertSame('1', $this->vars((string) file_get_contents($this->projectDir . '/.env'))['ONLY_NESTED']);
        $this->assertSame('0600', $this->mode('.env'));
    }

    public function test_an_empty_root_env_a_compose_file_needs_is_owner_only_and_a_nested_one_is_not(): void
    {
        file_put_contents(
            $this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE,
            "services:\n  app:\n    image: php:8-cli\n    env_file:\n      - .env\n      - worker/.env\n"
        );
        mkdir($this->projectDir . '/worker');

        $this->dind($this->dindModel())->applyProjectEnvVars();
        $this->assertSame('0600', $this->mode('.env'));
        $this->assertSame('0644', $this->mode('worker/.env'));

        $this->dind($this->dindModel(['env_vars' => ['API_SECRET' => 's3cret']]))->applyProjectEnvVars();
        $this->assertSame('s3cret', $this->vars((string) file_get_contents($this->projectDir . '/.env'))['API_SECRET']);
        $this->assertSame('0600', $this->mode('.env'));
    }

    public function test_a_tracked_env_is_not_given_generated_values(): void
    {
        file_put_contents($this->projectDir . '/docker-compose.yml', "services:\n  db:\n    image: postgres:16\n    env_file: .env\n");
        file_put_contents($this->projectDir . '/.env', "APP_NAME=Demo\n");

        $this->forcedEnvironment($this->dindModel(['deploy_strategy' => 'compose']), tracked: true)->apply();

        $this->assertSame("APP_NAME=Demo\n", file_get_contents($this->projectDir . '/.env'));
        // The value the database needs still reaches compose, from the engine's own file.
        $this->assertArrayHasKey(
            'POSTGRES_PASSWORD',
            $this->vars((string) file_get_contents($this->projectDir . '/' . EngineArtifacts::ENV_OVERRIDES))
        );
    }

    /**
     * `.env.default` copies `.env` after the prepare hook wrote its
     * secrets, and ~/project is traversable by every uid on the host. An
     * earlier deploy's 0644 copy is tightened on the next apply().
     */
    public function test_env_default_is_written_owner_only_and_env_keeps_its_mode(): void
    {
        file_put_contents($this->projectDir . '/.env', "ADMIN_PASS=generated-by-the-hook\n");
        chmod($this->projectDir . '/.env', 0644);
        file_put_contents($this->projectDir . '/.env.default', "stale\n");
        chmod($this->projectDir . '/.env.default', 0644);

        $this->dind($this->dindModel())->applyProjectEnvVars();

        $this->assertSame('0600', $this->mode('.env.default'));
        $this->assertSame("ADMIN_PASS=generated-by-the-hook\n", file_get_contents($this->projectDir . '/.env.default'));
        // The app's own file: containers read it as their own uid.
        $this->assertSame('0644', $this->mode('.env'));
    }

    /** Merging env_vars into a .env a hook made 0600 used to rewrite it 0644. */
    public function test_rewriting_env_never_widens_its_mode(): void
    {
        file_put_contents($this->projectDir . '/.env', "ADMIN_PASS=from-the-hook\n");
        chmod($this->projectDir . '/.env', 0600);
        $this->forcedEnvironment($this->dindModel(['env_vars' => ['TOKEN' => 'x']]), tracked: false)->apply();
        $this->assertSame('0600', $this->mode('.env'));
        $this->assertSame(['ADMIN_PASS' => 'from-the-hook', 'TOKEN' => 'x'], $this->vars((string) file_get_contents($this->projectDir . '/.env')));

        // Without env_vars, the restored base is written back the same way.
        $this->forcedEnvironment($this->dindModel(), tracked: false)->apply();
        $this->assertSame('0600', $this->mode('.env'));

        chmod($this->projectDir . '/.env', 0640);
        $this->forcedEnvironment($this->dindModel(['env_vars' => ['TOKEN' => 'y']]), tracked: false)->apply();
        $this->assertSame('0640', $this->mode('.env'));

        // Never wider than before either.
        chmod($this->projectDir . '/.env', 0666);
        $this->forcedEnvironment($this->dindModel(['env_vars' => ['TOKEN' => 'z']]), tracked: false)->apply();
        $this->assertSame('0644', $this->mode('.env'));
    }

    /** A .env the engine creates holds env_vars and generated secrets: owner-only. */
    public function test_a_new_env_is_created_owner_only(): void
    {
        file_put_contents($this->projectDir . '/.env.example', "APP_NAME=Demo\n");
        $this->dind($this->dindModel())->applyProjectEnvVars();
        $this->assertSame('0600', $this->mode('.env'));

        unlink($this->projectDir . '/.env');
        unlink($this->projectDir . '/.env.example');
        $this->dind($this->dindModel(['env_vars' => ['VI_TOKEN' => 'secret']]))->applyProjectEnvVars();
        $this->assertSame('0600', $this->mode('.env'));
        $this->assertStringContainsString('VI_TOKEN=secret', (string) file_get_contents($this->projectDir . '/.env'));
    }

    public function test_an_existing_env_merged_with_env_vars_keeps_its_mode(): void
    {
        file_put_contents($this->projectDir . '/.env', "APP_NAME=Demo\n");
        chmod($this->projectDir . '/.env', 0644);

        $this->dind($this->dindModel(['env_vars' => ['VI_TOKEN' => 'secret']]))->applyProjectEnvVars();

        $this->assertSame('0644', $this->mode('.env'));
    }

    public function test_env_overrides_are_written_owner_only(): void
    {
        file_put_contents($this->projectDir . '/.env', "APP_NAME=Demo\n");
        file_put_contents($this->projectDir . '/' . EngineArtifacts::RUN_COMPOSE, <<<'YAML'
        services:
          app:
            image: acme/app
            env_file: .env
        YAML);

        $model = $this->dindModel(['env_vars' => ['DB_PASSWORD' => 'hunter2']]);
        $this->forcedEnvironment($model, tracked: true)->apply();

        $this->assertSame('0600', $this->mode(EngineArtifacts::ENV_OVERRIDES));
        $this->assertSame('0600', $this->mode('.env.default'));
        // The run file now carries .env.panelalpha too; port detection reads it through sudo.
        $this->assertSame('0600', $this->mode(EngineArtifacts::RUN_COMPOSE));
    }

    private function mode(string $name): string
    {
        clearstatcache();

        return sprintf('%04o', fileperms($this->projectDir . '/' . $name) & 0777);
    }

    public function test_defer_to_compose_defaults_matches_lib_lychee_case(): void
    {
        $envExample = <<<'ENV'
APP_NAME=Lychee
APP_KEY=base64:generatedbytheengine
DB_CONNECTION=sqlite
DB_HOST=
DB_DATABASE=lychee
ENV;
        $compose = <<<'YAML'
x-common-env: &common-env
  APP_KEY: "${APP_KEY}"
  DB_CONNECTION: "${DB_CONNECTION:-mysql}"
  DB_HOST: "${DB_HOST:-lychee_db}"
  DB_DATABASE: "${DB_DATABASE:-lychee}"
YAML;

        [$trimmed, $dropped] = Dind\ProjectEnvironment::deferToComposeDefaults($envExample, $compose);

        $this->assertContains('DB_CONNECTION', $dropped);
        $this->assertArrayNotHasKey('DB_CONNECTION', $this->vars($trimmed));
        $this->assertSame('Lychee', $this->vars($trimmed)['APP_NAME']);
    }

    /**
     * @return array<string, string>
     */
    private function vars(string $contents): array
    {
        $values = [];
        foreach (EnvFile::parse($contents) as $row) {
            if (($row['type'] ?? '') === 'variable') {
                $values[(string) $row['key']] = (string) ($row['value'] ?? '');
            }
        }

        return $values;
    }

    private function dind(ModelsUser $model): Dind
    {
        $runtime = (new ProjectAggregate(new LocalHostSystem($this->tmpRoot, $this->homeRoot), $model))->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);

        return $runtime;
    }

    /**
     * A `ProjectEnvironment` whose tracked/untracked decision is forced
     * rather than answered by a real git repository: `GitRepository` only
     * runs through a live DinD shell, which nothing here provides.
     */
    private function forcedEnvironment(ModelsUser $model, bool $tracked): Dind\ProjectEnvironment
    {
        return new class($this->dind($model), $tracked) extends Dind\ProjectEnvironment {
            public function __construct(Dind $dind, private bool $tracked)
            {
                parent::__construct($dind);
            }

            protected function envIsTracked(): bool
            {
                return $this->tracked;
            }
        };
    }

    /** What a redeploy does to ~/project: cleared, then cloned again. */
    private function reclone(string $example): void
    {
        $this->removeTree($this->projectDir);
        mkdir($this->projectDir, 0777, true);
        file_put_contents($this->projectDir . '/.env.example', $example);
    }

    private function dindModel(array $details = [], string $username = 'alice'): ModelsUser
    {
        $model = new class extends ModelsUser {
            public function save(array $options = []): bool
            {
                return true;
            }
        };
        $model->username = $username;
        $model->setDetails(array_merge([
            'template' => 'dind',
            'UID' => 1000,
            'GID' => 1000,
        ], $details));

        return $model;
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
