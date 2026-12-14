<?php

namespace Tests\Integration\Http;

use App\Exceptions\AccountGoneException;
use App\Http\Middleware\Authenticate;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Deploy\DeployLog\DeployStatus;
use Illuminate\Support\Facades\Route;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A call that runs into a delete, whose command the broker refuses because the project's account is gone, answers as
 * the delete leaves the project, not 500.
 */
class AccountGoneHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $username = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->username = 'gone' . bin2hex(random_bytes(4));
        Route::post('/api/test-account-gone/{username}', static function () {
            throw new AccountGoneException("pa-root: refused: uid 1043 is no account\n");
        });
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs($this->username);
        parent::tearDown();
    }

    public function test_a_call_on_a_project_deleted_under_it_is_not_found(): void
    {
        $this->postJson("/api/test-account-gone/{$this->username}")
            ->assertNotFound()
            ->assertExactJson(['message' => 'Project not found']);
    }

    public function test_a_call_on_a_project_being_deleted_is_a_conflict_that_says_so(): void
    {
        $this->makeUser($this->username);
        (new DeployStatus(new DeployLogPaths($this->username)))->write([]);
        $delete = DeployLock::acquireFor($this->username, DeployLock::HOLDER_DELETE);

        try {
            $this->postJson("/api/test-account-gone/{$this->username}")
                ->assertStatus(409)
                ->assertJsonPath('problems.0.field', 'project')
                ->assertJsonPath('problems.0.code', 'project_busy')
                ->assertJsonPath('message', "Project '{$this->username}' is being deleted. Wait for it to finish.");
        } finally {
            $delete->release();
        }
    }
}
