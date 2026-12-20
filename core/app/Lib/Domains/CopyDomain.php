<?php

namespace App\Lib\Domains;

use App\Integrations\Tunnels\PanelAlphaConnect;
use App\Lib\Helper;
use App\Lib\Project\PublicRouting\HostDomain;
use App\Models\Domain;
use App\Models\Tunnel;
use App\Models\User;
use App\Rules\DomainName;
use Illuminate\Support\Str;

/**
 * The name a copy is created under: `staging.` before its source's for a staging copy and `clone.` for a clone, or,
 * below panelalpha.online (whose certificate covers one label), a name {@see claim()} buys from
 * {@see DomainAllocator} once local checks pass.
 */
final class CopyDomain
{
    private ?AllocatedDomain $allocated = null;

    private function __construct(private ?string $name) {}

    /** The staging copy's name, in front of its source's. Null when no free `staging` name is left there. */
    public static function forStaging(string $sourceDomain, ?string $requested): ?self
    {
        return self::plan($sourceDomain, $requested, 'staging');
    }

    /**
     * A clone's own name, `clone.` in front of its source's: never `staging.<source>`, which its source's staging
     * copy takes. Null when no free `clone` name is left there.
     */
    public static function forClone(string $sourceDomain, ?string $requested): ?self
    {
        return self::plan($sourceDomain, $requested, 'clone');
    }

    /**
     * Nothing is bought here.
     */
    private static function plan(string $sourceDomain, ?string $requested, string $label): ?self
    {
        if ($requested !== null && $requested !== '') {
            return new self(Str::startsWith($requested, 'www.') ? Str::after($requested, 'www.') : $requested);
        }
        if (DomainPlan::inOnlineZone($sourceDomain)) {
            return new self(null);
        }
        $name = Helper::generateCloneDomain($sourceDomain, label: $label);

        return $name === null ? null : new self($name);
    }

    /**
     * Why the copy may not take its name, or null: a name longer than a domain on this engine may be, a name already
     * on the engine, a name under panelalpha.online it was not allocated, or the server's own that $destUsername may
     * not hold. A name still to be allocated is none of these: the allocator only offers short, free ones.
     *
     * @param  User  $source  the project copied: the copy may use names in its zone, as the source may
     * @return ?array{code: string, message: string}
     */
    public function refusal(string $destUsername, User $source): ?array
    {
        if ($this->name === null) {
            return null;
        }
        // `clone.` or `staging.` in front of a source near the limit is past it: the copy was made under that name,
        // failed on its vhost file ("File name too long"), and neither its rollback nor any later delete could remove it.
        if (strlen($this->name) > DomainName::MAX_LENGTH) {
            return ['code' => 'domain_too_long', 'message' => "The copy would be named {$this->name}, which is "
                .strlen($this->name).' characters: a domain on this engine may have at most '.DomainName::MAX_LENGTH
                .'. Send a shorter `domain` for the copy.'];
        }
        $problem = self::nameProblem($this->name, $source);
        if ($problem !== null) {
            return $problem;
        }
        if (Domain::domainOrAliasExists($this->name)) {
            return ['code' => 'domain_taken', 'message' => 'Domain already exists.'];
        }

        return NewDomain::proxyZoneProblem($this->name) ?? HostDomain::claimRefusal($destUsername, $this->name);
    }

    /**
     * The rules a new project's main domain is held to that a requested name could still break here.
     *
     * @return ?array{code: string, message: string}
     */
    private static function nameProblem(string $name, User $source): ?array
    {
        if (! DomainName::isAliasName($name)) {
            return ['code' => 'domain_regex', 'message' => "The copy would be named {$name}, which is not a domain name "
                .'of at least two labels. Send a `domain` such as staging.example.com.'];
        }
        $zone = SitesBaseDomain::refusal($name) ?? NewDomain::zoneProblem($source, $name, []);

        return $zone === null ? null : ['code' => $zone['code'], 'message' => $zone['message']];
    }

    /** The copy's name, allocating it now when it has to be bought. */
    public function claim(string $destUsername): string
    {
        if ($this->name === null) {
            $this->allocated = app(DomainAllocator::class)->allocate($destUsername);
            $this->name = $this->allocated->domain;
        }

        return $this->name;
    }

    /**
     * Record an allocated name on the copy once its main domain exists: where
     * it came from, and the proxy registration it was bought with.
     */
    public function attachTo(User $dest): void
    {
        if ($this->allocated === null) {
            return;
        }
        $dest->setDetails(['domain' => $this->allocated->toDetails()]);
        $dest->save();
        $domain = $dest->domains()->where('domain', $this->name)->first();
        if ($domain !== null && $this->boughtFromProxy()) {
            PanelAlphaConnect::recordPanelAlphaTunnel($dest, $domain, (array) $this->allocated->allocation);
        }
    }

    /** A name bought by {@see claim()} for a copy that was then not created goes back to the proxy. */
    public function release(): void
    {
        if ($this->allocated !== null) {
            PanelAlphaConnect::releaseAllocated($this->allocated);
        }
    }

    private function boughtFromProxy(): bool
    {
        return $this->allocated?->tunnelProvider === Tunnel::PROVIDER_PANELALPHA
            && $this->allocated->allocation !== null;
    }
}
