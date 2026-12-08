<?php

namespace Tests\Support;

/** A manifest.json as a template create or a backup writes it, for a container or a PHP hosting WordPress project. */
final class StoredManifestFixture
{
    public const string SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /**
     * @param  array<string, mixed>  $changes  merged over the document, a null value removing its key
     * @return array<string, mixed>
     */
    public static function container(array $changes = []): array
    {
        return self::merged([
            'schema_version' => 1,
            'engine' => ['version' => '2.5.0'],
            'backup' => ['id' => null, 'kind' => 'template', 'note' => null, 'contents' => ['files' => true, 'databases' => true], 'created_at' => '2026-11-30T12:00:00Z'],
            'project' => [
                'username' => 'shop', 'runtime' => 'container', 'template' => 'dind', 'domain' => 'shop.example.test',
                'main_domain' => 'shop.example.test', 'public_url' => 'https://shop.example.test', 'home_dir' => '/home/shop',
                'uid' => 1201, 'gid' => 1201, 'app_path' => null, 'status' => 'suspended', 'suspended' => true,
            ],
            'mysql' => [
                'prefix' => 'shop_',
                'databases' => ['shop_app', 'shop_extra'],
                'app_database' => 'shop_app',
                'users' => [
                    ['name' => 'shop_app', 'sign_in' => ['plugin' => 'mysql_native_password', 'authentication_string' => '*'.str_repeat('A', 40)], 'grants' => ['shop_app' => 'ALL PRIVILEGES']],
                    ['name' => 'shop_ex', 'sign_in' => ['plugin' => 'mysql_native_password', 'authentication_string' => '*'.str_repeat('B', 40)], 'grants' => ['shop_extra' => 'SELECT, INSERT, UPDATE', 'other_db' => 'ALL PRIVILEGES']],
                ],
            ],
            'deploy' => ['snapshot' => ['deploy_strategy' => 'compose', 'deploy_port' => 8080, 'not_copied' => 'x'], 'source' => ['type' => 'git'], 'credentials_not_included' => []],
            'environment' => ['env_vars' => ['APP_KEY' => 'base64:abc'], 'app_credentials' => ['username' => 'admin'], 'app_database_password' => 'db-pass'],
            'domains' => [['domain' => 'shop.example.test', 'type' => 'main', 'details' => ['document_root' => '/shop.example.test/public_html'], 'certificate' => ['kind' => 'none']]],
            'wordpress' => [],
            'items' => [
                self::item('files.tar.gz', 'files', 'files', 100),
                self::item('panelalpha.tar.gz', 'config', 'panelalpha', 10),
                self::item('volume-db_data.tar.gz', 'volume', 'db_data', 50, ['docker_name' => 'project_db_data']),
                self::item('database-shop_app.sql.gz', 'database', 'shop_app', 20),
                self::item('database-shop_extra.sql.gz', 'database', 'shop_extra', 5),
                ['file' => 'manifest.json', 'size_bytes' => 1, 'type' => 'manifest', 'name' => 'manifest', 'sha256' => self::SHA],
            ],
            'incomplete' => [],
        ], $changes);
    }

    /**
     * Backup 12 of project `shop`, as that project's engine wrote it; $base is the template manifest it differs from.
     *
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>|null  $base
     * @return array<string, mixed>
     */
    public static function backup(array $changes = [], ?array $base = null): array
    {
        return self::merged(self::merged($base ?? self::container(), ['backup' => ['id' => 12, 'kind' => 'manual']]), $changes);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public static function wordPress(array $changes = []): array
    {
        return self::container(self::merged([
            'project' => ['runtime' => 'php_hosting', 'template' => null, 'app_path' => '/home/shop/shop.example.test/public_html'],
            'mysql' => [
                'databases' => ['shop_wp', 'shop_extra'],
                'app_database' => null,
                'users' => [['name' => 'shop_wpu', 'sign_in' => ['plugin' => 'mysql_native_password', 'authentication_string' => '*'.str_repeat('C', 40)], 'grants' => ['shop_wp' => 'ALL PRIVILEGES']]],
            ],
            'environment' => [],
            'wordpress' => [
                'home' => 'https://shop.example.test', 'siteurl' => 'https://shop.example.test',
                'document_root' => 'public_html', 'install_path' => 'public_html',
                'version' => '6.8.1', 'woocommerce' => ['version' => '9.4.2'],
            ],
            'items' => [
                self::item('home.tar.gz', 'files', 'home', 100, ['scope' => 'home']),
                self::item('database-shop_wp.sql.gz', 'database', 'shop_wp', 20),
                self::item('database-shop_extra.sql.gz', 'database', 'shop_extra', 5),
            ],
        ], $changes));
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public static function json(array $document): string
    {
        return (string) json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, mixed>
     */
    public static function item(string $file, string $type, string $name, int $size, array $extra = []): array
    {
        return ['file' => $file, 'size_bytes' => $size, 'type' => $type, 'name' => $name, 'sha256' => self::SHA, ...$extra];
    }

    /**
     * Objects merge key by key; a list or a scalar replaces what was there.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function merged(array $base, array $changes): array
    {
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($base[$key]);
            } elseif (is_array($value) && ! array_is_list($value) && is_array($base[$key] ?? null) && ! array_is_list($base[$key]) && $value !== []) {
                $base[$key] = self::merged($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }
}
