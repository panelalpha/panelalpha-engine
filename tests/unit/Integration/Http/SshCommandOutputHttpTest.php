<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Mcp\Tools\Api\SSH\SshRunTool;
use App\Models\User;
use App\System;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request as McpRequest;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\TestCase;

/**
 * A shell command may print any bytes: `head -c 100 /dev/urandom`, `cat` of a latin-1 file, a binary tool's stderr.
 * Output that is not UTF-8 still comes back, not as a 500 that loses it.
 */
class SshCommandOutputHttpTest extends TestCase
{
    private string $tmpRoot;

    public string $stdout = '';

    public string $stderr = '';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
            $table->string('domain')->nullable();
            $table->string('email')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->nullable();
            $table->json('details')->nullable();
            $table->unsignedBigInteger('staging')->nullable();
            $table->timestamps();
        });
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->string('username')->nullable();
            $table->string('job_id')->nullable();
            $table->string('queue');
            $table->string('job_type');
            $table->string('status', 32);
            $table->json('details')->nullable();
            $table->timestamp('queued_at');
            $table->timestamps();
        });

        $this->tmpRoot = sys_get_temp_dir() . '/pa-ssh-output-' . bin2hex(random_bytes(4));
        mkdir($this->tmpRoot . '/users/alice', 0777, true);
        mkdir($this->tmpRoot . '/home/alice', 0777, true);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");

        $test = $this;
        $this->app->instance(System::class, new class ($this->tmpRoot, $test) extends System {
            public function __construct(private string $root, private SshCommandOutputHttpTest $test)
            {
            }

            public function engineDirPath(): string
            {
                return $this->root;
            }

            public function homesDirPath(): string
            {
                return $this->root . '/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return FakeProcess::of(0, $this->test->stdout, $this->test->stderr);
            }
        });

        $this->withoutMiddleware(Authenticate::class);
        User::query()->create([
            'username' => 'alice',
            'status' => 'active',
            'details' => ['template' => 'dind', 'UID' => 1000, 'GID' => 1000, 'deploy_strategy' => 'compose'],
        ]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmpRoot));
        parent::tearDown();
    }

    public function test_output_that_is_not_utf8_comes_back_instead_of_a_500(): void
    {
        $this->stdout = "head\xff\xfetail\n";
        $this->stderr = "warn\xe9\n";

        $this->postJson('/api/projects/alice/ssh/command', ['command' => 'printf "\377\376"'])
            ->assertOk()
            ->assertExactJson([
                'stdout' => "head\u{FFFD}\u{FFFD}tail\n",
                'stderr' => "warn\u{FFFD}\n",
                'exit_code' => 0,
            ]);
    }

    public function test_utf8_output_comes_back_byte_for_byte(): void
    {
        $this->stdout = "zażółć gęślą jaźń\n";

        $this->postJson('/api/projects/alice/ssh/command', ['command' => 'cat pl.txt'])
            ->assertOk()
            ->assertJsonPath('stdout', "zażółć gęślą jaźń\n");
    }

    public function test_the_mcp_tool_returns_output_that_is_not_utf8_too(): void
    {
        $this->stdout = "\xff\xfe";

        $response = app(SshRunTool::class)->handle(new McpRequest(['name' => 'alice', 'command' => 'printf "\377\376"']));

        $this->assertFalse($response->isError(), (string) $response->content());
        $payload = json_decode((string) $response->content(), true);
        $this->assertSame(200, $payload['status']);
        $this->assertSame("\u{FFFD}\u{FFFD}", $payload['data']['stdout']);
    }
}
