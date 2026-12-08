<?php

namespace App\Models;

use App\Lib\Vault\ProjectSettingVaultTypes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * One paste-slot for a secret the API caller does not want to send.
 *
 * An agent creates an entry (`vault_secret_create`), gets back a paste URL
 * and the reference `vault:<key>`, the customer pastes the secret into the
 * form, and an API call that sends `vault:<key>` in the matching request field
 * uses the secret in its place.
 *
 * The paste URL carries a random token of which only `ref_hash` (sha-256) is
 * stored, so a database dump contains no live form links. The reference is
 * `vault:<ref_key>`, a random key given to every entry when it is created, so
 * a token that may not list the vault cannot spend an entry by counting ids.
 *
 * `scope` says where the secret may be used. A `project` entry belongs to the
 * first project it is given to (`project`) and is refused everywhere else; a
 * `global` entry may be used by any project that names it. There can be any
 * number of either per type -- `purpose` tells them apart. The paste link
 * closes after an hour; the secret expires only if it was created with an
 * expiry (`expires_at`), and is then refused and purged.
 *
 * @property int $id
 * @property string $ref_hash
 * @property string $ref_key the random part of `vault:<ref_key>`
 * @property string $type
 * @property string $scope
 * @property ?string $purpose
 * @property ?array<string, string> $verify_with what a paste is checked against
 * @property ?array<string, string> $verification the outcome of that check
 * @property ?string $secret_encrypted
 * @property ?Carbon $filled_at
 * @property ?string $project the project a `project` entry is bound to
 * @property ?Carbon $link_expires_at
 * @property ?Carbon $expires_at null: the secret never expires
 * @property int $use_count
 * @property ?Carbon $last_used_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class SecretVaultEntry extends Model
{
    public const TYPE_GIT_TOKEN = 'git_token';

    /**
     * What a git route's `token` field accepts: an entry made for that field,
     * or the `git_token` every other git credential field takes.
     *
     * @var list<string>
     */
    public const GIT_TOKEN_FIELD_TYPES = ['token', self::TYPE_GIT_TOKEN];

    public const TYPE_ENV_VARS = 'env_vars';

    /**
     * A project's Cloudflare API token, as its setting key spells it.
     *
     * The setting is `cloudflare-api-token` and the vault type is
     * `cloudflare_api_token`: names are hyphenated in one and snake_case in
     * the other, and {@see ProjectSettingVaultTypes} maps one to the other.
     */
    public const TYPE_CLOUDFLARE_API_TOKEN = 'cloudflare_api_token';

    /** The `registry-auth` setting: private registry logins, one per line. */
    public const TYPE_REGISTRY_AUTH = 'registry_auth';

    /**
     * An SSH deploy key the vault generated itself (POST /vault/deploy-keys):
     * the key pair and pinned host keys as JSON, the public half in `public_part`.
     */
    public const TYPE_DEPLOY_KEY = 'deploy_key';

    /** The backup key manifests are sealed with: engine-wide, so only a `global` entry is read for it. */
    public const TYPE_ENCRYPTION_KEY = 'encryption_key';

    /**
     * The types that ship with a help file of their own. Anything else is
     * still a valid type -- the form falls back to the default help -- but
     * a type listed here without its file would show the fallback while
     * claiming otherwise, so the list and the files keep each other honest.
     *
     * @var list<string>
     */
    public const TYPES_WITH_HELP = [
        self::TYPE_GIT_TOKEN,
        self::TYPE_CLOUDFLARE_API_TOKEN,
        self::TYPE_REGISTRY_AUTH,
        self::TYPE_ENCRYPTION_KEY,
    ];

    /** Usable by one project only: the first one it is given to. */
    public const SCOPE_PROJECT = 'project';

    /** Usable by any project that names it. */
    public const SCOPE_GLOBAL = 'global';

    /** @var list<string> */
    public const SCOPES = [self::SCOPE_PROJECT, self::SCOPE_GLOBAL];

    /** What marks a request or stored value as a reference: `vault:<key>`. */
    public const PREFIX = 'vault:';

    /** Seconds from the mint that the paste form stays open. */
    public const TTL_SECONDS = 3600;

    /** Characters of the random `ref_key`. */
    private const REF_KEY_LENGTH = 24;

    protected $fillable = [
        'ref_hash',
        'ref_key',
        'type',
        'scope',
        'purpose',
        'verify_with',
        'secret_encrypted',
        'filled_at',
        'project',
        'link_expires_at',
        'expires_at',
        'public_part',
    ];

    protected $casts = [
        'filled_at' => 'datetime',
        'link_expires_at' => 'datetime',
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
        'verify_with' => 'array',
        'verification' => 'array',
        'public_part' => 'array',
    ];

    /** `use_count` mirrors the column default, so a freshly created entry does not serialise null. */
    protected $attributes = [
        'scope' => self::SCOPE_PROJECT,
        'use_count' => 0,
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $entry) => $entry->ref_key ??= Str::random(self::REF_KEY_LENGTH));
    }

    /**
     * sha-256 of the raw ref, hex -- the only spelling ever written to the
     * column, so the URL and the `vault:` lookup cannot disagree.
     */
    public static function hashRef(string $ref): string
    {
        return hash('sha256', $ref);
    }

    /**
     * Markdown help for the paste form: `resources/vault/<type>.md`, or
     * `resources/vault/default.md` for a type without one.
     *
     * @return string rendered HTML, with raw HTML disabled so nothing here can script the paste page
     */
    public static function help(string $type): string
    {
        $file = resource_path('vault/'.self::helpFileName($type));

        if (! is_file($file) || ! is_readable($file)) {
            $file = resource_path('vault/default.md');
        }

        if (! is_file($file) || ! is_readable($file)) {
            return '';
        }

        return (string) Str::markdown((string) file_get_contents($file), [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    /**
     * The type doubles as a filename, so it may only be the characters a
     * sane filename can hold -- snake_case words. Anything else (a caller
     * that sent a field name that is not, or junk) falls back to the
     * default help rather than probing paths.
     */
    private static function helpFileName(string $type): string
    {
        return preg_match('/^[a-z][a-z0-9_]*$/', $type) === 1 ? $type.'.md' : 'default.md';
    }

    public function isGlobal(): bool
    {
        return $this->scope === self::SCOPE_GLOBAL;
    }

    /** `vault:<ref_key>`, what a request sends in place of the secret. */
    public function reference(): string
    {
        return self::PREFIX.$this->ref_key;
    }

    /** The entry `vault:<ref_key>` names, or null for anything else -- an id never names one. */
    public static function findByReference(string $value): ?self
    {
        $key = str_starts_with($value, self::PREFIX) ? substr($value, strlen(self::PREFIX)) : '';

        return $key === '' ? null : self::query()->where('ref_key', $key)->first();
    }

    /**
     * A secret has been pasted, and is therefore final: replacing one means
     * deleting the entry and creating another, never a re-opened link.
     */
    public function isSealed(): bool
    {
        return $this->filled_at !== null;
    }

    /**
     * The paste form no longer accepts. The secret itself stays usable, so a
     * leaked URL cannot be pasted into months later.
     */
    public function linkExpired(): bool
    {
        return $this->link_expires_at !== null && $this->link_expires_at->isPast();
    }

    /** The secret is past the expiry it was created with. */
    public function expired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * `expired` (past its expiry), `filled` (usable), `pending` (link open,
     * nothing pasted) or `abandoned` (link closed unfilled).
     */
    public function status(): string
    {
        if ($this->expired()) {
            return 'expired';
        }
        if ($this->filled_at !== null) {
            return 'filled';
        }

        return $this->linkExpired() ? 'abandoned' : 'pending';
    }

    /**
     * What a generated secret shows of itself: a deploy key's public half and
     * the hosts it trusts. Empty for a pasted secret.
     *
     * @return array<string, mixed>
     */
    public function publicPart(): array
    {
        return is_array($this->public_part)
            ? array_intersect_key($this->public_part, array_flip(['public_key', 'fingerprint', 'hosts']))
            : [];
    }

    public function setSecret(string $secret): void
    {
        $this->secret_encrypted = Crypt::encryptString($secret);
        $this->filled_at = Carbon::now();
    }

    /**
     * The form's write: false when the row was sealed meanwhile. Two posts of
     * one link can both pass isSealed(), so only the first update may land.
     *
     * @param  ?array<string, string>  $verification
     */
    public function seal(string $secret, ?array $verification): bool
    {
        $this->setSecret($secret);
        $this->verification = $verification;

        $claimed = self::query()->whereKey($this->getKey())->whereNull('filled_at')->update($this->getDirty());
        if ($claimed !== 1) {
            $this->discardChanges();

            return false;
        }

        $this->syncOriginal();

        return true;
    }

    /**
     * The plaintext. null only for a corrupt ciphertext -- an APP_KEY
     * rotation, which is better seen here than at clone time.
     */
    public function revealSecret(): ?string
    {
        if ($this->secret_encrypted === null) {
            return null;
        }

        try {
            return Crypt::decryptString($this->secret_encrypted);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
