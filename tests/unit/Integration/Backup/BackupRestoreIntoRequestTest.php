<?php

namespace Tests\Integration\Backup;

use App\Exceptions\ProblemException;
use App\Http\Requests\BackupRestoreIntoRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class BackupRestoreIntoRequestTest extends TestCase
{
    public function test_the_new_project_needs_a_name(): void
    {
        $this->assertTrue($this->validatorFails([]));
        $this->assertTrue($this->validatorFails(['new_username' => '']));
    }

    public function test_a_name_outside_the_project_name_grammar_fails(): void
    {
        $this->assertTrue($this->validatorFails(['new_username' => 'ab']));
        $this->assertTrue($this->validatorFails(['new_username' => 'Upper']));
        $this->assertTrue($this->validatorFails(['new_username' => 'with-dash']));
        $this->assertFalse($this->validatorFails(['new_username' => 'shop2']));
    }

    public function test_a_domain_must_be_a_hostname(): void
    {
        $this->assertTrue($this->validatorFails(['new_username' => 'shop2', 'domain' => 'https://shop.example.com']));
        $this->assertFalse($this->validatorFails(['new_username' => 'shop2', 'domain' => 'shop.example.com']));
    }

    /** The new project is of the source's kind, which the restore reads from the source, not from the request. */
    public function test_the_create_it_builds_carries_the_new_name_and_leaves_the_kind_to_the_source(): void
    {
        $request = $this->request([
            'new_username' => 'shop2',
            'domain' => 'shop2.example.com',
            'email' => 'Ops@Example.com',
        ]);

        $input = $request->newProjectInput();

        $this->assertSame('new_username', $input->nameField);
        $this->assertSame('shop2', $input->params['username']);
        $this->assertSame('shop2.example.com', $input->params['domain']);
        $this->assertArrayNotHasKey('template', $input->params);
        $this->assertArrayNotHasKey('new_username', $input->params);
    }

    public function test_a_name_sent_capitalised_is_lowered(): void
    {
        $request = $this->request(['new_username' => 'Shop2', 'domain' => 'Shop2.Example.com']);

        $this->assertSame('shop2', $request->newProjectInput()->params['username']);
        $this->assertSame('shop2.example.com', $request->newProjectInput()->params['domain']);
    }

    public function test_limits_and_settings_become_the_creates_own_fields(): void
    {
        $params = $this->request([
            'new_username' => 'shop2',
            'limits' => ['disk' => 2048, 'memory' => 512, 'cpu' => 1, 'inodes' => 100000, 'mysql_databases' => 0],
            'settings' => ['php_fpm_pool_settings' => 'pm.max_children = 4'],
        ])->newProjectInput()->params;

        $this->assertSame(2048, $params['disk_space_limit']);
        $this->assertSame(512, $params['memory_limit']);
        $this->assertSame(1, $params['cpu_limit']);
        $this->assertSame(100000, $params['inodes_limit']);
        $this->assertSame(0, $params['mysql_databases_limit']);
        $this->assertSame('pm.max_children = 4', $params['php_fpm_pool_settings']);
        $this->assertArrayNotHasKey('limits', $params);
        $this->assertArrayNotHasKey('settings', $params);
    }

    public function test_the_flat_spelling_is_taken_too(): void
    {
        $params = $this->request([
            'new_username' => 'shop2',
            'disk_space_limit' => 2048,
            'memory_limit' => 512,
            'redis_config' => 'maxmemory 64mb',
        ])->newProjectInput()->params;

        $this->assertSame(2048, $params['disk_space_limit']);
        $this->assertSame(512, $params['memory_limit']);
        $this->assertSame('maxmemory 64mb', $params['redis_config']);
    }

    public function test_without_limits_the_new_project_gets_the_default_memory_as_a_create_does(): void
    {
        $params = $this->request(['new_username' => 'shop2'])->newProjectInput()->params;

        $this->assertIsInt($params['memory_limit']);
        $this->assertGreaterThan(0, $params['memory_limit']);
        $this->assertArrayNotHasKey('disk_space_limit', $params);
    }

    public function test_a_refused_limit_is_named_as_it_was_sent(): void
    {
        $typed = $this->refusal(['new_username' => 'shop2', 'limits' => ['disk' => -5]]);
        $this->assertSame('limits.disk', $typed['field']);
        $this->assertSame('disk_space_limit_min', $typed['code']);

        $flat = $this->refusal(['new_username' => 'shop2', 'disk_space_limit' => -5]);
        $this->assertSame('disk_space_limit', $flat['field']);
        $this->assertSame('disk_space_limit_min', $flat['code']);
    }

    public function test_a_disk_limit_of_zero_is_refused_as_sent(): void
    {
        $typed = $this->refusal(['new_username' => 'shop2', 'limits' => ['disk' => 0]]);
        $this->assertSame('limits.disk', $typed['field']);
        $this->assertSame('disk_space_limit_min', $typed['code']);

        $flat = $this->refusal(['new_username' => 'shop2', 'disk_space_limit' => 0]);
        $this->assertSame('disk_space_limit', $flat['field']);
        $this->assertSame('disk_space_limit_min', $flat['code']);
    }

    public function test_a_container_projects_memory_floor_holds(): void
    {
        $problem = $this->refusal(['new_username' => 'shop2', 'limits' => ['memory' => 64]]);

        $this->assertSame('limits.memory', $problem['field']);
    }

    public function test_a_value_of_the_wrong_type_is_refused(): void
    {
        $problem = $this->refusal(['new_username' => 'shop2', 'settings' => ['redis_config' => ['maxmemory' => 1]]]);

        $this->assertSame('settings.redis_config', $problem['field']);
    }

    public function test_the_groups_are_checked_as_a_create_checks_them(): void
    {
        $this->assertSame('limits.disk_space_limit', $this->refusal(['new_username' => 'shop2', 'limits' => ['disk_space_limit' => 1]])['field']);
        $this->assertSame('limits_must_be_object', $this->refusal(['new_username' => 'shop2', 'limits' => 'big'])['code']);

        $legacy = $this->refusal(['new_username' => 'shop2', 'limits' => ['disk' => 1], 'memory_limit' => 512]);
        $this->assertSame('memory_limit', $legacy['field']);
        $this->assertSame('legacy_field', $legacy['code']);
        $this->assertSame('limits.memory', $legacy['replacement']);
    }

    public function test_the_name_and_domain_keep_their_own_fields_beside_typed_limits(): void
    {
        $problem = $this->refusal(['new_username' => 'Not-Valid!', 'limits' => ['disk' => 1]]);

        $this->assertSame('new_username', $problem['field']);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function refusal(array $payload): array
    {
        try {
            $this->request($payload);
        } catch (ProblemException $e) {
            return $e->problems[0];
        }

        $this->fail('The request was not refused.');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function validatorFails(array $payload): bool
    {
        return Validator::make($payload, (new BackupRestoreIntoRequest())->rules())->fails();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function request(array $payload): BackupRestoreIntoRequest
    {
        $request = BackupRestoreIntoRequest::createFrom(
            Request::create('/api/projects/alice/backups/1/restore-into', 'POST', $payload)
        );
        $request->setContainer($this->app);
        $request->setRedirector($this->app->make('redirect'));
        $request->validateResolved();

        return $request;
    }
}
