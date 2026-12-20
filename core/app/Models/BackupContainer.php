<?php

namespace App\Models;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Integrations\Storage\AbstractStorage;
use App\Integrations\Storage\BackupStorage;
use App\Integrations\Storage\Ftp;
use App\Integrations\Storage\GuardedStorage;
use App\Integrations\Storage\Local;
use App\Integrations\Storage\ReadOnlyStorage;
use App\Integrations\Storage\S3;
use App\Lib\Http\OutboundUrl;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * @property int $id
 * @property string $name
 * @property string $driver
 * @property string $location
 * @property bool $is_default
 * @property bool $read_only
 * @property ?array $credentials
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Collection<int, Backup> $backups
 *
 * @method static ?BackupContainer find(int $id)
 * @method static BackupContainer findOrFail(int $id)
 */
class BackupContainer extends Model
{
    /** @var array<string, class-string<AbstractStorage>> */
    private const STORAGE_CLASSES = [
        'local' => Local::class,
        's3' => S3::class,
        'ftp' => Ftp::class,
        'ftps' => Ftp::class,
        'sftp' => Ftp::class,
    ];

    /** A shorter secret is left as it is: it would match ordinary text such as an address or a port. */
    private const SHORTEST_MASKED = 8;

    private const MASK = '***';

    /**
     * Credential keys per remote driver: the ones that must be present, the ones
     * a `vault:<key>` may stand for, and every one kept.
     */
    public const CREDENTIAL_KEYS = [
        's3' => [
            'required' => ['access_key_id', 'secret_access_key'],
            'secrets' => ['secret_access_key'],
            'masked' => ['access_key_id', 'secret_access_key'],
            'kept' => ['access_key_id', 'secret_access_key', 'region', 'endpoint', 'use_path_style_endpoint', 'prefix'],
        ],
        'ftp' => [
            'required' => ['host', 'username'],
            'secrets' => ['password'],
            'masked' => ['password'],
            'kept' => ['host', 'username', 'password', 'port'],
        ],
        'ftps' => [
            'required' => ['host', 'username'],
            'secrets' => ['password'],
            'masked' => ['password'],
            'kept' => ['host', 'username', 'password', 'port'],
        ],
        'sftp' => [
            'required' => ['host', 'username'],
            'secrets' => ['password', 'private_key', 'passphrase'],
            'masked' => ['password', 'private_key', 'passphrase'],
            'kept' => ['host', 'username', 'password', 'private_key', 'passphrase', 'port'],
        ],
    ];

    protected $fillable = [
        'name',
        'driver',
        'location',
        'credentials',
        'read_only',
    ];

    protected $hidden = [
        'credentials',
    ];

    protected $casts = [
        'credentials' => 'encrypted:array',
        'is_default' => 'boolean',
        'read_only' => 'boolean',
    ];

