<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\Compose\ComposeEnvironment;
use App\Lib\Deploy\Compose\ComposeYaml;
use App\Lib\Deploy\Env\EnvFileValues;
use App\Models\User;
use App\System\Filesystem;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\Dind\Strategy\ManifestDatabase;

/**
 * A run file a staging, clone, push or restore copied, with the source's database, address, uid:gid and home in it as
 * literals: each becomes this project's, here, in the compose files layered over it and in the env files beside it; a
 * value the project set never equals one, and stays.
 */
final class CopiedRunFile
{
    /** The env files a deploy writes beside the run file. */
    private const ENV_FILES = ['.env', '.env.default', EngineArtifacts::ENV_OVERRIDES, EngineArtifacts::ENV_COMPOSE];

    /** The widest mode an env file is written back with, as the deploy writes them. */
    private const ENV_MODE_CEILING = 0644;

    /**
     * The compose files a start layers over the run file: the override a recipe's hook or the repository wrote, the
     * copy of it a deploy layers in its place, and an app config's.
     */
    private const LAYERED_FILES = [
        Paths::CLIENT_OVERRIDE_FILENAME,
        EngineArtifacts::RUN_CLIENT_OVERRIDE,
        EngineArtifacts::RUN_COMPOSE_OVERRIDE,
    ];

    private const LAYERED_MODE_CEILING = 0644;

    /** Where a Rails deploy puts the secret_key_base it generated. */
    private const SECRET_KEY_BASE = 'SECRET_KEY_BASE';

    /** The generated secrets a deploy writes into the run file, by the name it writes them under. */
    private const GENERATED_SECRETS = [
        ComposeEnvironment::INSTANCE_SECRET => AccountSecrets::INSTANCE_SECRET,
        self::SECRET_KEY_BASE => AccountSecrets::SECRET_KEY_BASE,
    ];

    public function __construct(private DindProject $project) {}

    /**
     * @return bool whether the file changed
     */
    public function repointFrom(User $source, string $path): bool
    {
        return $this->repoint(new CopiedFromProject($source), $path);
    }

    /**
     * @return bool whether the file changed
     */
    public function repoint(CopiedFrom $source, string $path): bool
    {
        (new CopiedAccountUserFiles($this->project))->repointFrom($source, dirname($path));
        (new CopiedApiAccess($this->project))->repointIn($path);
        $database = $this->databaseValues($source);
        $keyed = $database + $this->secretValues($source);
        $address = $this->addressValues($source);
        $identity = $this->identityValues($source);
        $home = $this->homeValues($source);
        $this->repointEnvFiles(dirname($path), $keyed, $address + $home);
        if ($keyed === [] && $address === [] && $identity === [] && $home === []) {
            return false;
        }
        $pin = $database === [] ? null : $this->databasePin();

        $this->repointLayeredFiles(dirname($path), $keyed, $address, $identity, $home, $pin);

        return $this->repointRunFile($path, $keyed, $address, $identity, $home, $pin);
    }

    /**
     * @param  array<string, list<array{0: string, 1: string}>>  $keyed  the database values and the generated secrets, by key
     * @param  array<string, string>  $address
     * @param  array<string, string>  $identity
     * @param  array<string, string>  $home
     */
    private function repointRunFile(string $path, array $keyed, array $address, array $identity, array $home, ?string $pin): bool
    {
        $fs = $this->project->system()->filesystem();
        if (! $fs->fileExists($path)) {
            return false;
        }
        $fs->assertNotSymlink($path);

        return $this->repointComposeFile($fs, $path, EngineArtifacts::RUN_COMPOSE_MODE, $keyed, $address, $identity, $home, $pin);
    }

    /**
     * A link is left alone, as an env file's is; each file keeps its mode, no wider than a deploy writes one.
     *
     * @param  array<string, list<array{0: string, 1: string}>>  $keyed  the database values and the generated secrets, by key
     * @param  array<string, string>  $address
     * @param  array<string, string>  $identity
     * @param  array<string, string>  $home
     */
    private function repointLayeredFiles(string $projectDir, array $keyed, array $address, array $identity, array $home, ?string $pin): void
    {
        $fs = $this->project->system()->filesystem();
        foreach (self::LAYERED_FILES as $name) {
            $path = rtrim($projectDir, '/').'/'.$name;
            if (! $fs->fileExists($path) || $fs->isSymlink($path)) {
                continue;
            }
            $mode = sprintf('%o', ($fs->mode($path) ?? self::LAYERED_MODE_CEILING) & self::LAYERED_MODE_CEILING);
            $this->repointComposeFile($fs, $path, $mode, $keyed, $address, $identity, $home, $pin);
        }
    }

