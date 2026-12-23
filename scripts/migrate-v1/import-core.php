<?php

/*
 * Engine 1.0 -> 2.x: loads the core records export-v1.sh wrote into a freshly installed 2.x core.
 * Run inside the core container: php import-core.php <dir of <table>.json files>
 *
 * Rows keep their ids, so domains, databases and tokens still point at their account. A column 2.x
 * does not have is reported and dropped; a column 2.x added keeps its default. A row of an account that
 * is gone is reported and left out: Engine 1.0 kept some of them when it deleted an account, 2.x refuses
 * its SFTP logins, and a new account given the old id would inherit the rest. Refuses a core that already
 * holds projects.
 *
 * Engine 1.0 let a site send mail from any address, 2.x only from its own domains and never from the server's
 * sending domain: every moved account keeps `mail.any_sender` on, and that domain is left out.
 */

use App\Models\Admin;
use App\System\Project\Settings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$core = getenv('CORE_DIR') ?: '/var/www/html';
require $core.'/vendor/autoload.php';
$app = require $core.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$dir = rtrim($argv[1] ?? '', '/');
if ($dir === '' || ! is_dir($dir)) {
    fwrite(STDERR, "usage: php import-core.php <export dir>\n");
    exit(2);
}

// Parents first: domains, databases and accounts reference users.
$tables = [
    'users', 'domains', 'mysql_databases', 'mysql_users', 'mysql_sso_users', 'ftp_accounts', 'sftp_accounts',
    'ip_subnets', 'ip_assigned', 'ipv4_nat_maps', 'personal_access_tokens', 'settings',
];
// The v1 install's own identity (license, package source) and runtime bookkeeping do not carry over.
$settingsKept = ['modsec', 'exim'];
$tokensSkipped = ['migration-inventory'];
// They change rows, not the schema, and ran at install, before there were any.
$dataMigrations = [
    '2025_12_09_160305_update_old_home_dirs',
    '2026_04_16_000000_lowercase_existing_domain_names',
    '2026_12_12_000000_store_no_disk_or_inode_limit_as_unlimited',
];

if (DB::table('users')->exists()) {
    fwrite(STDERR, "This core already has projects; import only into a fresh install.\n");
    exit(1);
}
// The installer creates it with its first token, which comes after the import.
$rootAdmin = Admin::rootAccount()->id;

// Encoded as Laravel encodes a JSON column, so the stored text matches what Engine 1.0 wrote.
$encode = fn ($value) => is_array($value) || is_object($value) ? json_encode($value) : $value;

/** The mail settings as they move. */
$withoutSendingDomain = function (?string $exim): ?string {
    $config = json_decode((string) $exim, true);
    if (! is_array($config) || empty($config['sender_domain'])) {
        return $exim;
    }
    printf("  left out the mail settings' sending domain %s: 2.x refuses it from every site\n", $config['sender_domain']);

    return json_encode(['sender_domain' => ''] + $config);
};

/** Why this row stays behind, or null when it moves. */
$refusal = function (string $table, array $row): ?string {
    foreach (['user_id' => 'users', 'ip_subnet_id' => 'ip_subnets'] as $column => $parent) {
        if (isset($row[$column]) && DB::table($parent)->where('id', $row[$column])->doesntExist()) {
            return "its {$column} {$row[$column]} is not in {$parent}";
        }
    }
    if ($table === 'sftp_accounts' && DB::table($table)->where('username', $row['username'])->exists()) {
        return 'an earlier row has the same login';
    }

    return null;
};

try {
    DB::transaction(function () use ($dir, $tables, $settingsKept, $tokensSkipped, $dataMigrations, $rootAdmin, $encode, $refusal, $withoutSendingDomain): void {
        foreach ($tables as $table) {
            $file = "{$dir}/{$table}.json";
            if (! is_file($file)) {
                continue;
            }
            // Objects stay objects, so an empty {} in a JSON column is not written back as [].
            $rows = array_map(fn ($row) => (array) $row, json_decode(file_get_contents($file), false, 512, JSON_THROW_ON_ERROR));
            if (! Schema::hasTable($table)) {
                printf("  %-24s SKIPPED: no such table in 2.x (%d rows)\n", $table, count($rows));

                continue;
            }
            $columns = array_flip(Schema::getColumnListing($table));
            $dropped = [];
            $leftOut = [];
            $count = 0;
            foreach ($rows as $row) {
                if ($table === 'personal_access_tokens') {
                    if (in_array($row['name'], $tokensSkipped, true)) {
                        continue;
                    }
                    // Keeps its id: a token is `<id>|<secret>` and Sanctum finds it by that id. 2.x has no
                    // token yet here; the installer makes its own after the import.
                    $row['tokenable_id'] = $rootAdmin;
                }
                if ($table === 'users') {
                    $row['details'] = [Settings::DETAIL_MAIL_ANY_SENDER => true] + (array) ($row['details'] ?? []);
                }
                if ($table === 'settings') {
                    if (! in_array($row['name'], $settingsKept, true)) {
                        continue;
                    }
                    if ($row['name'] === 'exim') {
                        $row['value'] = $withoutSendingDomain($row['value']);
                    }
                    DB::table('settings')->updateOrInsert(['name' => $row['name']], [
                        'value' => $encode($row['value']),
                        'created_at' => $row['created_at'],
                        'updated_at' => $row['updated_at'],
                    ]);
                    $count++;

                    continue;
                }
                $insert = [];
                foreach ($row as $column => $value) {
                    if (! isset($columns[$column])) {
                        $dropped[$column] = true;

                        continue;
                    }
                    $insert[$column] = $encode($value);
                }
                $reason = $refusal($table, $insert);
                if ($reason !== null) {
                    $leftOut[] = sprintf('%s (id %s): %s', $row['username'] ?? $row['domain'] ?? $row['database'] ?? $row['user'] ?? $row['ip_address'] ?? $table, $row['id'] ?? '?', $reason);

                    continue;
                }
                DB::table($table)->insert($insert);
                $count++;
            }
            printf("  %-24s %d of %d rows%s\n", $table, $count, count($rows),
                $dropped === [] ? '' : '  (dropped v1 columns: '.implode(', ', array_keys($dropped)).')');
            foreach ($leftOut as $line) {
                printf("    left out %s\n", $line);
            }
        }
        foreach ($dataMigrations as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }
    });
} catch (Throwable $e) {
    fwrite(STDERR, 'Import failed, nothing was written: '.$e->getMessage()."\n");
    exit(1);
}
echo "Core records imported.\n";