    public static function findByIdOrName(string $idOrName): ?self
    {
        if (ctype_digit($idOrName)) {
            /** @var ?self */
            $byId = self::query()->find((int) $idOrName);
            if ($byId !== null) {
                return $byId;
            }
        }

        /** @var ?self */
        return self::query()->where('name', $idOrName)->first();
    }

    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class, 'container_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(BackupSchedule::class, 'container_id');
    }

    /** A disabled schedule names a store it no longer backs up into, so the store's deletion takes it along. */
    public function forgetDisabledSchedules(): void
    {
        $this->schedules()->where('enabled', false)->delete();
    }

    /**
     * Deletes the container and the disabled schedules it leaves behind in one transaction, so a refused delete keeps
     * them all; its storage driver then releases what the location still holds for it, unless the store is read-only.
     */
    public function deleteWithEmptyLocation(): void
    {
        DB::transaction(function (): void {
            $wasDefault = $this->is_default;
            $this->forgetDisabledSchedules();
            $this->delete();
            if ($wasDefault) {
                $this->promoteOldestToDefault();
            }
        });
        if (! $this->read_only) {
            $this->storageClass()::releaseLocation($this);
        }
    }

    /** Refuses a write into, or a delete from, a read-only store; $refused says what was not done. */
    public function assertWritable(string $refused): void
    {
        if ($this->read_only) {
            throw BackupContainerReadOnlyException::of($this, $refused);
        }
    }

    /** The store named by id or name, or the default one when none is named. */
    public static function namedOrDefault(?string $idOrName): ?self
    {
        return $idOrName === null ? self::defaultContainer() : self::findByIdOrName($idOrName);
    }

    /** The store a caller names no other one for, null while the host has none. */
    public static function defaultContainer(): ?self
    {
        return self::query()->where('is_default', true)->orderBy('id')->first();
    }

    /** Makes this store the only default one; a read-only store, which nothing is backed up into, is refused. */
    public function makeDefault(): void
    {
        $this->assertWritable('it cannot be the default container');
        DB::transaction(function (): void {
            self::query()->whereKeyNot($this->getKey())->where('is_default', true)->update(['is_default' => false]);
            $this->forceFill(['is_default' => true])->save();
        });
    }

    /** The first writable store on a host is the default one, so a panel finds somewhere to back up into. */
    public function claimDefaultWhenNone(): void
    {
        if (! $this->is_default && ! $this->read_only && self::defaultContainer() === null) {
            $this->makeDefault();
        }
    }

    /** A host that lost its default store hands the flag to the oldest writable one left. */
    private function promoteOldestToDefault(): void
    {
        $next = self::query()->where('read_only', false)->orderBy('id')->first();
        $next?->makeDefault();
    }

    /**
     * The credential values to mask in a message: the secrets, and identifiers that still name the account, such as
     * the S3 access key id a driver's error echoes back. Separate from the vault secrets, which only resolve input.
     *
     * @return list<string>
     */
    public function maskedInMessages(): array
    {
        $keys = self::CREDENTIAL_KEYS[$this->driver]['masked'] ?? [];
        $values = array_intersect_key($this->credentials ?? [], array_flip($keys));

        return array_values(array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== ''));
    }

    /** $message with every credential value {@see maskedInMessages()} names replaced by `***`. */
    public function maskSecrets(string $message): string
    {
        $secrets = array_filter($this->maskedInMessages(), static fn (string $secret): bool => strlen($secret) >= self::SHORTEST_MASKED);

        return $secrets === [] ? $message : str_replace($secrets, self::MASK, $message);
    }

    /**
     * Why the store's server is one no backup store can be (loopback, link-local metadata, reserved), null when it is
     * not. A private address stays allowed: a store on the operator's own network is an ordinary setup.
     */
    public function refusedServer(): ?string
    {
        $credentials = $this->credentials ?? [];
        $server = $this->driver === 's3' ? ($credentials['endpoint'] ?? null) : ($credentials['host'] ?? null);
        if (! is_string($server) || trim($server) === '') {
            return null;
        }
        $host = $this->driver === 's3' ? (string) parse_url(str_contains($server, '://') ? $server : 'https://'.$server, PHP_URL_HOST) : $server;
        $address = $host === '' ? null : OutboundUrl::neverReachableAddressOf($host);

        return $address === null ? null : "{$host} is {$address}, a loopback, link-local, multicast, reserved or documentation address, which a backup store cannot be.";
    }

    /** The store's storage; a read-only store's refuses every write and delete, whoever asks. */
    public function storage(): BackupStorage
    {
        return $this->guarded($this->storageClass()::fromContainer($this));
    }

    /** {@see storage()} as a connection test opens it ({@see AbstractStorage::forProbe()}). */
    public function probeStorage(): BackupStorage
    {
        return $this->guarded($this->storageClass()::forProbe($this));
    }

    /**
     * {@see storage()} for a read an API request waits on: bounded as a connection test is, so a store that does not
     * answer fails the request soon instead of holding its worker for the driver's own timeouts and retries.
     */
    public function requestStorage(): BackupStorage
    {
        return $this->probeStorage();
    }

    private function guarded(AbstractStorage $storage): BackupStorage
    {
        $storage = $this->read_only ? new ReadOnlyStorage($storage, $this->name) : $storage;

        return $this->driver === 'local' ? $storage : new GuardedStorage($storage, $this);
    }

    /** Where a local store keeps an object, to serve it as a file; null for a remote store. */
    public function localPath(string $key): ?string
    {
        return $this->driver === 'local' ? Local::fromContainer($this)->path($key) : null;
    }

    /** @return class-string<AbstractStorage> */
    private function storageClass(): string
    {
        return self::STORAGE_CLASSES[$this->driver]
            ?? throw new InvalidArgumentException("Unsupported backup storage driver: {$this->driver}");
    }
}