    /**
     * @param  array<string, list<array{0: string, 1: string}>>  $keyed  the database values and the generated secrets, by key
     * @param  array<string, string>  $address
     * @param  array<string, string>  $identity
     * @param  array<string, string>  $home
     */
    private function repointComposeFile(Filesystem $fs, string $path, string $mode, array $keyed, array $address, array $identity, array $home, ?string $pin): bool
    {
        $raw = $fs->fileGetContents($path);
        $compose = ComposeYaml::parse($raw);
        $services = is_array($compose['services'] ?? null) ? $compose['services'] : null;
        if ($compose === null || $services === null) {
            return false;
        }
        $repointed = self::repointedServices($services, $keyed, $address, $identity, $home, $pin);
        if ($repointed === $services) {
            return false;
        }
        $compose['services'] = $repointed;
        $fs->writeFileReplacingPath($path, ComposeYaml::dump($compose, $raw, 6, 2), $this->project->userModel()->getChownString(), $mode);

        return true;
    }

    /**
     * The source's stored env vars for this project: a value the deploy
     * derived from the source's database or address, or a path in its home, becomes this project's.
     *
     * @param  array<mixed>  $vars
     * @return array<mixed>
     */
    public function repointedEnvVars(CopiedFrom $source, array $vars): array
    {
        return self::repointedEnvironment($vars, $this->databaseValues($source) + $this->secretValues($source), $this->addressValues($source) + $this->homeValues($source));
    }

    /**
     * @param  array<string, list<array{0: string, 1: string}>>  $database
     * @param  array<string, string>  $places  the source's address and home against this project's
     */
    private function repointEnvFiles(string $projectDir, array $database, array $places): void
    {
        if ($database === [] && $places === []) {
            return;
        }
        foreach (self::ENV_FILES as $name) {
            $this->repointEnvFile(rtrim($projectDir, '/').'/'.$name, $database, $places);
        }
    }

    /**
     * A link is left alone: the file is the project's own, and writing it would
     * replace the link with whatever it points at.
     *
     * @param  array<string, list<array{0: string, 1: string}>>  $database
     * @param  array<string, string>  $places
     */
    private function repointEnvFile(string $path, array $database, array $places): void
    {
        $fs = $this->project->system()->filesystem();
        if (! $fs->fileExists($path) || $fs->isSymlink($path)) {
            return;
        }
        $contents = $fs->fileGetContents($path);
        $repointed = EnvFileValues::replaced(
            $contents,
            static fn (string $key, string $value): string => self::repointedValue($key, $value, $database, $places)
        );
        if ($repointed === $contents) {
            return;
        }
        $fs->writeFileReplacingPath(
            $path,
            $repointed,
            $this->project->userModel()->getChownString(),
            sprintf('%o', ($fs->mode($path) ?? 0600) & self::ENV_MODE_CEILING)
        );
    }

