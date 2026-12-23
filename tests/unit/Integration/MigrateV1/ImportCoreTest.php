<?php

namespace Tests\Integration\MigrateV1;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/** scripts/migrate-v1/import-core.php, run as the move from Engine 1.0 runs it, into a fresh database. */
class ImportCoreTest extends TestCase
{
    private const TIME = '2026-09-14 06:17:13';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-import-core-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/export', 0777, true);
        touch($this->root.'/core.sqlite');
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->root.'/core.sqlite',
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_an_sftp_login_of_a_deleted_account_does_not_stop_the_import(): void
    {
        $this->export('users', [$this->user(1, 'alice')]);
        $this->export('sftp_accounts', [
            $this->sftp(4, 220, 'gone_files'),
            $this->sftp(5, 1, 'alice_files'),
        ]);

        $output = $this->import();

        $this->assertSame([[5, 'alice_files']], $this->sftpRows());
        $this->assertStringContainsString('1 of 2 rows', $output);
        $this->assertStringContainsString('left out gone_files (id 4): its user_id 220 is not in users', $output);
    }

    /** A new account can be given the id of the deleted one and would own them. */
    public function test_no_row_of_a_deleted_account_is_imported(): void
    {
        $times = ['created_at' => self::TIME, 'updated_at' => self::TIME];
        $this->export('users', [$this->user(1, 'alice')]);
        $this->export('mysql_sso_users', [
            ['id' => 1, 'user_id' => 1, 'username' => 'alice_sso', 'details' => null] + $times,
            ['id' => 2, 'user_id' => 220, 'username' => 'gone_sso', 'details' => null] + $times,
        ]);
        $this->export('ip_subnets', [
            ['id' => 1, 'ip' => TestNetwork::private(0), 'mask' => 24, 'family' => 4, 'is_shared' => 0] + $times,
        ]);
        $this->export('ip_assigned', [
            ['id' => 1, 'user_id' => 1, 'ip_subnet_id' => 1, 'ip_address' => TestNetwork::private(5)] + $times,
            ['id' => 2, 'user_id' => 220, 'ip_subnet_id' => 1, 'ip_address' => TestNetwork::private(6)] + $times,
            ['id' => 3, 'user_id' => 1, 'ip_subnet_id' => 9, 'ip_address' => TestNetwork::private(7)] + $times,
        ]);

        $output = $this->import();

        $this->assertSame(['alice_sso'], DB::table('mysql_sso_users')->pluck('username')->all());
        $this->assertSame([1], DB::table('ip_assigned')->pluck('id')->all());
        $this->assertStringContainsString('left out gone_sso (id 2): its user_id 220 is not in users', $output);
        $this->assertStringContainsString('(id 3): its ip_subnet_id 9 is not in ip_subnets', $output);
    }

    public function test_the_first_of_two_rows_with_one_sftp_login_is_kept(): void
    {
        $this->export('users', [$this->user(1, 'alice')]);
        $this->export('sftp_accounts', [
            $this->sftp(4, 220, 'alice_files'),
            $this->sftp(5, 1, 'alice_files'),
            $this->sftp(6, 1, 'Alice_Files'),
        ]);

        $output = $this->import();

        $this->assertSame([[5, 'alice_files']], $this->sftpRows());
        $this->assertStringContainsString('left out Alice_Files (id 6): an earlier row has the same login', $output);
    }

    public function test_rows_get_the_changes_2x_migrations_make_to_existing_rows(): void
    {
        $this->export('users', [
            $this->user(1, 'alice', ['disk_space_limit' => 0, 'inodes_limit' => 0]),
            $this->user(2, 'bob', ['disk_space_limit' => 500, 'inodes_limit' => null]),
        ]);
        $this->export('domains', [[
            'id' => 1, 'user_id' => 1, 'type' => 'main', 'domain' => 'Shop.Example.test',
            'details' => ['aliases' => ['WWW.Example.test']],
            'created_at' => self::TIME, 'updated_at' => self::TIME,
        ]]);

        $this->import();

        $this->assertSame([-1, -1], $this->limits('alice'));
        $this->assertSame([500, null], $this->limits('bob'));
        $domain = DB::table('domains')->first();
        $this->assertSame('shop.example.test', $domain->domain);
        $this->assertSame(['www.example.test'], json_decode($domain->details, true)['aliases']);
    }

    /** Engine 1.0 let a site send from any address, the server's sending domain included. */
    public function test_a_moved_site_may_send_the_mail_it_could_send_on_1_0(): void
    {
        $this->export('users', [$this->user(1, 'alice', ['UID' => 1001])]);
        $this->export('settings', [$this->setting('exim', [
            'smarthost_provider' => 'smtp', 'smtp_host' => 'relay.example.test', 'sender_domain' => 'shop.example.test',
        ])]);

        $output = $this->import();

        $details = json_decode(DB::table('users')->value('details'), true);
        $this->assertSame([true, 1001], [$details['mail_any_sender'], $details['UID']]);
        $exim = json_decode(DB::table('settings')->where('name', 'exim')->value('value'), true);
        $this->assertSame(['', 'relay.example.test'], [$exim['sender_domain'], $exim['smtp_host']]);
        $this->assertStringContainsString('left out the mail settings\' sending domain shop.example.test', $output);
    }

    public function test_mail_settings_without_a_sending_domain_move_as_they_are(): void
    {
        $exim = ['smarthost_provider' => 'sendgrid', 'sender_domain' => ''];
        $this->export('users', [$this->user(1, 'alice')]);
        $this->export('settings', [$this->setting('exim', $exim)]);

        $output = $this->import();

        $this->assertSame(json_encode($exim), DB::table('settings')->where('name', 'exim')->value('value'));
        $this->assertStringNotContainsString('sending domain', $output);
    }

    /**
     * @param  array<string, string>  $value
     * @return array<string, mixed>
     */
    private function setting(string $name, array $value): array
    {
        return ['id' => 1, 'name' => $name, 'value' => json_encode($value), 'created_at' => self::TIME, 'updated_at' => self::TIME];
    }

    /** @param list<array<string, mixed>> $rows */
    private function export(string $table, array $rows): void
    {
        file_put_contents("{$this->root}/export/{$table}.json", json_encode($rows, JSON_THROW_ON_ERROR));
    }

    private function import(): string
    {
        $process = new Process(
            [PHP_BINARY, base_path('../scripts/migrate-v1/import-core.php'), $this->root.'/export'],
            null,
            ['CORE_DIR' => base_path(), 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->root.'/core.sqlite'],
        );
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        return $process->getOutput();
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function user(int $id, string $username, array $details = []): array
    {
        return [
            'id' => $id, 'username' => $username, 'domain' => $username.'.example.test', 'details' => (object) $details,
            'created_at' => self::TIME, 'updated_at' => self::TIME,
        ];
    }

    /** @return array<string, mixed> */
    private function sftp(int $id, int $userId, string $username): array
    {
        return [
            'id' => $id, 'user_id' => $userId, 'username' => $username, 'auth_method' => 'password', 'password' => 'hash',
            'public_key' => null, 'details' => null, 'created_at' => self::TIME, 'updated_at' => self::TIME,
        ];
    }

    /** @return list<array{int, string}> */
    private function sftpRows(): array
    {
        return DB::table('sftp_accounts')->orderBy('id')->get()->map(fn ($row) => [(int) $row->id, $row->username])->all();
    }

    /** @return array{?int, ?int} */
    private function limits(string $username): array
    {
        $details = json_decode(DB::table('users')->where('username', $username)->value('details'), true);

        return [$details['disk_space_limit'], $details['inodes_limit']];
    }
}
