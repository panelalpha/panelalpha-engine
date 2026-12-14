<?php

namespace Tests\Integration\WordpressMigration;

use App\System\Project\PhpHosting\WordPress\Migration\MigrationTransfer;
use App\System\Project\PhpHosting\WordPress\Migration\SourceHttpResponse;
use App\System\Project\PhpHosting\WordPress\Migration\SourceSite;
use App\System\Project\PhpHosting\WordPress\Migration\SourceWordpressClient;
use App\Models\WordpressMigration;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSourceHttpClient;

/**
 * Different HTTP codes before and after .htaccess remove the file and leave a warning.
 */
class WordpressMigrationHtaccessTest extends WordpressMigrationTestCase
{
    public function test_http_status_change_removes_htaccess_and_warns(): void
    {
        Queue::fake();
        Sleep::fake();

        $http = new FakeSourceHttpClient();
        // migration status → completed
        $http->pushHandler(fn (): SourceHttpResponse => new SourceHttpResponse(
            json_encode([
                'success' => true,
                'status' => [
                    'status' => 'completed',
                    'phase' => 'completed',
                    'migration_id' => 'mig-1',
                ],
            ], JSON_THROW_ON_ERROR),
            200,
        ));
        // transfer-htaccess success
        $http->pushHandler(fn (): SourceHttpResponse => new SourceHttpResponse(
            json_encode([
                'success' => true,
                'transferred' => true,
            ], JSON_THROW_ON_ERROR),
            200,
        ));

        $client = new SourceWordpressClient($http);
        $client->useSite(new SourceSite('https://example.com'));
        $client->useSourceToken(self::SOURCE_TOKEN);

        $removed = [];
        $statuses = [200, 500];
        $transfer = new MigrationTransfer(
            $client,
            static function () use (&$statuses): int {
                return array_shift($statuses) ?? 500;
            },
            static function (string $url) use (&$removed): void {
                $removed[] = $url;
            },
        );

        $migration = WordpressMigration::start(
            sourceUrl: 'https://example.com',
            username: 'admin',
            password: 'pw',
        );
        $migration->target_label = 'examplecom-abcd.panelalpha.online';
        $migration->storePluginMigrationId('mig-1');
        $migration->save();

        $transfer->finalize(
            $migration,
            'mig-1',
            'https://examplecom-abcd.panelalpha.online',
        );

        $this->assertSame(['https://examplecom-abcd.panelalpha.online'], $removed);

        $migration->refresh();
        $logJson = json_encode($migration->step_log, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Skipped keeping transferred .htaccess', $logJson);
        $this->assertStringContainsString('200', $logJson);
        $this->assertStringContainsString('500', $logJson);
    }

    /**
     * The plugin reports finalized while the destination's files are still being swapped: a request served then runs a
     * mix of old and new core and dies with a 500. The probe and the plugin's .htaccess call landed in that second, and
     * the finished import failed.
     */
    public function test_a_destination_that_answers_500_for_a_moment_does_not_fail_a_finished_transfer(): void
    {
        Queue::fake();
        Sleep::fake();
        $http = new FakeSourceHttpClient();
        $http->pushHandler(fn (): SourceHttpResponse => self::completed());
        $http->pushHandler(fn (): SourceHttpResponse => new SourceHttpResponse(
            json_encode(['code' => 'destination_error', 'message' => 'Destination returned error 500: {"code":"internal_server_error"}'], JSON_THROW_ON_ERROR),
            500,
        ));
        $http->pushHandler(fn (): SourceHttpResponse => new SourceHttpResponse(
            json_encode(['success' => true, 'transferred' => true], JSON_THROW_ON_ERROR),
            200,
        ));
        $statuses = [500, 500, 200, 500, 200, 200];
        $removed = [];
        $transfer = new MigrationTransfer(
            $this->client($http),
            static function () use (&$statuses): int {
                return array_shift($statuses) ?? 200;
            },
            static function (string $url) use (&$removed): void {
                $removed[] = $url;
            },
        );
        $migration = WordpressMigration::start(sourceUrl: 'https://example.com', username: 'admin', password: 'pw');

        $this->assertTrue($transfer->finalize($migration, 'mig-1', 'https://examplecom-abcd.panelalpha.online'));

        $this->assertSame([], $removed, 'the destination answered 200 before and after, so .htaccess stays');
        $this->assertSame([], $migration->fresh()->step_log ?? []);
        $this->assertSame(2, count(array_filter($http->calls, static fn (array $call): bool => str_contains((string) ($call['url'] ?? ''), 'transfer-htaccess'))));
    }

    /** Guard: a plugin refusal that is not the destination's 5xx still fails at once. */
    public function test_another_htaccess_refusal_still_fails_the_finalize(): void
    {
        Queue::fake();
        Sleep::fake();
        $http = new FakeSourceHttpClient();
        $http->pushHandler(fn (): SourceHttpResponse => self::completed());
        $http->pushHandler(fn (): SourceHttpResponse => new SourceHttpResponse(
            json_encode(['code' => 'forbidden', 'message' => 'Invalid migrator token'], JSON_THROW_ON_ERROR),
            403,
        ));
        $transfer = new MigrationTransfer($this->client($http), static fn (): int => 200, static function (): void {});
        $migration = WordpressMigration::start(sourceUrl: 'https://example.com', username: 'admin', password: 'pw');

        $this->expectExceptionMessage('Invalid migrator token');
        $transfer->finalize($migration, 'mig-1', 'https://examplecom-abcd.panelalpha.online');
    }

    /** Guard: a destination the transferred .htaccess breaks for good still has it removed. */
    public function test_a_destination_that_keeps_answering_500_after_htaccess_has_it_removed(): void
    {
        Queue::fake();
        Sleep::fake();
        $http = new FakeSourceHttpClient();
        $http->pushHandler(fn (): SourceHttpResponse => self::completed());
        $http->pushHandler(fn (): SourceHttpResponse => new SourceHttpResponse(
            json_encode(['success' => true, 'transferred' => true], JSON_THROW_ON_ERROR),
            200,
        ));
        $statuses = [200];
        $removed = [];
        $transfer = new MigrationTransfer(
            $this->client($http),
            static function () use (&$statuses): int {
                return array_shift($statuses) ?? 500;
            },
            static function (string $url) use (&$removed): void {
                $removed[] = $url;
            },
        );
        $migration = WordpressMigration::start(sourceUrl: 'https://example.com', username: 'admin', password: 'pw');

        $transfer->finalize($migration, 'mig-1', 'https://examplecom-abcd.panelalpha.online');

        $this->assertSame(['https://examplecom-abcd.panelalpha.online'], $removed);
        $this->assertStringContainsString('HTTP status changed from 200 to 500', json_encode($migration->fresh()->step_log, JSON_THROW_ON_ERROR));
    }

    private static function completed(): SourceHttpResponse
    {
        return new SourceHttpResponse(
            json_encode(['success' => true, 'status' => ['status' => 'completed', 'phase' => 'completed']], JSON_THROW_ON_ERROR),
            200,
        );
    }

    private function client(FakeSourceHttpClient $http): SourceWordpressClient
    {
        $client = new SourceWordpressClient($http);
        $client->useSite(new SourceSite('https://example.com'));
        $client->useSourceToken(self::SOURCE_TOKEN);

        return $client;
    }

    public function test_same_http_status_keeps_htaccess(): void
    {
        Queue::fake();

        $http = new FakeSourceHttpClient();
        $http->pushHandler(fn (): SourceHttpResponse => new SourceHttpResponse(
            json_encode([
                'success' => true,
                'status' => ['status' => 'completed', 'phase' => 'completed'],
            ], JSON_THROW_ON_ERROR),
            200,
        ));
        $http->pushHandler(fn (): SourceHttpResponse => new SourceHttpResponse(
            json_encode(['success' => true, 'transferred' => true], JSON_THROW_ON_ERROR),
            200,
        ));

        $client = new SourceWordpressClient($http);
        $client->useSite(new SourceSite('https://example.com'));
        $client->useSourceToken(self::SOURCE_TOKEN);

        $removed = [];
        $transfer = new MigrationTransfer(
            $client,
            static fn (): int => 200,
            static function () use (&$removed): void {
                $removed[] = true;
            },
        );

        $migration = WordpressMigration::start(
            sourceUrl: 'https://example.com',
            username: 'admin',
            password: 'pw',
        );

        $transfer->finalize($migration, 'mig-1', 'https://examplecom-abcd.panelalpha.online');

        $this->assertSame([], $removed);
        $this->assertSame([], $migration->fresh()->step_log ?? []);
    }
}