    /**
     * The source's database variables against this project's, by name, each
     * as written and as Compose-escaped.
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private function databaseValues(CopiedFrom $source): array
    {
        $from = $source->appDatabase();
        $to = AppDatabase::credentialsOf($this->project->userModel());
        if ($from === null || $to === null) {
            return [];
        }
        $fromEnv = ManifestDatabase::environment($from);
        $toEnv = ManifestDatabase::environment($to);
        $fromEscaped = ComposeEnvironment::escapedForCompose($fromEnv);
        $toEscaped = ComposeEnvironment::escapedForCompose($toEnv);
        $values = [];
        foreach ($fromEnv as $key => $value) {
            if ($value !== $toEnv[$key]) {
                $values[$key] = [[$value, $toEnv[$key]], [$fromEscaped[$key], $toEscaped[$key]]];
            }
        }

        return $values;
    }

    /**
     * The secrets a deploy generates from the account's name and salt ({@see AccountSecrets}), the source's against
     * this project's: the copy's next deploy writes its own, and until then it would answer with the source's. A
     * project under a deleted project's name has a salt of its own, so the same name is no reason to keep them.
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private function secretValues(CopiedFrom $source): array
    {
        if ($source->username() === '') {
            return [];
        }
        $values = [];
        foreach (self::GENERATED_SECRETS as $key => $purpose) {
            $renewed = $this->renewed($source, $purpose);
            if ($renewed[0] !== $renewed[1]) {
                $values[$key] = [$renewed];
            }
        }

        return $values;
    }

    /** @return array{0: string, 1: string} */
    private function renewed(CopiedFrom $source, string $purpose): array
    {
        $project = $this->project->userModel();

        return [
            AccountSecrets::ofAccount($source->username(), $source->details(), $purpose),
            AccountSecrets::ofAccount((string) $project->username, $project->getDetails(), $purpose),
        ];
    }

    /**
     * The source's public URL, under either scheme, and its bare host, against
     * this project's.
     *
     * @return array<string, string>
     */
    private function addressValues(CopiedFrom $source): array
    {
        $from = $source->publicUrl();
        $to = Networking::publicUrlOf($this->project->userModel());
        $fromHost = is_string($from) ? (string) parse_url($from, PHP_URL_HOST) : '';
        $toHost = is_string($to) ? (string) parse_url($to, PHP_URL_HOST) : '';
        if ($fromHost === '' || $toHost === '' || $fromHost === $toHost) {
            return [];
        }

        return [
            "https://{$fromHost}" => (string) $to,
            "http://{$fromHost}" => (string) $to,
            $fromHost => $toHost,
        ];
    }

    /**
     * The source account's `uid:gid`, and its bare uid, against this
     * project's: what a generated service's `user:` holds.
     *
     * @return array<string, string>
     */
    private function identityValues(CopiedFrom $source): array
    {
        $to = $this->project->userModel();
        $ids = [$source->uid(), $source->gid(), $to->getUid(), $to->getGid()];
        if (in_array(null, $ids, true) || [$ids[0], $ids[1]] === [$ids[2], $ids[3]]) {
            return [];
        }

        return ["{$ids[0]}:{$ids[1]}" => "{$ids[2]}:{$ids[3]}", (string) $ids[0] => (string) $ids[2]];
    }

    /**
     * The source account's home against this project's: where a generated service bind-mounts
     * the account's own directories from, such as its Composer cache.
     *
     * @return array<string, string>
     */
    private function homeValues(CopiedFrom $source): array
    {
        $from = rtrim($source->homeDir(), '/');
        $to = rtrim($this->project->userModel()->getHomeDir(), '/');
        if ($from === '' || $to === '' || $from === $to) {
            return [];
        }

        return [$from => $to];
    }

    /**
     * @param  array<mixed>  $services
     * @param  array<string, list<array{0: string, 1: string}>>  $keyed  the database values and the generated secrets, by key
     * @param  array<string, string>  $address
     * @param  array<string, string>  $identity
     * @param  array<string, string>  $home
     * @return array<mixed>
     */
    private static function repointedServices(array $services, array $keyed, array $address, array $identity, array $home, ?string $pin): array
    {
        foreach ($services as $name => $service) {
            if (! is_array($service)) {
                continue;
            }
            $services[$name] = self::repointedService($service, $keyed, $address, $identity, $home, $pin);
        }

        return $services;
    }

    /**
     * @param  array<mixed>  $service
     * @param  array<string, list<array{0: string, 1: string}>>  $database
     * @param  array<string, string>  $address
     * @param  array<string, string>  $identity
     * @param  array<string, string>  $home
     * @return array<mixed>
     */
    private static function repointedService(array $service, array $database, array $address, array $identity, array $home, ?string $pin): array
    {
        if (is_array($service['environment'] ?? null)) {
            $service['environment'] = self::repointedEnvironment($service['environment'], $database, $address);
        }
        if ($pin !== null && is_array($service['extra_hosts'] ?? null)) {
            $service['extra_hosts'] = self::repinnedHosts($service['extra_hosts'], $pin);
        }
        if ((is_string($service['user'] ?? null) || is_int($service['user'] ?? null))
            && array_key_exists((string) $service['user'], $identity)
        ) {
            $service['user'] = $identity[(string) $service['user']];
        }
        if ($home !== [] && is_array($service['volumes'] ?? null)) {
            $service['volumes'] = self::rehomedVolumes($service['volumes'], $home);
        }

        return $service;
    }

