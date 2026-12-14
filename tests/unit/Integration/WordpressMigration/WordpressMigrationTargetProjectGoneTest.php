<?php

namespace Tests\Integration\WordpressMigration;

use App\Models\WordpressMigration;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Once the project an import writes into is deleted, every later step fails on what the missing site answers and a
 * resume can only fail the same way, so both name the deleted project instead.
 */
class WordpressMigrationTargetProjectGoneTest extends WordpressMigrationTestCase
{
    use WithTargetTables;

    private const PROJECT = 'shop';

    private const SITE_ANSWER = 'The destination REST API answered 404 at /wp-json/panelalpha-migrator/v1/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTargetTables();
        DB::table('users')->insert(['username' => self::PROJECT, 'domain' => 'shop.example.com']);
    }

    protected function tearDown(): void
    {
        $this->dropTargetTables();
        parent::tearDown();
    }

    public function test_a_step_failing_after_the_project_was_deleted_says_the_project_is_gone(): void
    {
        $migration = $this->importInto(self::PROJECT);
        DB::table('users')->where('username', self::PROJECT)->delete();

        $message = $this->failAtRemoteSync($migration);

        $this->assertStringContainsString("The destination project '".self::PROJECT."' no longer exists", $message);
        $this->assertStringContainsString('start a new import', $message);
        $migration->refresh();
        $this->assertSame(WordpressMigration::STATUS_FAILED, $migration->status);
        $log = $migration->step_log;
        $last = end($log);
        $this->assertSame(WordpressMigration::STEP_REMOTE_SYNC, $last['step']);
        $this->assertSame($message, $last['message'] ?? null);
    }

    public function test_a_step_failing_while_the_project_is_there_keeps_its_own_message(): void
    {
        $migration = $this->importInto(self::PROJECT);

        $this->assertSame(self::SITE_ANSWER, $this->failAtRemoteSync($migration));
    }

    public function test_a_resume_after_the_project_was_deleted_is_refused_naming_it(): void
    {
        $migration = $this->importInto(self::PROJECT);
        $this->failAtRemoteSync($migration);
        DB::table('users')->where('username', self::PROJECT)->delete();

        try {
            $migration->fresh()->resume();
            $this->fail('The resume must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("The destination project '".self::PROJECT."' no longer exists", $e->getMessage());
        }

        $this->assertSame(WordpressMigration::STATUS_FAILED, $migration->fresh()->status);
    }

    public function test_a_resume_while_the_project_is_there_is_taken(): void
    {
        $migration = $this->importInto(self::PROJECT);
        $this->failAtRemoteSync($migration);

        $migration->fresh()->resume();

        $this->assertNotSame(WordpressMigration::STATUS_FAILED, $migration->fresh()->status);
    }

    private function importInto(string $project): WordpressMigration
    {
        $migration = WordpressMigration::start(sourceUrl: 'https://example.com', username: 'admin', password: 'gone-secret');
        $migration->storeTargetProject($project);

        return $migration;
    }

    private function failAtRemoteSync(WordpressMigration $migration): string
    {
        $executed = [];
        try {
            $this->advance($migration, $this->recordingSequence($executed, [
                WordpressMigration::STEP_REMOTE_SYNC => new RuntimeException(self::SITE_ANSWER),
            ]));
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        $this->fail('The remote sync step must fail');
    }
}
