<?php

namespace App\Lib\Backup\Stored;

use App\Lib\Backup\ManifestKey\ManifestEncryption;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\ManifestKey\SealedManifest;
use App\Lib\Backup\ManifestKey\SecretFields;
use App\Lib\Project\Create\CreateShape;
use App\Models\User;
use App\Rules\DomainName;
use App\System\Project\Backup\Manifest\AccessSection;
use App\System\Project\Backup\Manifest\BackupManifest;
use App\System\Services\Mysql;
use App\System\Services\Pgsql\NameLimits;
use App\System\UsernamePolicy;
use InvalidArgumentException;

/**
 * The manifest.json of a backup in a store, a template's or a project's, read as input this engine does not trust:
 * another engine, or anyone with the store's credentials, may have written it. Every value a restore uses is checked
 * here, against a size, a count or a pattern, before anything reads it. Sealed secret values are opened here, all or none.
 */
final class StoredManifest
{
    public const int MAX_BYTES = 8 * 1024 * 1024;

    public const int MAX_ITEMS = 256;

    private const int MAX_ITEM_BYTES = 1024 ** 4;

    public const string TEMPLATE = 'template';

    /** The sections a restore reads; one the manifest could not describe leaves nothing to restore from. */
    public const array RESTORED_SECTIONS = ['project', 'mysql', 'domains', 'environment', 'deploy', 'wordpress'];

    private const string KIND = '/^[a-z][a-z0-9_-]{0,31}$/D';

    private const string SHA256 = '/^[0-9a-f]{64}$/D';

    private const string VOLUME_NAME = '/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/D';

    private const string MYSQL_PREFIX = '/^[a-z][a-z0-9_-]{0,31}_$/D';

    private const string MYSQL_USER = '/^[A-Za-z0-9_-]{1,80}$/D';

    private const string NATIVE_HASH = '/^\*[0-9A-F]{40}$/D';

    private const string PLUGIN = '/^[a-z0-9_]{1,64}$/D';

    private const string NATIVE_PASSWORD = 'mysql_native_password';

    private const string ABSOLUTE_PATH = '~^/[A-Za-z0-9._@+ /-]{0,1023}$~D';

    private const string RELATIVE_PATH = '~^[A-Za-z0-9._@+ /-]{0,1024}$~D';

    private const string VERSION = '/^[0-9][0-9A-Za-z.+-]{0,31}$/D';

    private const string ENV_KEY = '/^[A-Za-z_][A-Za-z0-9_.-]{0,254}$/D';

    /** The database privileges MariaDB lists for a grant on one database. */
    private const array PRIVILEGES = [
        'ALL', 'ALL PRIVILEGES', 'ALTER', 'ALTER ROUTINE', 'CREATE', 'CREATE ROUTINE', 'CREATE TEMPORARY TABLES',
        'CREATE VIEW', 'DELETE', 'DELETE HISTORY', 'DROP', 'EVENT', 'EXECUTE', 'INDEX', 'INSERT', 'LOCK TABLES',
        'REFERENCES', 'SELECT', 'SHOW CREATE ROUTINE', 'SHOW VIEW', 'TRIGGER', 'UPDATE',
    ];

    /**
     * @param  array<string, mixed>  $document
     * @param  list<array{file: string, type: string, name: string, sha256: string, size_bytes: int, scope?: string, docker_name?: string}>  $items
     * @param  array<string, array{plugin: ?string, hash: ?string, grants: array<string, string>}>  $users
     * @param  array<string, mixed>  $wordpress
     */
    private function __construct(
        private array $document,
        private string $sha256,
        private array $items,
        private array $users,
        private array $wordpress,
        private ?SealedManifest $sealed = null,
    ) {}