    /**
     * Bind sources under the source's home moved under this project's, in the
     * short `source:target[:mode]` form and the long one alike.
     *
     * @param  array<mixed>  $volumes
     * @param  array<string, string>  $home
     * @return array<mixed>
     */
    private static function rehomedVolumes(array $volumes, array $home): array
    {
        return array_map(static function (mixed $volume) use ($home): mixed {
            if (is_string($volume)) {
                $separator = strpos($volume, ':');

                return $separator === false
                    ? $volume
                    : self::rehomedPath(substr($volume, 0, $separator), $home).substr($volume, $separator);
            }
            if (is_array($volume) && ($volume['type'] ?? null) === 'bind' && is_string($volume['source'] ?? null)) {
                $volume['source'] = self::rehomedPath($volume['source'], $home);
            }

            return $volume;
        }, $volumes);
    }

    /**
     * @param  array<string, string>  $home
     */
    private static function rehomedPath(string $path, array $home): string
    {
        foreach ($home as $from => $to) {
            if ($path === $from || str_starts_with($path, $from.'/')) {
                return $to.substr($path, strlen($from));
            }
        }

        return $path;
    }

    /**
     * The `extra_hosts` entry this account resolves the database name with,
     * which depends on the network the account is on.
     */
    private function databasePin(): ?string
    {
        return AppDatabase::extraHosts($this->project)[0] ?? null;
    }

    /**
     * @param  array<mixed>  $environment
     * @param  array<string, list<array{0: string, 1: string}>>  $database
     * @param  array<string, string>  $address
     * @return array<mixed>
     */
    private static function repointedEnvironment(array $environment, array $database, array $address): array
    {
        if (array_is_list($environment)) {
            return array_map(
                static fn (mixed $entry): mixed => is_string($entry) ? self::repointedEntry($entry, $database, $address) : $entry,
                $environment
            );
        }
        foreach ($environment as $key => $value) {
            if (is_string($value)) {
                $environment[$key] = self::repointedValue((string) $key, $value, $database, $address);
            }
        }

        return $environment;
    }

    /**
     * @param  array<string, list<array{0: string, 1: string}>>  $database
     * @param  array<string, string>  $address
     */
    private static function repointedEntry(string $entry, array $database, array $address): string
    {
        $separator = strpos($entry, '=');
        if ($separator === false) {
            return $entry;
        }
        $key = substr($entry, 0, $separator);

        return $key.'='.self::repointedValue($key, substr($entry, $separator + 1), $database, $address);
    }

    /**
     * @param  array<string, list<array{0: string, 1: string}>>  $database
     * @param  array<string, string>  $address
     */
    private static function repointedValue(string $key, string $value, array $database, array $address): string
    {
        foreach ($database[$key] ?? [] as [$from, $to]) {
            if ($value === $from) {
                return $to;
            }
        }

        return self::repointedAddress($value, $address);
    }

    /**
     * @param  array<string, string>  $address
     */
    private static function repointedAddress(string $value, array $address): string
    {
        foreach ($address as $from => $to) {
            if ($value === $from) {
                return $to;
            }
            if (str_starts_with($value, $from.'/')) {
                return $to.substr($value, strlen($from));
            }
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $hosts  a list of `name:address` or a name => address map
     * @return array<mixed>
     */
    private static function repinnedHosts(array $hosts, string $pin): array
    {
        [$name, $address] = explode(':', $pin, 2);
        if (! array_is_list($hosts)) {
            return array_key_exists($name, $hosts) ? array_replace($hosts, [$name => $address]) : $hosts;
        }

        return array_map(
            static fn (mixed $entry): mixed => is_string($entry) && str_starts_with($entry, $name.':') ? $pin : $entry,
            $hosts
        );
    }
}
