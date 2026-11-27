<?php

namespace Tests\Unit\Deploy\Credentials;

use App\Lib\Deploy\Credentials\AppCredentials;
use App\Lib\Deploy\Credentials\CredentialSpec;
use App\Lib\Deploy\Platform\ManifestException;
use PHPUnit\Framework\TestCase;

/**
 * A login the app takes only while it creates its database (`database_volume`): its password is reported once a
 * deploy has seen that database created after the login was stored, and an account whose database is older is told
 * to use its own password or the app's reset instead.
 */
class SeededLoginTest extends TestCase
{
    private const STORED_AT = '2026-11-20T10:00:00+00:00';

    private const RESET = 'docker compose exec -u peertube peertube npm run reset-password -- -u root';

    private function spec(?string $reset = self::RESET): CredentialSpec
    {
        $spec = CredentialSpec::parse(array_filter([
            'login_path' => '/login',
            'database_volume' => 'db',
            'password_reset' => $reset,
            'fields' => [
                'PEERTUBE_ADMIN_EMAIL' => ['kind' => 'email', 'value' => 'ops@acme.test'],
                'PT_INITIAL_ROOT_PASSWORD' => ['kind' => 'password'],
            ],
        ]), fn (string $m) => new ManifestException($m));
        $this->assertNotNull($spec);

        return $spec;
    }

    /** @return array<string, mixed> */
    private function firstDeploy(?CredentialSpec $spec = null): array
    {
        $stored = AppCredentials::reconcile($spec ?? $this->spec(), null, [], static fn (string $p): ?array => null, self::STORED_AT)['stored'];
        $this->assertNotNull($stored);

        return $stored;
    }

    /** @return list<string> */
    private static function names(array $revealed): array
    {
        return array_column($revealed['fields'], 'name');
    }

    public function test_a_fresh_install_reports_the_generated_login_once_its_database_is_created_with_it(): void
    {
        $stored = $this->firstDeploy();
        $this->assertSame('db', $stored['database_volume']);
        $this->assertSame(self::RESET, $stored['password_reset']);
        $this->assertArrayNotHasKey('seeded', $stored, 'Undecided until the app has started.');
        $this->assertSame('db', AppCredentials::undecidedDatabaseVolume($stored));

        $stored = AppCredentials::decideSeeded($stored, '2026-11-20T10:00:41Z');

        $this->assertTrue($stored['seeded']);
        $this->assertNull(AppCredentials::undecidedDatabaseVolume($stored), 'Decided once.');
        $revealed = AppCredentials::reveal($stored, 'https://tube.example.com');
        $this->assertSame(['PEERTUBE_ADMIN_EMAIL', 'PT_INITIAL_ROOT_PASSWORD'], self::names($revealed));
        $this->assertSame($stored['fields']['PT_INITIAL_ROOT_PASSWORD']['value'], $revealed['fields'][1]['value']);
        $this->assertNull($revealed['note']);
        $this->assertSame('https://tube.example.com/login', $revealed['login_url']);
    }

    public function test_the_same_second_counts_as_created_with_it(): void
    {
        $this->assertTrue(AppCredentials::decideSeeded($this->firstDeploy(), '2026-11-20T10:00:00Z')['seeded']);
    }

    public function test_an_older_database_reports_no_password_and_says_what_to_use(): void
    {
        $stored = AppCredentials::decideSeeded($this->firstDeploy(), '2026-10-02T08:15:00Z');

        $this->assertFalse($stored['seeded']);
        $revealed = AppCredentials::reveal($stored, 'https://tube.example.com');
        $this->assertTrue($revealed['available']);
        $this->assertSame(['PEERTUBE_ADMIN_EMAIL'], self::names($revealed), 'The email is still right; the password is not reported.');
        $this->assertSame(
            'This app was installed before PanelAlpha set its admin login; use the password you set, or reset it with `'.self::RESET.'`.',
            $revealed['note']
        );
        $this->assertStringNotContainsString($stored['fields']['PT_INITIAL_ROOT_PASSWORD']['value'], (string) json_encode($revealed));
    }

    public function test_without_a_reset_command_the_note_names_the_apps_own_reset(): void
    {
        $stored = AppCredentials::decideSeeded($this->firstDeploy($this->spec(null)), '2026-10-02T08:15:00Z');

        $this->assertSame(
            "This app was installed before PanelAlpha set its admin login; use the password you set, or the app's own password reset.",
            AppCredentials::reveal($stored, null)['note']
        );
    }

