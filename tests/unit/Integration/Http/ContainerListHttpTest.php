<?php

namespace Tests\Integration\Http;

use App\Exceptions\DockerErrorException;
use App\Http\Middleware\Authenticate;
use App\System;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/** The containers list answers the Container schema the OpenAPI document publishes, not compose's own rows. */
class ContainerListHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $tmpRoot;

    private string $docs;

    /** @var array<string, string|\Throwable> what the account's daemon answers, by request */
    public array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();

        $this->tmpRoot = sys_get_temp_dir().'/pa-container-list-'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot.'/users/alice', 0777, true);
        mkdir($this->tmpRoot.'/home/alice/project', 0777, true);
        file_put_contents($this->tmpRoot.'/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->tmpRoot.'/home/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");
        $this->docs = base_path('storage/framework/testing/openapi-'.bin2hex(random_bytes(4)));
        File::makeDirectory($this->docs, 0755, true);

        $test = $this;
        $this->app->instance(System::class, new class($this->tmpRoot, $test) extends System
        {
            public function __construct(private string $root, private ContainerListHttpTest $test) {}

            public function engineDirPath(): string
            {
                return $this->root;
            }

            public function homesDirPath(): string
            {
                return $this->root.'/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $answer = $this->test->answers[(string) LocalRoot::action((array) $cmd)] ?? '[]';
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }
        });

        $this->withoutMiddleware(Authenticate::class);
        $this->makeUser('alice', ['template' => 'dind', 'UID' => 1000, 'GID' => 1000, 'deploy_strategy' => 'compose']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmpRoot));
        File::deleteDirectory($this->docs);
        parent::tearDown();
    }

    public function test_every_container_has_exactly_the_documented_fields_of_the_documented_types(): void
    {
        $this->stack();
        $schema = $this->containerSchema();

        $containers = $this->getJson('/api/projects/alice/containers')->assertOk()->json('data');

        $this->assertCount(3, $containers);
        $documented = array_keys($schema['properties']);
        sort($documented);
        $this->assertSame($documented, $schema['required']);
        foreach ($containers as $container) {
            $fields = array_keys($container);
            sort($fields);
            $this->assertSame($documented, $fields);
            foreach ($schema['properties'] as $field => $property) {
                $this->assertMatchesProperty($field, $property, $container[$field]);
            }
        }
    }

    public function test_each_field_is_read_from_the_container_compose_lists(): void
    {
        $this->stack();

        $this->getJson('/api/projects/alice/containers')->assertOk()->assertExactJson(['data' => [
            [
                'name' => 'shop-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 5 minutes (healthy)',
                'health' => 'healthy', 'image' => 'shop-app', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0,
                'ports' => [
                    ['target_port' => 1337, 'published_port' => 3000, 'protocol' => 'tcp', 'host_ip' => TestNetwork::ANY],
                    ['target_port' => 1337, 'published_port' => 3000, 'protocol' => 'tcp', 'host_ip' => '::'],
                    ['target_port' => 9000, 'published_port' => 0, 'protocol' => 'udp', 'host_ip' => null],
                ],
            ],
            [
                'name' => 'shop-migrate-run-1', 'service' => 'migrate', 'status' => 'exited', 'status_text' => 'Exited (3) 1 minute ago',
                'health' => null, 'image' => 'shop-app', 'created_at' => '2026-11-20T10:01:40Z', 'exit_code' => 3,
                'ports' => [],
            ],
            [
                'name' => 'shop-worker-1', 'service' => 'worker', 'status' => 'restarting', 'status_text' => 'Restarting (1) 2 seconds ago',
                'health' => null, 'image' => 'redis:7', 'created_at' => '2026-11-20T10:03:20Z', 'exit_code' => 1,
                'ports' => [],
            ],
        ]]);
    }

    public function test_an_account_whose_daemon_cannot_say_lists_no_containers(): void
    {
        $this->answers = ['account-docker.listContainers' => new DockerErrorException('container alice is not running')];

        $this->getJson('/api/projects/alice/containers')->assertOk()->assertExactJson(['data' => []]);
    }

    /**
     * @param  array<string, mixed>  $property
     */
    private function assertMatchesProperty(string $field, array $property, mixed $value): void
    {
        if ($value === null) {
            $this->assertTrue($property['nullable'] ?? false, "{$field} is null but not nullable");

            return;
        }
        $this->assertSame($property['type'], match (true) {
            is_int($value) => 'integer',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => get_debug_type($value),
        }, "{$field} is not a {$property['type']}");
        if (isset($property['enum'])) {
            $this->assertContains($value, $property['enum'], "{$field} is outside its enum");
        }
        if (($property['format'] ?? null) === 'date-time') {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/', $value, "{$field} is not a date-time");
        }
    }

    /** @return array{properties: array<string, array<string, mixed>>, required: list<string>} */
    private function containerSchema(): array
    {
        config(['l5-swagger.defaults.paths.docs' => $this->docs]);
        $this->assertSame(0, Artisan::call('l5-swagger:generate'));
        $document = json_decode(File::get($this->docs.'/api-docs.json'), true);
        $this->assertSame(
            '#/components/schemas/Container',
            $document['paths']['/projects/{username}/containers']['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['items']['$ref'],
        );
        $schema = $document['components']['schemas']['Container'];
        sort($schema['required']);

        return $schema;
    }

    private function stack(): void
    {
        $created = strtotime('2026-11-20 10:00:00 UTC');
        $this->answers = [
            'account-docker.listContainers' => (string) json_encode([
                $this->row('c', 'shop-worker-1', 'worker', 'redis:7', $created + 200, 'restarting', 'Restarting (1) 2 seconds ago'),
                $this->row('a', 'shop-app-1', 'app', 'shop-app', $created, 'running', 'Up 5 minutes (healthy)'),
                $this->row('b', 'shop-migrate-run-1', 'migrate', 'shop-app', $created + 100, 'exited', 'Exited (3) 1 minute ago'),
            ]),
            'account-docker.containers' => (string) json_encode([
                ['State' => ['Status' => 'running', 'Health' => ['Status' => 'healthy']], 'NetworkSettings' => ['Ports' => [
                    '1337/tcp' => [['HostIp' => TestNetwork::ANY, 'HostPort' => '3000'], ['HostIp' => '::', 'HostPort' => '3000']],
                    '9000/udp' => null,
                ]]],
                ['State' => ['Status' => 'exited', 'ExitCode' => 3]],
                ['State' => ['Status' => 'restarting', 'ExitCode' => 1]],
            ]),
        ];
    }

    /** @return array<string, mixed> */
    private function row(string $id, string $name, string $service, string $image, int $created, string $state, string $status): array
    {
        return [
            'Id' => str_repeat($id, 64), 'Names' => ['/'.$name], 'Image' => $image, 'Command' => 'run', 'Created' => $created,
            'State' => $state, 'Status' => $status, 'Labels' => ['com.docker.compose.project' => 'shop', 'com.docker.compose.service' => $service],
        ];
    }
}