    /**
     * @param  ManifestKeyring|null  $keys  the backup keys sealed values are opened with; none without it
     *
     * @throws InvalidArgumentException naming what the manifest gets wrong
     */
    public static function parse(string $json, ?ManifestKeyring $keys = null): self
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The manifest is larger than '.self::MAX_BYTES.' bytes.');
        }
        $document = json_decode($json, true, 64);
        if (! is_array($document) || array_is_list($document)) {
            throw new InvalidArgumentException('The manifest is not a JSON object.');
        }
        self::assertVersion($document);
        $sealed = ManifestEncryption::isSealed($document) ? SealedManifest::read($document, $keys) : null;
        $document = $sealed === null ? $document : $sealed->read;
        self::assertHeader($document);
        self::assertProject(self::object($document, 'project'));
        $mysql = self::object($document, 'mysql');
        self::assertMysql($mysql);
        self::assertDomains($document['domains'] ?? []);
        self::assertEnvironment(self::object($document, 'environment'));
        $runtime = (string) self::object($document, 'project')['runtime'];

        return new self(
            $document,
            hash('sha256', $json),
            self::listedItems($document, $runtime === CreateShape::RUNTIME_CONTAINER),
            self::users($mysql),
            self::checkedWordPress(self::object($document, 'wordpress')),
            $sealed,
        );
    }

    /** @return array<string, mixed> the manifest as it is shown: `{"encrypted": true}` for a sealed secret value, `{"hidden": true}` for a plain one */
    public function document(): array
    {
        return $this->sealed === null ? SecretFields::hidden($this->document) : $this->sealed->shown;
    }

    /** @return array{cipher: string, key_fingerprint: string, readable: bool}|null how its secret values are sealed; null when they are plain */
    public function encryption(): ?array
    {
        return $this->sealed?->describe();
    }

    /** The fingerprint of the backup key its secret values need and this engine does not hold; null when it can read them. */
    public function missingKey(): ?string
    {
        return $this->sealed === null || $this->sealed->readable ? null : $this->sealed->fingerprint;
    }

    /** The checksum of the manifest itself, which a queued restore compares again when it runs. */
    public function sha256(): string
    {
        return $this->sha256;
    }

    public function runtime(): string
    {
        return (string) $this->project()['runtime'];
    }

    public function runsInContainers(): bool
    {
        return $this->runtime() === CreateShape::RUNTIME_CONTAINER;
    }

    /** What wrote it: `template`, or a backup's kind such as `manual` or `scheduled`. */
    public function kind(): string
    {
        return (string) self::object($this->document, 'backup')['kind'];
    }

    public function isTemplate(): bool
    {
        return $this->kind() === self::TEMPLATE;
    }

    /** The id the backup has on the engine that wrote it; null for a template, which has none. */
    public function backupId(): ?int
    {
        return self::intOrNull(self::object($this->document, 'backup')['id'] ?? null);
    }

    /** @return array{files: bool, databases: bool} */
    public function contents(): array
    {
        $contents = self::object(self::object($this->document, 'backup'), 'contents');

        return ['files' => ($contents['files'] ?? true) === true, 'databases' => ($contents['databases'] ?? true) === true];
    }

    public function isWhole(): bool
    {
        return $this->contents() === ['files' => true, 'databases' => true] && in_array('files', array_column($this->items, 'type'), true);
    }

    /** @return list<string> the sections the engine that wrote it could not describe */
    public function incomplete(): array
    {
        return array_values(array_map(
            static fn (array $part): string => (string) $part['section'],
            $this->document['incomplete'],
        ));
    }

    /** @throws InvalidArgumentException unless this is a template's manifest, which describes a whole project */
    public function assertTemplate(): void
    {
        if (! $this->isTemplate()) {
            throw new InvalidArgumentException('The manifest does not describe a template.');
        }
        if ($this->contents() !== ['files' => true, 'databases' => true]) {
            throw new InvalidArgumentException('The template does not hold both the files and the databases.');
        }
        if ($this->incomplete() !== []) {
            throw new InvalidArgumentException('The manifest says it could not describe every part of its project.');
        }
        if (! $this->isWhole()) {
            throw new InvalidArgumentException('The manifest lists no files to restore.');
        }
    }

    public function createdAt(): ?string
    {
        $created = self::object($this->document, 'backup')['created_at'] ?? null;

        return is_string($created) ? $created : null;
    }

    public function username(): string
    {
        return (string) $this->project()['username'];
    }

    public function domain(): string
    {
        return (string) $this->project()['domain'];
    }

    public function mainDomain(): ?string
    {
        return self::stringOrNull($this->project()['main_domain'] ?? null);
    }

    public function homeDir(): string
    {
        return rtrim((string) $this->project()['home_dir'], '/');
    }

    public function uid(): ?int
    {
        return self::intOrNull($this->project()['uid'] ?? null);
    }

    public function gid(): ?int
    {
        return self::intOrNull($this->project()['gid'] ?? null);
    }

    public function publicUrl(): ?string
    {
        return self::stringOrNull($this->project()['public_url'] ?? null);
    }

    /** Where WordPress was installed on PHP hosting, absolute below the home; null when none was recorded. */
    public function appPath(): ?string
    {
        return self::stringOrNull($this->project()['app_path'] ?? null);
    }

    public function mysqlPrefix(): string
    {
        return (string) self::object($this->document, 'mysql')['prefix'];
    }

    /** @return list<string> */
    public function databases(): array
    {
        return array_values(array_map(strval(...), self::object($this->document, 'mysql')['databases'] ?? []));
    }

    public function appDatabase(): ?string
    {
        return self::stringOrNull(self::object($this->document, 'mysql')['app_database'] ?? null);
    }

    /** @return list<string> */
    public function mysqlUsers(): array
    {
        return array_keys($this->users);
    }

    /** @return array<string, string> database => privileges, only on the backup's own databases */
    public function grantsOf(string $user): array
    {
        return $this->users[$user]['grants'] ?? [];
    }

    public function pluginOf(string $user): ?string
    {
        return $this->users[$user]['plugin'] ?? null;
    }

    public function passwordHashOf(string $user): ?string
    {
        return $this->users[$user]['hash'] ?? null;
    }

    /** The mysql_native_password hash $user signed in with, null when it signed in any other way. */
    public function nativePasswordHashOf(string $user): ?string
    {
        return $this->pluginOf($user) === self::NATIVE_PASSWORD ? $this->passwordHashOf($user) : null;
    }

    /** @return array<string, mixed> the details the deploy settled on, as {@see User::copiedDeploySnapshot()} keeps them */
    public function deploySnapshot(): array
    {
        $snapshot = self::object($this->document, 'deploy')['snapshot'] ?? [];

        return User::copiedDeploySnapshot(is_array($snapshot) ? $snapshot : []);
    }

    /** @return array<string, mixed> the env vars and app secrets of a container project */
    public function environment(): array
    {
        return self::object($this->document, 'environment');
    }

    /** @return array<string, mixed> the site password (its hash opened) and IP rules, as {@see AccessSection} wrote them */
    public function access(): array
    {
        return self::object($this->document, 'access');
    }

    /** The main domain's document root below the home, as its domain row recorded it; null when none is recorded. */
    public function mainDocumentRoot(): ?string
    {
        foreach ($this->document['domains'] ?? [] as $domain) {
            if (is_array($domain) && ($domain['type'] ?? null) === 'main') {
                return self::stringOrNull(self::object($domain, 'details')['document_root'] ?? null);
            }
        }

        return null;
    }

    public function isWordPress(): bool
    {
        return $this->wordpress !== [];
    }

    /** @return array<string, mixed> the WordPress section, empty without WordPress */
    public function wordPress(): array
    {
        return $this->wordpress;
    }

    /** @return list<array{file: string, type: string, name: string, sha256: string, size_bytes: int, scope?: string, docker_name?: string}> */
    public function items(): array
    {
        return $this->items;
    }

    /** @return list<string> the files the folder must hold besides the manifest */
    public function files(): array
    {
        return array_column($this->items, 'file');
    }

    public function sizeBytes(): int
    {
        return (int) array_sum(array_column($this->items, 'size_bytes'));
    }

    /** @return array<string, mixed> */
    private function project(): array
    {
        return self::object($this->document, 'project');
    }

    /**
     * A plain manifest has schema_version 1, one with sealed values 2.
     *
     * @param  array<string, mixed>  $document
     */
    private static function assertVersion(array $document): void
    {
        $version = $document['schema_version'] ?? null;
        if (is_int($version) && $version > ManifestEncryption::SCHEMA_VERSION) {
            throw new UnsupportedManifestVersion("The manifest has schema_version {$version}, written by a later engine; this one reads up to ".ManifestEncryption::SCHEMA_VERSION.'.');
        }
        if ($version !== (ManifestEncryption::isSealed($document) ? ManifestEncryption::SCHEMA_VERSION : BackupManifest::VERSION)) {
            throw new InvalidArgumentException('This engine reads manifest schema_version '.BackupManifest::VERSION.', and '
                .ManifestEncryption::SCHEMA_VERSION.' for a manifest whose secret values are sealed (`encryption`).');
        }
    }

    /** @param  array<string, mixed>  $document */
    private static function assertHeader(array $document): void
    {
        $backup = self::object($document, 'backup');
        if (! is_string($backup['kind'] ?? null) || preg_match(self::KIND, $backup['kind']) !== 1) {
            throw new InvalidArgumentException('backup.kind is not a kind of backup.');
        }
        $id = $backup['id'] ?? null;
        if ($id !== null && (! is_int($id) || $id < 1)) {
            throw new InvalidArgumentException('backup.id is not a backup id.');
        }
        self::assertIncomplete($document['incomplete'] ?? null);
    }

    private static function assertIncomplete(mixed $incomplete): void
    {
        if (! is_array($incomplete) || ! array_is_list($incomplete) || count($incomplete) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('incomplete must be a list of the sections the manifest could not describe.');
        }
        foreach ($incomplete as $part) {
            if (! is_array($part) || ! is_string($part['section'] ?? null) || strlen($part['section']) > 64) {
                throw new InvalidArgumentException('incomplete holds an entry that names no section.');
            }
        }
    }

    /** @param  array<string, mixed>  $project */
    private static function assertProject(array $project): void
    {
        $runtime = $project['runtime'] ?? null;
        if (! in_array($runtime, CreateShape::RUNTIMES, true)) {
            throw new InvalidArgumentException('project.runtime must be one of: '.implode(', ', CreateShape::RUNTIMES).'.');
        }
        if (! is_string($project['username'] ?? null) || ! UsernamePolicy::isWellFormed($project['username'])) {
            throw new InvalidArgumentException('project.username is not a project name.');
        }
        self::assertDomain('project.domain', $project['domain'] ?? null);
        if (($project['main_domain'] ?? null) !== null) {
            self::assertDomain('project.main_domain', $project['main_domain']);
        }
        self::assertPath('project.home_dir', $project['home_dir'] ?? null, self::ABSOLUTE_PATH, false);
        self::assertPath('project.app_path', $project['app_path'] ?? null, self::ABSOLUTE_PATH, true);
        self::assertUrl('project.public_url', $project['public_url'] ?? null, true);
        foreach (['uid', 'gid'] as $id) {
            $value = $project[$id] ?? null;
            if ($value !== null && (! is_int($value) || $value < 0 || $value > 2 ** 31)) {
                throw new InvalidArgumentException("project.{$id} must be a number.");
            }
        }
    }

    /** @param  array<string, mixed>  $mysql */
    private static function assertMysql(array $mysql): void
    {
        $prefix = $mysql['prefix'] ?? null;
        if (! is_string($prefix) || preg_match(self::MYSQL_PREFIX, $prefix) !== 1) {
            throw new InvalidArgumentException('mysql.prefix is not a MySQL prefix.');
        }
        $databases = $mysql['databases'] ?? [];
        if (! is_array($databases) || ! array_is_list($databases) || count($databases) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('mysql.databases must be a list of at most '.self::MAX_ITEMS.' names.');
        }
        foreach ([...$databases, ...(($mysql['app_database'] ?? null) === null ? [] : [$mysql['app_database']])] as $database) {
            if (! is_string($database) || ! self::isDatabaseName($database, $prefix)) {
                throw new InvalidArgumentException('mysql lists a database that is not a name under its prefix.');
            }
        }
        $users = $mysql['users'] ?? [];
        if (! is_array($users) || ! array_is_list($users) || count($users) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('mysql.users must be a list of at most '.self::MAX_ITEMS.' users.');
        }
    }

    private static function isDatabaseName(string $name, string $prefix): bool
    {
        return strlen($name) <= 64 && Mysql::isValidDatabaseName($name) && str_starts_with($name, $prefix);
    }

    /**
     * @param  array<string, mixed>  $mysql
     * @return array<string, array{plugin: ?string, hash: ?string, grants: array<string, string>}>
     */
    private static function users(array $mysql): array
    {
        $prefix = (string) $mysql['prefix'];
        $databases = array_map(strval(...), $mysql['databases'] ?? []);
        $users = [];
        foreach ($mysql['users'] ?? [] as $user) {
            $name = is_array($user) ? ($user['name'] ?? null) : null;
            if (! is_string($name) || preg_match(self::MYSQL_USER, $name) !== 1 || ! str_starts_with($name, $prefix) || isset($users[$name])) {
                throw new InvalidArgumentException('mysql.users holds a user that is not a name under its prefix, or one twice.');
            }
            $users[$name] = [
                ...self::signIn(self::object($user, 'sign_in')),
                'grants' => self::grants(self::object($user, 'grants'), $databases),
            ];
        }

        return $users;
    }

    /**
     * @param  array<string, mixed>  $signIn
     * @return array{plugin: ?string, hash: ?string}
     */
    private static function signIn(array $signIn): array
    {
        $plugin = $signIn['plugin'] ?? null;
        $hash = $signIn['authentication_string'] ?? null;
        if ($plugin !== null && (! is_string($plugin) || preg_match(self::PLUGIN, $plugin) !== 1)) {
            throw new InvalidArgumentException('A MySQL user\'s sign_in.plugin is not a plugin name.');
        }

        return [
            'plugin' => $plugin,
            'hash' => is_string($hash) && preg_match(self::NATIVE_HASH, $hash) === 1 ? $hash : null,
        ];
    }

    /**
     * Grants on another project's database are left out: a restore makes only the backup's own.
     *
     * @param  array<string, mixed>  $grants
     * @param  list<string>  $databases
     * @return array<string, string>
     */
    private static function grants(array $grants, array $databases): array
    {
        $kept = [];
        foreach ($grants as $database => $privileges) {
            if (! in_array((string) $database, $databases, true)) {
                continue;
            }
            if (! is_string($privileges) || ! self::arePrivileges($privileges)) {
                throw new InvalidArgumentException("The grant on '{$database}' names something that is not a database privilege.");
            }
            $kept[(string) $database] = $privileges;
        }

        return $kept;
    }

    private static function arePrivileges(string $privileges): bool
    {
        foreach (explode(',', $privileges) as $privilege) {
            if (! in_array(trim($privilege), self::PRIVILEGES, true)) {
                return false;
            }
        }

        return true;
    }

    private static function assertDomains(mixed $domains): void
    {
        if (! is_array($domains) || ! array_is_list($domains) || count($domains) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('domains must be a list of at most '.self::MAX_ITEMS.' domains.');
        }
        foreach ($domains as $domain) {
            if (! is_array($domain)) {
                throw new InvalidArgumentException('domains holds an entry that is not an object.');
            }
            self::assertPath('a domain\'s document_root', self::object($domain, 'details')['document_root'] ?? null, self::ABSOLUTE_PATH, true);
        }
    }

    /** @param  array<string, mixed>  $environment */
    private static function assertEnvironment(array $environment): void
    {
        $vars = $environment['env_vars'] ?? null;
        if ($vars !== null && (! is_array($vars) || (array_is_list($vars) && $vars !== []))) {
            throw new InvalidArgumentException('environment.env_vars must be an object.');
        }
        foreach (is_array($vars) ? $vars : [] as $key => $value) {
            if (preg_match(self::ENV_KEY, (string) $key) !== 1 || ($value !== null && ! is_scalar($value))) {
                throw new InvalidArgumentException('environment.env_vars holds a name or a value an env var cannot have.');
            }
        }
        $credentials = $environment['app_credentials'] ?? null;
        $password = $environment['app_database_password'] ?? null;
        if (($credentials !== null && ! is_array($credentials)) || ($password !== null && ! is_string($password))) {
            throw new InvalidArgumentException('environment.app_credentials or app_database_password has the wrong type.');
        }
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>
     */
    private static function checkedWordPress(array $section): array
    {
        if ($section === []) {
            return [];
        }
        self::assertUrl('wordpress.home', $section['home'] ?? null, false);
        self::assertUrl('wordpress.siteurl', $section['siteurl'] ?? null, false);
        self::assertPath('wordpress.document_root', $section['document_root'] ?? null, self::RELATIVE_PATH, true);
        self::assertPath('wordpress.install_path', $section['install_path'] ?? null, self::RELATIVE_PATH, true);
        self::assertSoftwareVersion('wordpress.version', $section['version'] ?? null);
        self::assertSoftwareVersion('wordpress.woocommerce.version', self::object($section, 'woocommerce')['version'] ?? null);

        return $section;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<array{file: string, type: string, name: string, sha256: string, size_bytes: int, scope?: string, docker_name?: string}>
     */
    private static function listedItems(array $document, bool $container): array
    {
        $listed = $document['items'] ?? null;
        if (! is_array($listed) || ! array_is_list($listed) || count($listed) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('items must be a list of at most '.self::MAX_ITEMS.' items.');
        }
        $items = [];
        foreach ($listed as $item) {
            if (is_array($item) && ($item['type'] ?? null) === BackupManifest::TYPE) {
                continue;
            }
            $items[] = self::item($item, $container);
        }
        if (count($items) !== count(array_unique(array_column($items, 'file')))) {
            throw new InvalidArgumentException('The manifest lists one file twice.');
        }

        return $items;
    }

    /** @return array{file: string, type: string, name: string, sha256: string, size_bytes: int, scope?: string, docker_name?: string} */
    private static function item(mixed $item, bool $container): array
    {
        if (! is_array($item) || ! is_string($item['file'] ?? null) || ! is_string($item['type'] ?? null) || ! is_string($item['name'] ?? null)) {
            throw new InvalidArgumentException('A manifest item has no file, type and name.');
        }
        $file = $item['file'];
        if (self::expectedFile($item, $container) !== $file) {
            throw new InvalidArgumentException("The manifest item '".mb_substr($file, 0, 80)."' is not one a backup of its runtime holds.");
        }
        $size = $item['size_bytes'] ?? null;
        if (! is_string($item['sha256'] ?? null) || preg_match(self::SHA256, $item['sha256']) !== 1 || ! is_int($size) || $size < 0 || $size > self::MAX_ITEM_BYTES) {
            throw new InvalidArgumentException("The manifest item '{$file}' has no checksum and size.");
        }

        return [
            'file' => $file,
            'type' => $item['type'],
            'name' => $item['name'],
            'sha256' => $item['sha256'],
            'size_bytes' => $size,
            ...($item['type'] === 'files' && ! $container ? ['scope' => 'home'] : []),
            ...($item['type'] === 'volume' ? ['docker_name' => (string) $item['docker_name']] : []),
        ];
    }

    /** @param  array<array-key, mixed>  $item */
    private static function expectedFile(array $item, bool $container): ?string
    {
        $name = (string) $item['name'];

        return match ($item['type']) {
            'files' => $container ? ($name === 'files' ? 'files.tar.gz' : null) : ($name === 'home' ? 'home.tar.gz' : null),
            'config' => $container && $name === 'panelalpha' ? 'panelalpha.tar.gz' : null,
            'volume' => $container && self::isVolume($name, $item['docker_name'] ?? null) ? "volume-{$name}.tar.gz" : null,
            'database' => strlen($name) <= 64 && Mysql::isValidDatabaseName($name) ? "database-{$name}.sql.gz" : null,
            'pgsql_database' => strlen($name) <= NameLimits::DATABASE && Mysql::isValidDatabaseName($name) ? "pgsql-database-{$name}.sql.gz" : null,
            default => null,
        };
    }

    private static function isVolume(string $name, mixed $dockerName): bool
    {
        return preg_match(self::VOLUME_NAME, $name) === 1 && is_string($dockerName) && preg_match(self::VOLUME_NAME, $dockerName) === 1;
    }

    private static function assertDomain(string $field, mixed $domain): void
    {
        if (! is_string($domain) || preg_match(DomainName::REGEX, $domain) !== 1) {
            throw new InvalidArgumentException("{$field} is not a domain name.");
        }
    }

    private static function assertPath(string $field, mixed $path, string $pattern, bool $nullable): void
    {
        if ($path === null && $nullable) {
            return;
        }
        if (! is_string($path) || preg_match($pattern, $path) !== 1 || in_array('..', explode('/', $path), true)) {
            throw new InvalidArgumentException("{$field} is not a path this engine takes.");
        }
    }

    private static function assertUrl(string $field, mixed $url, bool $nullable): void
    {
        if ($url === null && $nullable) {
            return;
        }
        if (! is_string($url) || strlen($url) > 2048 || preg_match('~^https?://[^\s/?#]+~i', $url) !== 1) {
            throw new InvalidArgumentException("{$field} is not an http(s) URL.");
        }
    }

    private static function assertSoftwareVersion(string $field, mixed $version): void
    {
        if ($version !== null && (! is_string($version) || preg_match(self::VERSION, $version) !== 1)) {
            throw new InvalidArgumentException("{$field} is not a version.");
        }
    }

    /**
     * @param  array<array-key, mixed>  $parent
     * @return array<string, mixed>
     */
    private static function object(array $parent, string $key): array
    {
        $value = $parent[$key] ?? null;

        return is_array($value) && ! array_is_list($value) ? $value : [];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }
}
