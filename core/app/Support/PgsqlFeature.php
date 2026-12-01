<?php

namespace App\Support;

use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Privileged\RootEngineCompose;
use App\System\Services\Pgsql;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Whether this engine offers PostgreSQL databases, and the switch that turns
 * it on and off.
 *
 * Off by default: sites-pgsql sits behind the `pgsql` compose profile and no
 * other, so it runs only on an engine whose operator asked for it. The switch
 * is the {@see self::SETTING} row, which php-fpm and the queue read; `pae`, which
 * runs as root, also puts the profile in compose's `.env`, so every later
 * `docker compose up` (an update, a reboot) keeps sites-pgsql running. The
 * container is started, removed and asked whether it answers through the root
 * broker, since core has no Docker of its own.
 */
class PgsqlFeature
{
    public const PROFILE = 'pgsql';

    public const PASSWORD_KEY = 'USERS_PGSQL_ROOT_PASSWORD';

    public const SETTING = 'pgsql_enabled';

    private const PROFILES_KEY = 'COMPOSE_PROFILES';

    private const PASSWORD_LENGTH = 24;

    private const READY_SECONDS = 60;

    public function __construct(private readonly System $system) {}

    public function enabled(): bool
    {
        return Setting::query()->where('name', self::SETTING)->value('value') === '1';
    }

    /**
     * Whether sites-pgsql answers right now, whatever the switch says. Asked
     * over TCP: while a new data directory is initialised, the entrypoint runs
     * a temporary server on the socket alone and then restarts it.
     */
    public function running(): bool
    {
        return $this->system->runProcess($this->compose()->sitesPgsqlReady(), [], 30)->isSuccessful();
    }

    /** Switched on and answering: nothing left for {@see enable()} to do. */
    public function alreadyOn(): bool
    {
        return $this->enabled() && $this->running();
    }

    /** Switched off and not running: nothing left for {@see disable()} to do. */
    public function alreadyOff(): bool
    {
        return ! $this->enabled() && ! $this->running();
    }

    /**
     * Puts the profile in compose's `.env` and starts sites-pgsql, then waits
     * until it accepts connections before the switch is turned on. A password
     * is generated first when none is written down. Runs as root, from `pae`.
     */
    public function enable(int $readySeconds = self::READY_SECONDS): void
    {
        $env = $this->env();
        if (trim((string) $env->get(self::PASSWORD_KEY)) === '') {
            $env->set([self::PASSWORD_KEY => Str::password(self::PASSWORD_LENGTH, symbols: false)]);
        }
        if (! in_array(self::PROFILE, $this->profiles(), true)) {
            $env->set([self::PROFILES_KEY => implode(',', [...$this->profiles(), self::PROFILE])]);
        }

        $this->system->exec($this->compose()->upWithoutDependencies(Pgsql::SERVICE), [], 600);
        $this->waitUntilReady($readySeconds);
        Setting::set(self::SETTING, '1');
    }

    /**
     * Stops and removes sites-pgsql and takes it out of COMPOSE_PROFILES. Its
     * data volume is kept. Refused while any project still has a PostgreSQL
     * database or user, which would otherwise be left pointing at nothing.
     */
    public function disable(): void
    {
        $blockers = $this->blockers();
        if ($blockers !== []) {
            throw new RuntimeException(
                'PostgreSQL is still in use by '.implode(', ', $blockers).'. Delete their PostgreSQL databases and users first.'
            );
        }

        Setting::forget(self::SETTING);
        $this->system->exec($this->compose()->sitesPgsqlRemove(), [], 300);
        $remaining = array_values(array_diff($this->profiles(), [self::PROFILE]));
        $this->env()->set([self::PROFILES_KEY => implode(',', $remaining)]);
    }

    /**
     * The projects that hold a PostgreSQL database or user, with how many of each.
     *
     * @return list<string>
     */
    public function blockers(): array
    {
        $databases = PgsqlDatabase::query()->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id')->all();
        $users = PgsqlUser::query()->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id')->all();
        $ids = array_unique([...array_keys($databases), ...array_keys($users)]);
        if ($ids === []) {
            return [];
        }

        $names = User::query()->whereIn('id', $ids)->pluck('username', 'id')->all();
        $blockers = [];
        foreach ($ids as $id) {
            $blockers[] = sprintf(
                '%s (%d database(s), %d user(s))',
                $names[$id] ?? "project #{$id}",
                (int) ($databases[$id] ?? 0),
                (int) ($users[$id] ?? 0)
            );
        }
        sort($blockers);

        return $blockers;
    }

    /** The superuser password as written down, for a core started before it was; null where `.env` is root's alone. */
    public function password(): ?string
    {
        if (! is_readable($this->env()->path())) {
            return null;
        }
        $password = $this->env()->get(self::PASSWORD_KEY);

        return $password === null || trim($password) === '' ? null : $password;
    }

    /** @return list<string> */
    private function profiles(): array
    {
        $raw = $this->env()->exists() ? (string) $this->env()->get(self::PROFILES_KEY) : '';

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), static fn (string $p): bool => $p !== '')));
    }

    private function waitUntilReady(int $seconds): void
    {
        $deadline = time() + $seconds;
        while (! $this->running()) {
            if (time() >= $deadline) {
                throw new RuntimeException("sites-pgsql was started but did not accept connections within {$seconds} seconds.");
            }
            usleep(500_000);
        }
    }

    private function compose(): RootEngineCompose
    {
        return Privileged::engineCompose($this->system->engineDirPath());
    }

    private function env(): EnvFile
    {
        return new EnvFile($this->system->engineDirPath().'/.env');
    }
}
