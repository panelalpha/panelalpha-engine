<?php

/*
 * Engine 1.0 -> 2.x: loads the core records export-v1.sh wrote into a freshly installed 2.x core.
 * Run inside the core container: php import-core.php <dir of <table>.json files>
 *
 * Rows keep their ids, so domains, databases and tokens still point at their account. A column 2.x
 * no longer has is reported and dropped; a column 2.x added keeps its default. Refuses a core that
 * already holds projects.
 */

use App\Models\Admin;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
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

if (DB::table('users')->exists()) {
    fwrite(STDERR, "This core already has projects; import only into a fresh install.\n");
    exit(1);
}
// The installer creates it with its first token, which comes after the import.
$rootAdmin = Admin::rootAccount()->id;

// Encoded as Laravel encodes a JSON column, so the stored text matches what Engine 1.0 wrote.
$encode = fn ($value) => is_array($value) || is_object($value) ? json_encode($value) : $value;

try {
    DB::transaction(function () use ($dir, $tables, $settingsKept, $tokensSkipped, $rootAdmin, $encode): void {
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
                if ($table === 'settings') {
                    if (! in_array($row['name'], $settingsKept, true)) {
                        continue;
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
                DB::table($table)->insert($insert);
                $count++;
            }
            printf("  %-24s %d of %d rows%s\n", $table, $count, count($rows),
                $dropped === [] ? '' : '  (dropped v1 columns: '.implode(', ', array_keys($dropped)).')');
        }
    });
} catch (Throwable $e) {
    fwrite(STDERR, 'Import failed, nothing was written: '.$e->getMessage()."\n");
    exit(1);
}
echo "Core records imported.\n";
