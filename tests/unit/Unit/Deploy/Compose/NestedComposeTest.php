<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeYaml;
use App\Lib\Deploy\Compose\NestedCompose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * A compose file under docker/ run from the project root keeps meaning what
 * it meant where it was written.
 */
class NestedComposeTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function paths(): array
    {
        return [
            'the parent is the root' => ['..', '.'],
            'a sibling of the directory' => ['../app', './app'],
            'the directory itself' => ['.', './docker'],
            'inside the directory' => ['./data', './docker/data'],
            'bare relative' => ['conf/nginx.conf', './docker/conf/nginx.conf'],
            'absolute' => ['/path/to/config', '/path/to/config'],
            'home' => ['~/data', '~/data'],
            'interpolated' => ['${DATA_DIR}', '${DATA_DIR}'],
            'a git context' => ['https://github.com/acme/app.git', 'https://github.com/acme/app.git'],
            'above the root stays above it' => ['../../elsewhere', '../elsewhere'],
        ];
    }

    #[DataProvider('paths')]
    public function test_a_path_means_the_same_from_the_root(string $written, string $fromRoot): void
    {
        $this->assertSame($fromRoot, NestedCompose::path($written, 'docker'));
    }

    /** WikiDocs' docker/compose.yml, trimmed. */
    public function test_wikidocs_builds_from_the_root_with_its_own_dockerfile(): void
    {
        $rebased = NestedCompose::rebase([
            'services' => [
                'wikidocs' => [
                    'build' => ['context' => '..', 'dockerfile' => 'docker/dockerfile'],
                    'volumes' => ['datasets:/var/lib/wikidocs/datasets'],
                ],
            ],
            'volumes' => ['datasets' => null],
        ], 'docker');

        $this->assertSame(['context' => '.', 'dockerfile' => 'docker/dockerfile'], $rebased['services']['wikidocs']['build']);
        $this->assertSame(['datasets:/var/lib/wikidocs/datasets'], $rebased['services']['wikidocs']['volumes']);
    }

    public function test_binds_env_files_and_short_builds_move_with_the_file(): void
    {
        $rebased = NestedCompose::rebase([
            'services' => [
                'app' => [
                    'build' => '.',
                    'env_file' => ['.env', ['path' => 'extra.env', 'required' => false]],
                    'volumes' => [
                        './config:/config:ro',
                        '/var/run/docker.sock:/var/run/docker.sock',
                        ['type' => 'bind', 'source' => '../uploads', 'target' => '/uploads'],
                        ['type' => 'volume', 'source' => 'data', 'target' => '/data'],
                    ],
                ],
                'web' => ['image' => 'nginx', 'env_file' => '.env'],
            ],
            'configs' => ['nginx' => ['file' => './nginx.conf']],
        ], 'deploy');

        $app = $rebased['services']['app'];
        $this->assertSame('./deploy', $app['build']);
        $this->assertSame(['./deploy/.env', ['path' => './deploy/extra.env', 'required' => false]], $app['env_file']);
        $this->assertSame('./deploy/config:/config:ro', $app['volumes'][0]);
        $this->assertSame('/var/run/docker.sock:/var/run/docker.sock', $app['volumes'][1]);
        $this->assertSame('./uploads', $app['volumes'][2]['source']);
        $this->assertSame('data', $app['volumes'][3]['source']);
        $this->assertSame('./deploy/.env', $rebased['services']['web']['env_file']);
        $this->assertSame('./deploy/nginx.conf', $rebased['configs']['nginx']['file']);
    }

    /** The tag stays for the `extends:` merge, and the paths under it are rewritten like any other. */
    public function test_paths_under_a_merge_tag_move_with_the_file(): void
    {
        $parsed = ComposeYaml::parseKeepingMergeTags(<<<'YAML'
            services:
              app:
                extends:
                  file: base.yml
                  service: app
                build: !override
                  context: ..
                volumes: !override
                  - ./data:/data
                env_file: !override
                  - app.env
            YAML);

        $app = NestedCompose::rebase((array) $parsed, 'docker')['services']['app'];

        $this->assertInstanceOf(TaggedValue::class, $app['volumes']);
        $this->assertSame(ComposeYaml::OVERRIDE_TAG, $app['volumes']->getTag());
        $untagged = ComposeYaml::withoutMergeTags($app);
        $this->assertSame(['context' => '.'], $untagged['build']);
        $this->assertSame(['./docker/data:/data'], $untagged['volumes']);
        $this->assertSame(['./docker/app.env'], $untagged['env_file']);
        $this->assertSame('./docker/base.yml', $untagged['extends']['file']);
    }

    /**
     * Compass Calendar's self-host/compose.yaml binds `${COMPASS_CONFIG_FILE:-./compass.yaml}`: left as written,
     * the default would point at a missing file at the root, which Docker creates as a directory (EISDIR). Only the
     * default moves; a value the variable is given is the project's own.
     */
    public function test_a_relative_default_of_a_bind_source_moves_with_the_file(): void
    {
        $rebased = NestedCompose::rebase([
            'services' => [
                'backend' => [
                    'volumes' => [
                        '${COMPASS_CONFIG_FILE:-./compass.yaml}:/app/compass.yaml:ro',
                        '${APP_SRC-..}:/var/www/html',
                        '${DATA_DIR:-/srv/data}:/data',
                        '${DATA_DIR}:/data',
                        '${LOGS:-logs}:/logs',
                        '${A:-${B:-./x}}:/x',
                        ['type' => 'bind', 'source' => '${NGINX_CONF:-./nginx.conf}', 'target' => '/etc/nginx/nginx.conf'],
                    ],
                ],
            ],
        ], 'self-host');

        $this->assertSame([
            '${COMPASS_CONFIG_FILE:-./self-host/compass.yaml}:/app/compass.yaml:ro',
            '${APP_SRC-.}:/var/www/html',
            '${DATA_DIR:-/srv/data}:/data',
            '${DATA_DIR}:/data',
            '${LOGS:-logs}:/logs',
            '${A:-${B:-./x}}:/x',
            ['type' => 'bind', 'source' => '${NGINX_CONF:-./self-host/nginx.conf}', 'target' => '/etc/nginx/nginx.conf'],
        ], $rebased['services']['backend']['volumes']);
    }

    public function test_a_root_file_has_no_nested_directory(): void
    {
        $this->assertNull(NestedCompose::relativeDir('/home/a/project/docker-compose.yml', '/home/a/project'));
        $this->assertNull(NestedCompose::relativeDir('/elsewhere/docker-compose.yml', '/home/a/project'));
        $this->assertSame('docker', NestedCompose::relativeDir('/home/a/project/docker/compose.yml', '/home/a/project/'));
    }
}
