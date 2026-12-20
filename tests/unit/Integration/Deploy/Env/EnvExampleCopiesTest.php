<?php

namespace Tests\Integration\Deploy\Env;

use App\Lib\Deploy\Env\EnvExampleCopies;
use PHPUnit\Framework\TestCase;

/**
 * The .env files a checkout needs before it can be deployed.
 *
 * Repositories commit `.env.example` and gitignore `.env`, so a fresh clone
 * has neither the file the framework reads nor the one compose insists on
 * before it will start anything. Both failures are early and total: Laravel
 * refuses to boot without APP_KEY, and compose refuses to start a service
 * whose env_file is missing.
 *
 * Nothing here writes; it plans the copies, so it can be tested against a
 * directory.
 */
class EnvExampleCopiesTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/pa-env-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
        parent::tearDown();
    }

    private function write(string $relative, string $contents = ''): void
    {
        $path = $this->dir . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    /**
     * @return list<string> the relative destination of each planned copy
     */
    private function planned(): array
    {
        return array_column(EnvExampleCopies::for($this->dir), 'relative');
    }

    public function test_a_root_example_is_copied_to_the_file_the_app_reads(): void
    {
        $this->write('.env.example', "APP_ENV=local\n");

        $this->assertSame(['.env'], $this->planned());
    }

    /** openalgo ships `.sample.env` and bind-mounts `./.env`, which compose refuses to start without. */
    public function test_a_root_sample_env_is_copied_to_the_file_the_app_reads(): void
    {
        $this->write('.sample.env', "BROKER_API_KEY=\n");

        $this->assertSame(['.env'], $this->planned());
        $this->assertStringEndsWith('/.sample.env', EnvExampleCopies::for($this->dir)[0]['example']);
    }

    public function test_an_env_the_project_already_has_is_not_overwritten(): void
    {
        // It may carry the keys from a previous deploy of this same account.
        $this->write('.env.example', "APP_ENV=local\n");
        $this->write('.env', "APP_KEY=base64:already-set\n");

        $this->assertSame([], $this->planned());
    }

    public function test_a_project_with_no_example_needs_no_copy(): void
    {
        $this->write('README.md', '# nothing');

        $this->assertSame([], $this->planned());
    }

    public function test_an_example_in_a_workspace_is_copied_beside_itself(): void
    {
        // A monorepo's apps/api reads its own .env, not the root one.
        $this->write('.env.example', "APP_ENV=local\n");
        $this->write('apps/api/.env.example', "DATABASE_URL=postgres://localhost/api\n");

        $planned = $this->planned();

        $this->assertContains('.env', $planned);
        $this->assertContains('apps/api/.env', $planned);
    }

    public function test_the_search_does_not_descend_into_dependency_directories(): void
    {
        // node_modules and vendor contain hundreds of package .env.examples,
        // none of which belong to this project.
        $this->write('node_modules/some-pkg/.env.example', 'X=1');
        $this->write('vendor/acme/lib/.env.example', 'X=1');
        $this->write('.git/modules/x/.env.example', 'X=1');

        $this->assertSame([], $this->planned());
    }

    public function test_the_search_does_not_go_arbitrarily_deep(): void
    {
        // A bounded walk: an .env five directories down is not this project's
        // configuration, and scanning a large monorepo without a bound is slow.
        $this->write('a/b/c/d/e/.env.example', 'X=1');

        $this->assertSame([], $this->planned());
    }

    public function test_the_search_does_not_follow_a_link_to_a_directory(): void
    {
        // github.com/oxy-hq/oxygen commits crates/project/demo_project -> ../../demo_project.
        // A .env planned through the link is a write the account-home guard refuses,
        // failing the deploy; the directory the link names gets its own copy.
        $this->write('demo_project/.env.example', 'X=1');
        mkdir($this->dir . '/crates/project', 0777, true);
        symlink('../../demo_project', $this->dir . '/crates/project/demo_project');

        $this->assertSame(['demo_project/.env'], $this->planned());
    }

    public function test_a_link_to_a_directory_outside_the_project_is_not_searched(): void
    {
        $outside = $this->dir . '-outside';
        mkdir($outside);
        file_put_contents($outside . '/.env.example', 'X=1');
        symlink($outside, $this->dir . '/shared');

        try {
            $this->assertSame([], $this->planned());
        } finally {
            unlink($outside . '/.env.example');
            rmdir($outside);
        }
    }

    public function test_a_file_compose_insists_on_is_planned_even_with_no_example(): void
    {
        // Compose refuses to start the stack at all, so the file has to exist
        // even if there is nothing to put in it.
        $this->write('docker-compose.yml', <<<'YAML'
        services:
          app:
            image: acme/app
            env_file: .env
        YAML);

        $copies = EnvExampleCopies::for($this->dir);

        $this->assertSame(['.env'], array_column($copies, 'relative'));
        $this->assertSame('', $copies[0]['example'], 'created empty, since there is nothing to copy');
    }

    public function test_a_compose_declared_file_prefers_a_nearby_example(): void
    {
        $this->write('.env.example', "APP_ENV=local\n");
        $this->write('docker-compose.yml', <<<'YAML'
        services:
          app:
            image: acme/app
            env_file: .env
        YAML);

        $copies = EnvExampleCopies::for($this->dir);

        $this->assertSame($this->dir . '/.env.example', $copies[0]['example']);
    }

    /** openstatus: `env_file: .env.docker` beside `.env.docker.example`; the root `.env` lacks its keys. */
    public function test_a_compose_declared_file_takes_its_own_template_first(): void
    {
        $this->write('.env', "WEB_PORT=8080\n");
        $this->write('.env.example', "WEB_PORT=8080\n");
        $this->write('.env.docker.example', "RESEND_API_KEY=re_your_resend_api_key_here\n");
        $this->write('apps/worker/.env.worker.sample', "QUEUE=default\n");
        $this->write('docker-compose.yml', <<<'YAML'
        services:
          app:
            image: acme/app
            env_file: .env.docker
          worker:
            image: acme/worker
            env_file: apps/worker/.env.worker
        YAML);

        $sources = array_column(EnvExampleCopies::for($this->dir), 'example', 'relative');

        $this->assertSame($this->dir . '/.env.docker.example', $sources['.env.docker']);
        $this->assertSame($this->dir . '/apps/worker/.env.worker.sample', $sources['apps/worker/.env.worker']);
    }

    public function test_a_compose_declared_file_in_a_directory_that_is_not_there_is_skipped(): void
    {
        // Copying into it would mean creating directories a customer's file
        // named but the repository does not have.
        $this->write('docker-compose.yml', <<<'YAML'
        services:
          app:
            image: acme/app
            env_file: config/env/.env
        YAML);

        $this->assertSame([], $this->planned());
    }

    public function test_a_local_example_is_copied_to_env_local(): void
    {
        $this->write('.env.local.example', "NEXT_PUBLIC_URL=http://localhost:3000\n");

        $this->assertContains('.env.local', $this->planned());
    }

    public function test_a_framework_that_reads_env_local_gets_one_from_the_env(): void
    {
        // Next.js reads .env.local ahead of .env, and a project whose config
        // references it will not find its own settings without one.
        $this->write('.env.example', "DATABASE_URL=postgres://localhost/app\n");
        $this->write('next.config.mjs', "// loads .env.local\nexport default {};");

        $this->assertContains('.env.local', $this->planned());
    }

    public function test_a_project_that_never_mentions_env_local_does_not_get_one(): void
    {
        $this->write('.env.example', "APP_ENV=local\n");
        $this->write('composer.json', '{}');

        $this->assertSame(['.env'], $this->planned());
    }

    public function test_a_dockerfile_that_copies_env_local_gets_one_from_the_example(): void
    {
        // lipi: `COPY .env.local .env.production`, `.env.local` gitignored, the README says
        // "rename .env.example => .env.local". Nothing else in the project names the file.
        $this->write('.env.example', "NEXTAUTH_SECRET=\n");
        $this->write('package.json', '{"name":"lipi"}');
        $this->write('Dockerfile', "FROM node:22-alpine\nCOPY . .\nCOPY .env.local .env.production\nRUN npm run build\n");

        $this->assertContains('.env.local', $this->planned());
        $this->assertSame($this->dir . '/.env.example', EnvExampleCopies::local($this->dir)[$this->dir . '/.env.local']['example']);
    }

    public function test_a_compose_built_dockerfile_from_the_root_that_copies_env_local_gets_one(): void
    {
        $this->write('.env.example', "X=1\n");
        $this->write('docker/app.Dockerfile', "FROM node:22-alpine\nCOPY [\"./.env.local\", \"/app/.env\"]\n");
        $this->write('docker-compose.yml', <<<'YAML'
        services:
          app:
            build:
              context: .
              dockerfile: docker/app.Dockerfile
        YAML);

        $this->assertContains('.env.local', $this->planned());
    }

    public function test_a_dockerfile_copy_that_does_not_read_env_local_from_the_checkout_gets_none(): void
    {
        $this->write('.env.example', "X=1\n");
        // Written by the copy, taken from another stage, built from another context, or a multi-line copy into it.
        $this->write('Dockerfile', implode("\n", [
            'FROM node:22-alpine AS build',
            'COPY .env.example .env.local',
            'FROM node:22-alpine',
            'COPY --from=build /app/.env.local ./.env.local',
            'COPY package.json \\',
            '     .env.local',
            '',
        ]));
        $this->write('web/Dockerfile', "FROM node:22-alpine\nCOPY .env.local .env\n");
        $this->write('docker-compose.yml', <<<'YAML'
        services:
          web:
            build: ./web
        YAML);

        $this->assertSame(['.env'], $this->planned());
    }

    public function test_an_env_local_the_project_already_has_is_left_alone(): void
    {
        $this->write('.env.local.example', 'X=1');
        $this->write('.env.local', 'X=already-set');

        $this->assertNotContains('.env.local', EnvExampleCopies::local($this->dir));
    }

    public function test_a_directory_that_is_not_there_needs_nothing(): void
    {
        $this->assertSame([], EnvExampleCopies::for($this->dir . '/nope'));
        $this->assertSame([], EnvExampleCopies::for(''));
    }

    /**
     * Ignidash ships `.env.selfhost.example` ("Copy this file to .env.local") beside a
     * `.env.cloud.example` that names nothing, and starts a one-shot service from `env_file: .env.local`.
     */
    public function test_a_stack_variant_template_that_names_the_env_file_seeds_it(): void
    {
        $this->write('.env.selfhost.example', "# Copy this file to .env.local and fill in your values\nSELF_HOSTED=true\nBETTER_AUTH_SECRET=\n");
        $this->write('.env.cloud.example', "# Deployment used by `npx convex dev`\nCONVEX_DEPLOYMENT=\n");
        $this->write('docker-compose.yml', <<<'YAML'
        services:
          convex-init:
            image: acme/convex-init
            env_file:
              - .env.local
        YAML);

        $sources = array_column(EnvExampleCopies::for($this->dir), 'example', 'relative');

        $this->assertSame($this->dir.'/.env.selfhost.example', $sources['.env.local']);
        $this->assertSame($this->dir.'/.env.selfhost.example', $sources['.env']);
    }

    public function test_two_variant_templates_naming_no_env_file_are_not_guessed_between(): void
    {
        $this->write('.env.selfhost.example', "SELF_HOSTED=true\n");
        $this->write('.env.cloud.example', "CONVEX_DEPLOYMENT=\n");
        $this->write('docker-compose.yml', <<<'YAML'
        services:
          convex-init:
            image: acme/convex-init
            env_file:
              - .env.local
        YAML);

        $sources = array_column(EnvExampleCopies::for($this->dir), 'example', 'relative');

        $this->assertSame('', $sources['.env.local'], 'created empty rather than from a guess');
        $this->assertArrayNotHasKey('.env', $sources);
    }

    public function test_a_canonical_template_still_wins_over_a_stack_variant(): void
    {
        $this->write('.env.example', "APP_ENV=local\n");
        $this->write('.env.selfhost.example', "# Copy this file to .env.local\nSELF_HOSTED=true\n");
        $this->write('docker-compose.yml', <<<'YAML'
        services:
          convex-init:
            image: acme/convex-init
            env_file:
              - .env.local
        YAML);

        $sources = array_column(EnvExampleCopies::for($this->dir), 'example', 'relative');

        $this->assertSame($this->dir.'/.env.example', $sources['.env']);
        $this->assertSame($this->dir.'/.env.example', $sources['.env.local']);
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