    public function test_an_undecided_login_reports_no_password_until_a_deploy_checks(): void
    {
        $revealed = AppCredentials::reveal($this->firstDeploy(), null);

        $this->assertSame(['PEERTUBE_ADMIN_EMAIL'], self::names($revealed));
        $this->assertStringStartsWith('PanelAlpha has not yet seen this app create its database', (string) $revealed['note']);
    }

    public function test_a_record_from_before_its_recipe_named_the_volume_is_judged_by_the_recipe(): void
    {
        $preFix = [
            'fields' => [
                'PEERTUBE_ADMIN_EMAIL' => ['kind' => 'email', 'value' => 'ops@acme.test'],
                'PT_INITIAL_ROOT_PASSWORD' => ['kind' => 'password', 'value' => 'NeverTakenByTheApp42x'],
            ],
            'login_path' => '/login',
            'created_at' => self::STORED_AT,
        ];

        $this->assertSame(['PEERTUBE_ADMIN_EMAIL', 'PT_INITIAL_ROOT_PASSWORD'], self::names(AppCredentials::reveal($preFix, null)));
        $judged = AppCredentials::reveal($preFix, null, $this->spec());
        $this->assertSame(['PEERTUBE_ADMIN_EMAIL'], self::names($judged));
        $this->assertStringContainsString('`'.self::RESET.'`', (string) $judged['note']);
    }

    public function test_the_decision_stands_across_redeploys_until_the_password_changes(): void
    {
        $seeded = AppCredentials::decideSeeded($this->firstDeploy(), '2026-11-20T10:00:41Z');
        $noFile = static fn (string $p): ?array => null;

        $redeployed = AppCredentials::reconcile($this->spec(), $seeded, [], $noFile)['stored'];
        $this->assertTrue($redeployed['seeded']);

        $overridden = AppCredentials::reconcile($this->spec(), $seeded, ['PT_INITIAL_ROOT_PASSWORD' => 'Owner-Chosen-42'], $noFile)['stored'];
        $this->assertFalse($overridden['seeded'], 'The existing database still holds the password it was created with.');
        $this->assertSame([], array_filter(
            AppCredentials::reveal($overridden, null)['fields'],
            static fn (array $f): bool => $f['kind'] === 'password'
        ));
    }

    public function test_a_marker_beside_the_same_passwords_vouches_for_an_undecided_login(): void
    {
        $stored = $this->firstDeploy();
        $file = ['PEERTUBE_ADMIN_EMAIL' => 'ops@acme.test', 'PT_INITIAL_ROOT_PASSWORD' => $stored['fields']['PT_INITIAL_ROOT_PASSWORD']['value']];

        $this->assertTrue(AppCredentials::vouchedFor($stored, $file)['seeded']);
        $this->assertArrayNotHasKey('seeded', AppCredentials::vouchedFor($stored, null), 'No marker.');
        $this->assertArrayNotHasKey(
            'seeded',
            AppCredentials::vouchedFor($stored, ['PT_INITIAL_ROOT_PASSWORD' => 'another'] + $file),
            'The marker stood beside other passwords.'
        );
        $decided = AppCredentials::decideSeeded($stored, '2026-10-02T08:15:00Z');
        $this->assertFalse(AppCredentials::vouchedFor($decided, $file)['seeded'], 'A decision is not overturned.');
    }

    public function test_a_copy_knows_the_login_was_seeded_only_when_its_source_did(): void
    {
        $stored = $this->firstDeploy();

        $this->assertFalse(AppCredentials::copied($stored)['seeded']);
        $this->assertTrue(AppCredentials::copied(AppCredentials::decideSeeded($stored, '2026-11-20T10:00:41Z'))['seeded']);
    }

    public function test_a_login_without_a_database_volume_is_reported_as_before(): void
    {
        $spec = CredentialSpec::parse(['fields' => ['PW' => ['kind' => 'password']]], fn (string $m) => new ManifestException($m));
        $stored = AppCredentials::reconcile($spec, null, [], static fn (string $p): ?array => null)['stored'];

        $this->assertSame(['fields', 'login_path', 'created_at'], array_keys($stored));
        $this->assertNull(AppCredentials::undecidedDatabaseVolume($stored));
        $this->assertSame(['PW'], self::names(AppCredentials::reveal($stored, null)));
        $this->assertNull(AppCredentials::reveal($stored, null)['note']);
    }
}
