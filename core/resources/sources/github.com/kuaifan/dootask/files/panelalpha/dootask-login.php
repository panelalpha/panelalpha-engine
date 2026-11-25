<?php
/*
 * Gives DooTask's seeded admin the engine's login, the way the end of
 * `./cmd install` resets it with docker/mysql/repassword.sh: the seeders ship
 * admin@dootask.com and test@dootask.com with public default passwords.
 *
 * Only while a user still has its seeded password hash, so a password changed
 * in DooTask is never overwritten by a redeploy. The test user gets a random
 * password nobody holds. The hash is repassword.sh's: md5(md5(password) . encrypt).
 */

const SEEDED = [
    1 => '7d996ac317f1b9db564750ef3b8790fc', // admin@dootask.com
    2 => '7eedd4cbf70da996d21f641bcc6cb412', // test@dootask.com
];

$email = getenv('DOOTASK_ADMIN_EMAIL') ?: '';
$password = getenv('DOOTASK_ADMIN_PASSWORD') ?: '';
if ($email === '' || $password === '') {
    fwrite(STDERR, "[dootask] No engine login in app-credentials.env; the seeded admin is left as it is\n");
    exit(0);
}

$env = [];
foreach (file('/var/www/.env', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    if (preg_match('/^([A-Z_][A-Z0-9_]*)=(.*)$/', $line, $m)) {
        $env[$m[1]] = trim($m[2], "\"'");
    }
}

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s', $env['DB_HOST'], $env['DB_PORT'] ?? '3306', $env['DB_DATABASE']),
    $env['DB_USERNAME'],
    $env['DB_PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$users = ($env['DB_PREFIX'] ?? '') . 'users';

$update = $pdo->prepare("UPDATE `{$users}` SET email = ?, encrypt = ?, password = ? WHERE userid = ? AND password = ?");
foreach (SEEDED as $userid => $seededHash) {
    $encrypt = substr(bin2hex(random_bytes(3)), 0, 6);
    if ($userid === 1) {
        $newEmail = $email;
        $newPassword = $password;
    } else {
        $newEmail = 'test@dootask.com';
        $newPassword = bin2hex(random_bytes(16));
    }
    $update->execute([$newEmail, $encrypt, md5(md5($newPassword) . $encrypt), $userid, $seededHash]);
    if ($update->rowCount() > 0) {
        fwrite(STDERR, $userid === 1
            ? "[dootask] The admin signs in as {$newEmail} with the engine's password\n"
            : "[dootask] The seeded test user's public password was replaced\n");
    }
}
