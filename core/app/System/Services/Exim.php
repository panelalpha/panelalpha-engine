<?php

namespace App\System\Services;

use App\Exceptions\ProblemException;
use App\Lib\Deploy\Compose\ComposeEnvironment;
use App\Lib\Deploy\Dind\TenantNetwork;
use App\Lib\Domains\DomainAllocator;
use App\Lib\Domains\DomainPlan;
use App\Lib\Mail\EximConfigSecrets;
use App\Lib\Mail\MailDnsRecords;
use App\Lib\Mail\SenderDomainGate;
use App\Models\Ipv4NatMap;
use App\Models\Setting;
use App\Models\User;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Project\Dind\TenantEgressGuard;
use App\System\Project\Settings;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class Exim
{
    /** Docker's stock docker0 address; used only when the bridge cannot be inspected. */
    public const FALLBACK_BRIDGE_GATEWAY = '172.17.0.1';

    /** The port exim takes mail on, and the one {@see TenantEgressGuard::HOST_PORTS} admits for accounts. */
    public const RELAY_PORT = '25';

    /** Where the rewrite rule reads the sender map, on the host and inside the mail container. */
    public const SENDER_MAP_DIR = 'config/exim/panelalpha';

    public const SENDER_MAP_FILE = 'senders';

    /** Exim's ACL and rewrite open the map as Debian-exim, not root. */
    public const SENDER_MAP_MODE = '644';

    /** The map's key for the name a sender that owns no domain here leaves as. */
    public const SENDER_NAME_KEY = 'server';

    /** The map's key for the domains no project may send from: the server's own name and the system projects' domains. */
    public const SENDER_RESERVED_KEY = 'reserved';

    /** Appended to an address to key the domains it may send from: `<address>/domains d : e : …`. */
    public const SENDER_DOMAINS_SUFFIX = '/domains';

    /** Appended to an address to key `yes` when its project may send from any domain that is not reserved. */
    public const SENDER_ANY_SUFFIX = '/any';

    /** Where the relay's DATA ACL refuses a project's sender, inside the mail container and on the host. */
    public const SENDER_ACL_FILE = 'acl-data';

    public const SENDER_REFUSAL = 'Sender domain is not a domain of this project';

    /**
     * The name the shipped rule falls back to, which the written rule replaces with the server's, and the one a server
     * with no name of its own sends as: reserved (RFC 2606), owned by no one, and never the mail container's own name.
     */
    public const UNNAMED_SENDER = 'panelalpha-sender.invalid';

    /**
     * What the map says about the address a system project (the panel the engine hosts) sends from: like the engine's
     * own mail, a sender that is not its own domain leaves at the server's name, while any other project may send only
     * from its own domains, so none can send as the panel's own notification address.
     */
    public const SENDER_SYSTEM = 'system';

    /** What the map says about the address any other running project sends from. */
    public const SENDER_PROJECT = 'project';

    /** An address the map does not know yet is most likely a project started since the last refresh: a retry passes. */
    public const SENDER_UNKNOWN = 'Sender address is not known to this server yet, try again later';

    /** The router the engine writes: mail to the name it sends as, which has no mailbox anywhere, is taken and dropped. */
    public const OWN_SENDER_ROUTER = 'panelalpha_own_sender_discard';

    /** Exim's main options file, read before Debian's own so the macros in it replace Debian's defaults. */
    public const MAIN_CONF = 'config/exim/main.conf';

    /** SMTP connections the relay holds at once; at Exim's default of 20, one project could hold them all. */
    public const SMTP_ACCEPT_MAX = 100;

    /** SMTP connections one address may hold at once. */
    public const SMTP_ACCEPT_MAX_PER_HOST = 10;

    /** Of {@see SMTP_ACCEPT_MAX}, the connections kept for the engine itself and the panel it hosts. */
    public const SMTP_ACCEPT_RESERVE = 10;

    /** A bounce that cannot be delivered is dropped at the first queue run after this, not kept frozen for Debian's 2 days. */
    public const IGNORE_BOUNCE_ERRORS_AFTER = '1h';

    /** Any frozen message is removed at the first queue run after this, not after Debian's 7 days. */
    public const TIMEOUT_FROZEN_AFTER = '1d';

    /** How long a domain's A and AAAA answer is reused: the map is rewritten every minute, DNS is asked far less. */
    public const SENDER_DNS_TTL_SECONDS = 600;

    private const SENDER_DNS_CACHE_PREFIX = 'exim-sender-dns:';

    /**
     * How long the address each account container sends from is reused by a refresh after one project's change. The
     * every-minute rebuild asks Docker about every account again, so a refresh for one project asks only about that one.
     */
    public const SENDER_ADDRESS_TTL_SECONDS = 180;

    private const SENDER_ADDRESS_CACHE_PREFIX = 'exim-sender-address:';

    /** Present while the addresses a full rebuild read are still reused. */
    private const SENDER_ADDRESSES_READ_KEY = 'exim-sender-addresses-read';

    /**
     * Held while the sender map is built and written: a build that read the projects before a change must not write
     * its map after the one written for that change.
     */
    public const SENDER_MAP_LOCK = 'exim-sender-map';

    private const SENDER_MAP_LOCK_SECONDS = 300;

    private const SENDER_MAP_LOCK_WAIT_SECONDS = 30;

    /**
     * Held while the stored mail settings change and while the files Exim reads are written and applied: two
     * update-exim4.conf runs share one temp file in the mail container, and two writers interleave the config.
     */
    public const CONFIG_LOCK = 'exim-config';

    /** How long the lock lives if its holder dies; far longer than a rebuild and an Exim restart. */
    private const CONFIG_LOCK_SECONDS = 600;

    /** How long a change waits for the one before it, kept under the webserver's request timeout. */
    public const CONFIG_LOCK_WAIT_SECONDS = 30;

    public const CONFIG_BUSY = 'exim_config_busy';

    /**
     * What a peer that does not speak SMTP sent is left out, so the test never shows the first line of whatever
     * answers on the relay's port, an SSH or database banner among them.
     */
    private const FOREIGN_REPLY = '[not shown: the peer did not answer as an SMTP server]';

    /** An item of Exim's `cmdlog:` line that is an SMTP command it sent or a reply code, with its pipelining mark. */
    private const CMDLOG_ITEM = '/\A(?:\d{3}-?|EHLO|HELO|LHLO|STARTTLS|AUTH|MAIL|RCPT|DATA|BDAT|QUIT|RSET|NOOP|\.)[|+]?\z/';

    private const CMDLOG_FOREIGN = '[not shown]';

    /** What Exim logs as the address of a message a router dropped on purpose. */
    private const BLACKHOLE = ':blackhole:';

    /** The bases whose names are the operator's: PanelAlpha Online's zone is shared by every engine. */
    private const OWN_DOMAIN_SOURCES = [DomainPlan::SOURCE_SITES_BASE_DOMAIN, DomainPlan::SOURCE_PANELALPHA_DIRECT];

    public function __construct(
        private EngineSystem $system,
    ) {}

    /**
     * Stores the changed mail settings and applies them as one step, so what is stored is what Exim runs: a change
     * stored while another was being applied could otherwise be left unapplied, or merged over a value just replaced.
     *
     * A save with no field writes nothing and answers the whole stored config.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed> the saved fields as stored, secrets masked
     *
     * @throws ProblemException 409 when another change holds the lock for longer than {@see CONFIG_LOCK_WAIT_SECONDS}
     */
    public function updateEximConfig(array $config): array
    {
        if ($config !== []) {
            $this->whileConfigLocked(function () use ($config): void {
                Setting::updateEximConfig($config);
                $this->writeEximConfig();
            });
        }

        return self::storedFields($config);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function storedFields(array $config): array
    {
        $stored = EximConfigSecrets::masked(Setting::getEximConfig());

        return $config === [] ? $stored : array_intersect_key($stored, $config);
    }

    /**
     * Writes the files Exim reads from the stored settings and restarts it only when one of them changed.
     *
     * @throws ProblemException 409 when another change holds the lock for longer than {@see CONFIG_LOCK_WAIT_SECONDS}
     */
    public function rebuildEximConfig(): void
    {
        $this->whileConfigLocked(fn () => $this->writeEximConfig());
    }

    /** @param  callable(): void  $work */
    private function whileConfigLocked(callable $work): void
    {
        try {
            Cache::lock(self::CONFIG_LOCK, self::CONFIG_LOCK_SECONDS)->block(self::CONFIG_LOCK_WAIT_SECONDS, function () use ($work): void {
                // The settings this process read before it waited (the request's validation reads them) can predate
                // the change that held the lock: merged over or written from, that copy undid the change.
                Setting::flushCache();
                $work();
            });
        } catch (LockTimeoutException) {
            throw ProblemException::conflict('config', self::CONFIG_BUSY,
                'Another change to the mail configuration is still being applied. Try again when it has finished.');
        }
    }

    protected function writeEximConfig(): void
    {
        $this->writeEximConfigFrom($this->eximConfig());
    }

    /** @param  array<string, string>  $config */
    private function writeEximConfigFrom(array $config): void
    {
        $changed = $this->writeUpdateConf($config);
        $changed = $this->writePasswdClient($config) || $changed;
        $changed = $this->writeRewriteConfIfChanged() || $changed;
        $changed = $this->writeTransportConf($config) || $changed;
        $changed = $this->writeRouterConfIfChanged() || $changed;
        $changed = $this->writeSenderAclIfChanged() || $changed;
        $changed = $this->writeMainConfIfChanged() || $changed;
        // A full rebuild also rewrites an unchanged map, which puts a wrong mode right.
        $this->writeSenderMap($this->senderMap());

        if ($changed) {
            $this->applyConfig();
        }
    }

    /**
     * @param  array<string, string>  $config
     */
    private function writeUpdateConf(array $config): bool
    {
        $updateConfPath = $this->system->engineDirPath().'/config/exim/update-exim4.conf.conf';
        $updateConfTemplatePath = $this->system->engineDirPath().'/templates/config/exim-update-conf.blade.php';
        $updateConfTemplate = $this->system->filesystem()->fileGetContents($updateConfTemplatePath);

        [$type, $smarthost] = $this->smarthostRoute($config);

        $templateVars = [
            'dc_readhost' => $config['sender_domain'],
            'dc_eximconfig_configtype' => $type,
            'dc_smarthost' => $smarthost,
            'dc_other_hostnames' => $this->ownSenderDomainList(),
            ...$this->networkSettings(),
        ];
        $updateConf = Blade::render($updateConfTemplate, $templateVars);

        return $this->installIfChanged($updateConfPath, $updateConf);
    }

    /**
     * @param  array<string, string>  $config
     * @return array{0: string, 1: string}
     */
    private function smarthostRoute(array $config): array
    {
        $type = 'internet';
        $smarthost = '';
        switch ($config['smarthost_provider']) {
            case 'sendgrid':
                $type = 'smarthost';
                $smarthost = 'smtp.sendgrid.net::587';
                break;
            case 'mailchannels':
                $type = 'smarthost';
                $smarthost = 'smtp.mailchannels.net::25';
                break;
            case 'amazon_ses':
                $type = 'smarthost';
                $smarthost = self::smarthost($config['amazon_ses_smtp_endpoint'], $config['amazon_ses_starttls_port']);
                break;
            case 'smtp':
                $type = 'smarthost';
                $smarthost = self::smarthost($config['smtp_host'], $config['smtp_port']);
                break;
        }

        return [$type, $smarthost];
    }

    /**
     * @param  array<string, string>  $config
     */
    private function writePasswdClient(array $config): bool
    {
        $passwdPath = $this->system->engineDirPath().'/config/exim/passwd.client';
        $passwdTemplatePath = $this->system->engineDirPath().'/templates/config/exim-passwd.blade.php';
        $passwdTemplate = $this->system->filesystem()->fileGetContents($passwdTemplatePath);

        [$username, $password] = $this->smarthostLogin($config);

        $templateVars = [
            'username' => $username,
            'password' => $password,
        ];
        $passwd = Blade::render($passwdTemplate, $templateVars);

        return $this->installIfChanged($passwdPath, $passwd);
    }

    /**
     * @param  array<string, string>  $config
     * @return array{0: string, 1: string}
     */
    private function smarthostLogin(array $config): array
    {
        $username = '';
        $password = '';
        switch ($config['smarthost_provider']) {
            case 'sendgrid':
                $username = 'apikey';
                $password = $config['sendgrid_api_token'];
                break;
            case 'mailchannels':
                $username = $config['mailchannels_username'];
                $password = $config['mailchannels_password'];
                break;
            case 'amazon_ses':
                $username = $config['amazon_ses_smtp_username'];
                $password = $config['amazon_ses_smtp_password'];
                break;
            case 'smtp':
                $username = $config['smtp_username'];
                $password = $config['smtp_password'];
                break;
        }

        return [$username, $password];
    }

    /**
     * The rewrite rule reads the sender map instead of carrying its values, so the shipped rule is the whole of it and
     * an install that still carries an earlier one is given this one. It names the server only as its fallback, for
     * a map that is missing or names no one.
     */
    private function rewriteConf(): string
    {
        $shipped = $this->system->filesystem()->fileGetContents($this->system->engineDirPath().'/templates/config/exim/rewrite.conf');

        return str_replace(self::UNNAMED_SENDER, $this->fallbackSenderName(), $shipped);
    }

    /** The name the server sends as, else the reserved one: never `$primary_hostname`, the mail container's own. */
    private function fallbackSenderName(): string
    {
        $name = $this->senderName();
        if (preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/', $name) === 1) {
            return $name;
        }
        Log::warning('Exim has no name to send mail as, so a sender that owns no domain here leaves as '.self::UNNAMED_SENDER
            .': set the sending domain in the mail settings, or the engine\'s certificate domain.');

        return self::UNNAMED_SENDER;
    }

    /**
     * @param  array<string, string>  $config
     */
    private function writeTransportConf(array $config): bool
    {
        return $this->installIfChanged($this->system->engineDirPath().'/config/exim/transport.conf', $this->transportConf($config));
    }

    /**
     * The smarthost transport's options for $config (conf.d/transport/20_panelalpha_transport). Implicit TLS belongs to
     * the smtp relay only: applied to SendGrid, MailChannels or SES it sent a TLS handshake to their STARTTLS port.
     *
     * @param  array<string, string>  $config
     */
    public function transportConf(array $config): string
    {
        $template = $this->system->filesystem()->fileGetContents($this->system->engineDirPath().'/templates/config/exim-transport.blade.php');

        return Blade::render($template, [
            'smtp_implicit_tls' => $config['smarthost_provider'] === 'smtp' && ! empty($config['smtp_implicit_tls']),
        ]);
    }

    /**
     * Writes the sender map, which the relay reads per message, so no restart follows. It is renamed over the old one:
     * a message checked against a half-written map would be refused for good.
     */
    public function refreshSenderMap(): void
    {
        $this->writeSenderMapLocked(null);
    }

    /**
     * The sender map again at once after a project's domains, suspension or account container changed: the map keys a
     * project's domains by the address its container sends from, and a line left until the every-minute rebuild let a
     * deleted domain send, a new project that got a freed address send as the previous owner's domains, and a started
     * project's mail wait. Docker is asked only about $username; until a full rebuild has read every account's address
     * there is nothing to reuse and the change is left to it. Never throws: the change itself has happened.
     */
    public function refreshSenderMapAfterChangeOf(string $username): void
    {
        try {
            if (self::sendersFollowChanges()) {
                $this->writeSenderMapLocked($username);
            }
        } catch (\Throwable $e) {
            Log::warning("Could not refresh the mail sender map after a change of '{$username}': ".$e->getMessage());
        }
    }

    /** {@see refreshSenderMapAfterChangeOf()} on this engine. */
    public static function refreshSendersAfterChangeOf(string $username): void
    {
        if (! self::sendersFollowChanges()) {
            return;
        }
        try {
            $exim = app(EngineSystem::class)->exim();
        } catch (\Throwable $e) {
            Log::warning("Could not refresh the mail sender map after a change of '{$username}': ".$e->getMessage());

            return;
        }
        $exim->refreshSenderMapAfterChangeOf($username);
    }

    /** {@see refreshSendersAfterChangeOf()} for the project that owns the domain with $userId. */
    public static function refreshSendersAfterChangeOfUser(int $userId): void
    {
        try {
            if (! self::sendersFollowChanges()) {
                return;
            }
            $username = User::query()->whereKey($userId)->value('username');
        } catch (\Throwable $e) {
            Log::warning("Could not refresh the mail sender map after a change of project {$userId}: ".$e->getMessage());

            return;
        }
        if (is_string($username)) {
            self::refreshSendersAfterChangeOf($username);
        }
    }

    private static function sendersFollowChanges(): bool
    {
        return Cache::has(self::SENDER_ADDRESSES_READ_KEY);
    }

    /** @param  ?string  $changed  the one account whose address is read again; null reads every account's */
    private function writeSenderMapLocked(?string $changed): void
    {
        try {
            Cache::lock(self::SENDER_MAP_LOCK, self::SENDER_MAP_LOCK_SECONDS)->block(
                self::SENDER_MAP_LOCK_WAIT_SECONDS,
                function () use ($changed): void {
                    $map = $this->senderMap($changed);
                    if ($this->currentContents($this->senderMapPath()) !== $map) {
                        $this->writeSenderMap($map);
                    }
                    if ($changed === null) {
                        Cache::put(self::SENDER_ADDRESSES_READ_KEY, true, self::SENDER_ADDRESS_TTL_SECONDS);
                    }
                }
            );
        } catch (LockTimeoutException) {
            Log::warning('The mail sender map was not written: another write held it too long. The next rebuild writes it.');
        }
    }

    /** The staged copy is owner-only, so the mode is set on every write. */
    private function writeSenderMap(string $map): void
    {
        $this->system->filesystem()->makeDirWithParents($this->system->engineDirPath().'/'.self::SENDER_MAP_DIR);
        $this->system->filesystem()->writeFileReplacingPath($this->senderMapPath(), $map, null, self::SENDER_MAP_MODE);
    }

    /**
     * The every-minute refresh: the sender map, and the main options when the address a system project sends from
     * moved, which only a restart makes Exim read.
     *
     * @throws ProblemException 409 when another change holds the lock for longer than {@see CONFIG_LOCK_WAIT_SECONDS}
     */
    public function refreshSenders(): void
    {
        $this->refreshSenderMap();
        $main = $this->mainConf();
        if ($this->currentContents($this->mainConfPath()) === $main) {
            return;
        }
        $this->whileConfigLocked(function (): void {
            if ($this->writeMainConfIfChanged()) {
                $this->applyConfig();
            }
        });
    }

    /**
     * What the relay's rule and ACL read per message, keyed by the address each running account container reaches the
     * relay from:
     * - `server <name>`: the name the engine's and a system project's mail leaves at when its sender is not its own;
     * - `reserved <name> : <domain> …`: the server's own name and every system project's domain, which no other project
     *   may send from, whatever it is allowed;
     * - `<address> system` and `<address>/domains <domain> : …` for a system project: its domains that
     *   {@see SenderDomainGate} finds are this server's;
     * - `<address> project` and `<address>/domains <domain> : …` for any other project: its domains, aliases and
     *   {@see Settings::KEY_MAIL_SENDER_DOMAINS_EXTRA}, whose subdomains the ACL allows too, never under PanelAlpha's
     *   shared zones;
     * - `<address>/any yes` for a project with {@see Settings::KEY_MAIL_ANY_SENDER} on.
     *
     * A suspended project keeps its `project` line and loses its domains, so the ACL refuses its mail instead of letting
     * it leave as its own domain or deferring it to be sent once it is no longer suspended.
     *
     * @param  ?string  $changed  the one account whose address is read from Docker, the others' reused; null: every one
     */
    public function senderMap(?string $changed = null): string
    {
        $lines = [];
        $name = $this->senderName();
        if ($name !== '') {
            $lines[] = self::SENDER_NAME_KEY.' '.$name;
        }
        $users = User::query()->with('domains.tunnels')->orderBy('username')->get();

        $reserved = $name !== '' ? [$name => $name] : [];
        foreach ($users as $user) {
            if ($user->isSystem()) {
                foreach (self::namesOf($user) as $domain) {
                    $reserved[$domain] = $domain;
                }
            }
        }
        if ($reserved !== []) {
            $lines[] = self::SENDER_RESERVED_KEY.' '.implode(' : ', $reserved);
        }

        $gate = $this->senderDomainGate($users);
        $addresses = $this->senderAddresses($users, $changed);
        foreach ($users as $user) {
            $address = $addresses[$user->username] ?? null;
            if ($address === null) {
                continue;
            }
            if ($user->isSystem()) {
                $lines[] = $address.' '.self::SENDER_SYSTEM;
                $own = [];
                foreach ($user->domains->sortBy('domain') as $domain) {
                    $held = $domain->tunnels->pluck('hostname')->map(fn ($hostname): string => (string) $hostname)->all();
                    foreach ([$domain->domain, ...$domain->getAliases()] as $sender) {
                        $sender = strtolower(trim((string) $sender, " \t\n\r\0\x0B."));
                        if (self::isSenderDomain($sender) && $gate->allows($sender, $held)) {
                            $own[$sender] = $sender;
                        }
                    }
                }
                if ($own !== []) {
                    $lines[] = $address.self::SENDER_DOMAINS_SUFFIX.' '.implode(' : ', $own);
                }

                continue;
            }

            $lines[] = $address.' '.self::SENDER_PROJECT;
            if ($user->isSuspended()) {
                continue;
            }
            $own = [];
            foreach ([...self::namesOf($user), ...Settings::mailSenderDomainsExtraOf($user)] as $domain) {
                if (! isset($reserved[$domain]) && ! DomainPlan::isSharedZone($domain)) {
                    $own[$domain] = $domain;
                }
            }
            if ($own !== []) {
                $lines[] = $address.self::SENDER_DOMAINS_SUFFIX.' '.implode(' : ', $own);
            }
            if (Settings::mailAnySenderOf($user)) {
                $lines[] = $address.self::SENDER_ANY_SUFFIX.' yes';
            }
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    /**
     * The address each account container sends from, null for one not running. A reused address another account now
     * holds is read again: Docker hands a freed address to the next container, and the map must name its new owner.
     *
     * @param  Collection<int, User>  $users
     * @return array<string, ?string> username => address
     */
    private function senderAddresses(Collection $users, ?string $changed): array
    {
        $addresses = [];
        $reused = [];
        foreach ($users as $user) {
            $username = (string) $user->username;
            $cached = $changed === null || $username === $changed ? null : Cache::get(self::SENDER_ADDRESS_CACHE_PREFIX.$username);
            if (is_string($cached)) {
                $addresses[$username] = $cached === '' ? null : $cached;
                $reused[$username] = true;
            } else {
                $addresses[$username] = $this->freshSenderAddress($username);
            }
        }
        $holders = array_count_values(array_filter($addresses, 'is_string'));
        foreach (array_keys($reused) as $username) {
            if (($holders[$addresses[$username]] ?? 0) > 1) {
                $addresses[$username] = $this->freshSenderAddress($username);
            }
        }

        return $addresses;
    }

    private function freshSenderAddress(string $username): ?string
    {
        $address = $this->accountAddress($username);
        Cache::put(self::SENDER_ADDRESS_CACHE_PREFIX.$username, $address ?? '', self::SENDER_ADDRESS_TTL_SECONDS);

        return $address;
    }

    /**
     * A project's domains and aliases, lowercased, each a plain host name an Exim domain list can carry.
     *
     * @return list<string>
     */
    private static function namesOf(User $user): array
    {
        $names = [];
        foreach ($user->domains->sortBy('domain') as $domain) {
            foreach ([$domain->domain, ...$domain->getAliases()] as $sender) {
                $sender = strtolower(trim((string) $sender, " \t\n\r\0\x0B."));
                if (self::isSenderDomain($sender)) {
                    $names[$sender] = $sender;
                }
            }
        }

        return array_values($names);
    }

    private static function isSenderDomain(string $name): bool
    {
        return preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+\z/', $name) === 1;
    }

    /** @param Collection<int, User> $users */
    private function senderDomainGate(Collection $users): SenderDomainGate
    {
        return new SenderDomainGate(
            $this->ownDomainBases(),
            $this->serverAddresses($users),
            $this->cachedAddresses(...),
            array_filter([$this->senderName()]),
        );
    }

    /** @return list<string> */
    private function ownDomainBases(): array
    {
        $own = array_filter(
            DomainAllocator::projectDomainBases(),
            static fn (array $base): bool => in_array($base['source'], self::OWN_DOMAIN_SOURCES, true)
        );

        return array_values(array_map(static fn (array $base): string => $base['base'], $own));
    }

    /**
     * The engine's default addresses as recorded and as the internet sees them through the NAT map, and every
     * address a project is given.
     *
     * @param  Collection<int, User>  $users
     * @return list<string>
     */
    private function serverAddresses(Collection $users): array
    {
        $ipv4 = trim((string) Setting::get('default_ipv4'));
        $ipv6 = trim((string) Setting::get('default_ipv6'));
        $addresses = [$ipv4, $ipv6, ...MailDnsRecords::hostAddresses($ipv4, $ipv6, Ipv4NatMap::getLocalToPublicMap())];
        foreach ($users as $user) {
            $assigned = $user->getIpAddresses();
            array_push($addresses, ...$assigned['ipv4'], ...$assigned['ipv6']);
        }

        return array_values(array_unique(array_filter($addresses, static fn (string $address): bool => $address !== '')));
    }

    /** @return list<string> */
    private function cachedAddresses(string $domain): array
    {
        return Cache::remember(
            self::SENDER_DNS_CACHE_PREFIX.strtolower($domain),
            self::SENDER_DNS_TTL_SECONDS,
            fn (): array => $this->resolveAddresses($domain)
        );
    }

    /**
     * A domain's IPv4 and IPv6 addresses, CNAMEs followed; none when it does not resolve.
     *
     * @return list<string>
     */
    protected function resolveAddresses(string $domain): array
    {
        $ipv4 = gethostbynamel($domain.'.');
        $ipv6 = @dns_get_record($domain.'.', DNS_AAAA);
        $ipv6 = is_array($ipv6) ? array_column($ipv6, 'ipv6') : [];

        return array_map('strval', [...($ipv4 === false ? [] : $ipv4), ...$ipv6]);
    }

    /**
     * The name a sender that is not one of the project's own domains leaves as: the sending domain the operator
     * configured, else the name the engine's own certificate is issued for, else the address zone it defaults to.
     */
    public function senderName(): string
    {
        $configured = trim($this->eximConfig()['sender_domain']);
        if ($configured !== '') {
            return strtolower($configured);
        }
        $certified = strtolower(trim((string) Setting::get('cert_domain')));
        if ($certified !== '') {
            return $certified;
        }
        $address = trim((string) Setting::get('default_ipv4'));
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return '';
        }

        return str_replace('.', '-', $address).'.'.DomainPlan::PANELALPHA_DIRECT;
    }

    /**
     * The address a project's mail arrives from, which is the one its account container holds; null while that
     * container is not running, so an account that is down lends its address to no one.
     */
    protected function accountAddress(string $account): ?string
    {
        $process = $this->system->runProcess(Privileged::docker()->containerNetworks($account), [], 30);
        if ($process->getExitCode() !== 0) {
            return null;
        }

        return self::senderAddress($process->getOutput());
    }

    /** An account container's own IPv4 on the tenant network, else on any network; null when it holds none. */
    public static function senderAddress(string $networks): ?string
    {
        $decoded = json_decode(trim($networks), true);
        if (! is_array($decoded)) {
            return null;
        }

        return self::endpointAddress($decoded[TenantNetwork::NAME] ?? null)
            ?? self::endpointAddress($decoded[TenantNetwork::LEGACY_NAME] ?? null)
            ?? self::firstAddress($decoded);
    }

    /** The first IPv4 any of the container's networks gives it, so an account on an unknown bridge still sends. */
    private static function firstAddress(array $networks): ?string
    {
        foreach ($networks as $endpoint) {
            $address = self::endpointAddress($endpoint);
            if ($address !== null) {
                return $address;
            }
        }

        return null;
    }

    /** @param mixed $endpoint one of Docker's `NetworkSettings.Networks` entries */
    private static function endpointAddress(mixed $endpoint): ?string
    {
        $address = is_array($endpoint) ? ($endpoint['IPAddress'] ?? null) : null;

        return is_string($address) && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? $address
            : null;
    }

    /**
     * The addresses $host resolves to in the mail container, which is on the host's network and reads the host's
     * /etc/hosts: where Exim connects for that name. None when it does not resolve or cannot be asked.
     *
     * @return list<string>
     */
    public function mailServerAddresses(string $host): array
    {
        $process = $this->system->runProcess(Privileged::engineServices($this->system->composeFilePath())->eximResolveHost($host), [], 30);
        if ($process->getExitCode() !== 0) {
            return [];
        }
        $addresses = [];
        foreach (preg_split('/\R/', $process->getOutput()) ?: [] as $line) {
            $address = strtok(trim($line), " \t");
            if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $addresses[$address] = $address;
            }
        }

        return array_values($addresses);
    }

    private function senderMapPath(): string
    {
        return $this->system->engineDirPath().'/'.self::SENDER_MAP_DIR.'/'.self::SENDER_MAP_FILE;
    }

    /**
     * `dc_smarthost` for one host: `<host>::<port>`. Exim reads it as a colon-separated list, so an IPv6
     * address goes in brackets with its colons doubled; written plain, `2001:db8::25` became host `2001`. One written
     * with a dotted IPv4 tail is written in hex groups: Exim could not parse `::ffff:0:192.0.2.5` and panicked.
     */
    public static function smarthost(string $host, string $port): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            if (str_contains($host, '.')) {
                $groups = unpack('n8', (string) inet_pton($host)) ?: [];
                $host = implode(':', array_map('dechex', $groups));
            }
            $host = '['.str_replace(':', '::', $host).']';
        }

        return $host.'::'.$port;
    }

    /**
     * Rewrites the lines the engine decides in the existing update-exim4.conf.conf -- where Exim listens and relays,
     * and the name it hides the mailname behind -- leaving the rest as installed or saved, and writes the rule and the
     * sender map, which an install or a deploy of an older engine lacks.
     */
    public function rebuildNetworks(): void
    {
        $this->whileConfigLocked(fn () => $this->writeNetworks());
    }

    private function writeNetworks(): void
    {
        $path = $this->system->engineDirPath().'/config/exim/update-exim4.conf.conf';
        $current = $this->system->filesystem()->fileGetContents($path);

        $lines = array_filter(
            explode("\n", rtrim($current, "\n")),
            fn (string $line) => ! preg_match('/^(dc_local_interfaces|dc_relay_nets|dc_readhost|dc_other_hostnames)=/', $line)
        );
        $engineLines = [
            ...$this->networkSettings(),
            'dc_readhost' => $this->eximConfig()['sender_domain'],
            'dc_other_hostnames' => $this->ownSenderDomainList(),
        ];
        foreach ($engineLines as $key => $value) {
            $lines[] = "{$key}='{$value}'";
        }
        $updateConf = implode("\n", $lines)."\n";
        $changed = $this->writeConfigFileIfChanged($path, $current, $updateConf);
        $changed = $this->writeRewriteConfIfChanged() || $changed;
        $changed = $this->writeRouterConfIfChanged() || $changed;
        $changed = $this->writeSenderAclIfChanged() || $changed;
        $changed = $this->writeMainConfIfChanged() || $changed;
        $this->refreshSenderMap();

        if ($changed) {
            $this->applyConfig();
        }
    }

    /** Exim restarts only for a changed file: the sender map it reads as it goes needs no restart. */
    private function writeConfigFileIfChanged(string $path, ?string $current, string $contents): bool
    {
        if ($current === $contents) {
            return false;
        }
        $this->writeConfigFile($path, $contents);

        return true;
    }

    private function writeRewriteConfIfChanged(): bool
    {
        return $this->installIfChanged($this->system->engineDirPath().'/config/exim/rewrite.conf', $this->rewriteConf());
    }

    private function writeMainConfIfChanged(): bool
    {
        return $this->installIfChanged($this->mainConfPath(), $this->mainConf());
    }

    private function mainConfPath(): string
    {
        return $this->system->engineDirPath().'/'.self::MAIN_CONF;
    }

    /**
     * Exim's main options, read before Debian's (conf.d/main/000_panelalpha_main). One address may hold only part of the
     * relay's connections, and the rest of them always leave room for the engine and the panel it hosts, so idle
     * connections from one project stop no one else's mail. A bounce nobody can take and a frozen message are dropped
     * within hours, so failed site mail does not pile up in the spool.
     */
    public function mainConf(): string
    {
        $reserved = ['127.0.0.1', '::1', ...$this->systemAddresses()];

        return "# Written by the engine; read before Debian's options, whose defaults the macros here replace.\n"
            .'MAIN_IGNORE_BOUNCE_ERRORS_AFTER = '.self::IGNORE_BOUNCE_ERRORS_AFTER."\n"
            .'MAIN_TIMEOUT_FROZEN_AFTER = '.self::TIMEOUT_FROZEN_AFTER."\n"
            .'CHECK_DATA_LOCAL_ACL_FILE = /etc/exim4/panelalpha/'.self::SENDER_ACL_FILE."\n"
            .'smtp_accept_max = '.self::SMTP_ACCEPT_MAX."\n"
            .'smtp_accept_max_per_host = '.self::SMTP_ACCEPT_MAX_PER_HOST."\n"
            .'smtp_accept_reserve = '.self::SMTP_ACCEPT_RESERVE."\n"
            .'smtp_reserve_hosts = <; '.implode(' ; ', $reserved)."\n";
    }

    private function writeSenderAclIfChanged(): bool
    {
        $this->system->filesystem()->makeDirWithParents($this->system->engineDirPath().'/'.self::SENDER_MAP_DIR);

        return $this->installIfChanged($this->system->engineDirPath().'/'.self::SENDER_MAP_DIR.'/'.self::SENDER_ACL_FILE, $this->senderAcl());
    }

    /**
     * Statements Debian's DATA ACL includes (CHECK_DATA_LOCAL_ACL_FILE): mail from a project's address leaves only when
     * its envelope sender, unless empty, and its one From address are on a domain the map lists for that address or a
     * subdomain of one, or on any domain with `/any yes`, and never on a reserved one or under PanelAlpha's shared zones.
     * The engine (no address, loopback) and system projects are not checked here: the rewrite rule names their senders.
     * An address the map has no line for is deferred, not refused: a container started outside the project's own start
     * is listed by the next every-minute rebuild.
     */
    public function senderAcl(): string
    {
        $map = '/etc/exim4/panelalpha/'.self::SENDER_MAP_FILE;
        $lookup = static fn (string $key): string => '${lookup{'.$key.'}lsearch{'.$map.'}{$value}{}}';
        $shared = '\\N(^|\\.)('.implode('|', array_map(preg_quote(...), [DomainPlan::PANELALPHA_ONLINE, DomainPlan::PANELALPHA_DIRECT])).')$\\N';
        $ok = static fn (string $domain): string => '{and{{!inlisti{'.$domain.'}{'.$lookup(self::SENDER_RESERVED_KEY).'}}'
            .'{!match{${lc:'.$domain.'}}{'.$shared.'}}'
            .'{or{{eq{'.$lookup('$sender_host_address'.self::SENDER_ANY_SUFFIX).'}{yes}}'
            .'{forany{'.$lookup('$sender_host_address'.self::SENDER_DOMAINS_SUFFIX).'}'
            .'{match{${lc:'.$domain.'}}{\N(^|\.)\N${rxquote:${lc:$item}}\N$\N}}}}}}}';

        $remote = '{exists{'.$map.'}}{def:sender_host_address}{!match_ip{$sender_host_address}{<; 127.0.0.0/8 ; ::1}}';

        return "# Written by the engine: a project's mail leaves only from its own domains.\n"
            ."  defer\n"
            .'    condition = ${if and{'.$remote.'{eq{'.$lookup('$sender_host_address').'}{}}}}'."\n"
            .'    message = '.self::SENDER_UNKNOWN."\n"
            ."  deny\n"
            .'    condition = ${if and{'.$remote
            .'{eq{'.$lookup('$sender_host_address').'}{'.self::SENDER_PROJECT.'}}'
            .'{!and{{or{{eq{$sender_address}{}}'.$ok('$sender_address_domain').'}}'
            .'{or{{and{{def:h_from:}{eq{${listcount:${addresses:$h_from:}}}{1}}'.$ok('${domain:${address:$h_from:}}').'}}'
            .'{and{{!def:h_from:}{!eq{$sender_address}{}}}}}}}}}}'."\n"
            .'    message = '.self::SENDER_REFUSAL."\n";
    }

    /**
     * The addresses the system projects' account containers send from, the panel's among them.
     *
     * @return list<string>
     */
    private function systemAddresses(): array
    {
        $addresses = [];
        foreach (User::systemUsernames() as $username) {
            $address = $this->accountAddress($username);
            if ($address !== null) {
                $addresses[] = $address;
            }
        }
        sort($addresses);

        return array_values(array_unique($addresses));
    }

    private function writeRouterConfIfChanged(): bool
    {
        return $this->installIfChanged($this->system->engineDirPath().'/config/exim/router.conf', $this->routerConf());
    }

    /**
     * The names mail is sent as that nobody receives mail for: a name under panelalpha.direct (`<address>.panelalpha.direct`),
     * which has no MX and points at this host, where Exim takes no mail from outside, so a bounce or a reply to it would
     * sit in the queue. A sending domain of the operator's own may have real mailboxes elsewhere: never listed.
     *
     * @return list<string>
     */
    public function ownSenderDomains(): array
    {
        $name = $this->senderName();

        return str_ends_with($name, '.'.DomainPlan::PANELALPHA_DIRECT) ? [$name] : [];
    }

    /** Exim's local domains beyond its own hostname (`dc_other_hostnames`), colon-separated. */
    private function ownSenderDomainList(): string
    {
        return implode(':', $this->ownSenderDomains());
    }

    /**
     * Debian's routers deliver a local domain's address to a local user only; this one, after them, takes every other
     * address at the names {@see ownSenderDomains()} lists and drops it, so nothing for them is queued or bounced again.
     */
    private function routerConf(): string
    {
        $domains = $this->ownSenderDomains();
        if ($domains === []) {
            return '';
        }

        return "# Written by the engine: mail to the name it sends as is taken and dropped, as no one receives mail there.\n"
            .self::OWN_SENDER_ROUTER.":\n"
            .'  debug_print = "R: '.self::OWN_SENDER_ROUTER." for \$local_part@\$domain\"\n"
            ."  driver = redirect\n"
            .'  domains = '.implode(' : ', $domains)."\n"
            ."  data = :blackhole:\n";
    }

    private function installIfChanged(string $path, string $contents): bool
    {
        return $this->writeConfigFileIfChanged($path, $this->currentContents($path), $contents);
    }

    /** A file that cannot be read, such as one an install has not written yet, is written afresh. */
    private function currentContents(string $path): ?string
    {
        try {
            return $this->system->filesystem()->fileGetContents($path);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * An account sends mail to host.docker.internal:25, which Docker resolves to docker0's gateway, and a container
     * project's application to the tenant network's gateway ({@see relayEnvironment()}); on pash-tenants both arrive
     * from that network's subnet.
     *
     * @return array{dc_local_interfaces: string, dc_relay_nets: string}
     */
    public function networkSettings(): array
    {
        $gateway = $this->networkAddresses('bridge')['gateway'] ?? self::FALLBACK_BRIDGE_GATEWAY;
        $tenants = $this->networkAddresses(TenantNetwork::NAME);

        $interfaces = ['127.0.0.1', $gateway];
        $relay = ['127.0.0.0/8', '172.16.0.0/12'];
        if (isset($tenants['gateway'])) {
            $interfaces[] = $tenants['gateway'];
        }
        if (isset($tenants['subnet'])) {
            $relay[] = $tenants['subnet'];
        }

        return [
            'dc_local_interfaces' => implode(' ; ', $interfaces),
            'dc_relay_nets' => implode(' ; ', $relay),
        ];
    }

    /**
     * The relay as a container project reaches it: the tenant network's gateway, which exim listens on
     * ({@see networkSettings()}), and its port. Not docker0's gateway: the account's own Docker daemon gives its
     * docker0 172.17.0.1 too, so on a host whose docker0 has Docker's default address that one is the account itself.
     * Nothing when the gateway cannot be read, since a literal would be another install's.
     *
     * @return array<string, string> `PA_SMTP_HOST`, `PA_SMTP_PORT`
     */
    public function relayEnvironment(): array
    {
        $gateway = $this->networkAddresses(TenantNetwork::NAME)['gateway'] ?? null;
        if ($gateway === null) {
            return [];
        }

        return [ComposeEnvironment::SMTP_HOST => $gateway, ComposeEnvironment::SMTP_PORT => self::RELAY_PORT];
    }

    /**
     * The first IPv4 subnet and gateway of a Docker network; empty when it
     * does not exist or cannot be inspected.
     *
     * @return array{subnet?: string, gateway?: string}
     */
    protected function networkAddresses(string $network): array
    {
        $process = $this->system->runProcess(Privileged::docker()->networkSubnetsAndGateways($network), [], 30);
        if ($process->getExitCode() !== 0) {
            return [];
        }

        return self::parseNetworkAddresses($process->getOutput());
    }

    /**
     * @return array{subnet?: string, gateway?: string}
     */
    public static function parseNetworkAddresses(string $output): array
    {
        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            if (! preg_match('#^(\d+\.\d+\.\d+\.\d+)/(\d+)(?:\s+(\S+))?$#', trim($line), $m)
                || filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                || (int) $m[2] > 32) {
                continue;
            }
            $found = ['subnet' => $m[1].'/'.$m[2]];
            if (filter_var($m[3] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $found['gateway'] = $m[3];
            }

            return $found;
        }

        return [];
    }

    /**
     * The mail container bind-mounts each file, and Docker leaves a directory where one was missing;
     * `cp` would write into it and report success, so a directory there is refused.
     */
    private function writeConfigFile(string $path, string $contents): void
    {
        if ($this->system->filesystem()->directoryExists($path)) {
            throw new \RuntimeException("Cannot write the Exim config {$path}: it is a directory, not a file.");
        }
        $this->system->filesystem()->filePutContents($path, $contents);
    }

    /**
     * A reload only signals a running daemon; one that abandoned a bind it could not make stays down,
     * so it is started afresh.
     */
    private function applyConfig(): void
    {
        $mail = Privileged::engineServices($this->system->composeFilePath());
        $this->system->exec($mail->eximUpdateConfig());
        $this->system->exec($mail->eximRestart());
    }

    /**
     * The address is checked as it goes into the To: header; the From: domain is reserved (RFC 2606), owned by no one.
     * A null envelope sender means a failed test bounces nowhere, and exim never rewrites an empty sender into From:.
     */
    public function sendTestEmail(string $email): array
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid test email address.');
        }

        $process = $this->system->runProcess(Privileged::engineServices($this->system->composeFilePath())->eximSendTestEmail($email));

        return $this->testEmailResult($process);
    }

    /**
     * Sends the test through $config merged over the stored settings for this send only, then puts back what is stored,
     * so an unsaved, mistyped relay cannot take the host's mail down. Both applies and the send hold the config lock,
     * so no save lands in between.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     *
     * @throws ProblemException 409 when another change holds the lock for longer than {@see CONFIG_LOCK_WAIT_SECONDS}
     */
    public function sendTestEmailThrough(string $email, array $config): array
    {
        $result = [];
        $this->whileConfigLocked(function () use ($email, $config, &$result): void {
            try {
                $this->writeEximConfigFrom(Setting::eximConfigOver($this->eximConfig(), $config));
                $result = $this->sendTestEmail($email);
            } finally {
                $this->writeEximConfig();
            }
        });

        return $result;
    }

    private static function withoutForeignReplies(string $output): string
    {
        $output = (string) preg_replace('/^(\h*SMTP<<\h*+)(?!\d{3}(?:[ -]|$)).+$/m', '$1'.self::FOREIGN_REPLY, $output);
        $output = (string) preg_replace('/(Malformed SMTP reply[^:\n]*):[^\n]*/', '$1: '.self::FOREIGN_REPLY, $output);

        // Exim's `cmdlog:` line logs the first bytes of each reply too ('SSH-', 'HTTP'): only commands and codes are kept.
        return (string) preg_replace_callback(
            "/^(\\h*cmdlog: ')([^'\\n]*)'/m",
            static fn (array $m): string => $m[1].implode(':', array_map(
                static fn (string $item): string => preg_match(self::CMDLOG_ITEM, $item) === 1 ? $item : self::CMDLOG_FOREIGN,
                explode(':', $m[2])
            ))."'",
            $output
        );
    }

    private function testEmailResult(Process $process): array
    {
        $stdout = self::withoutForeignReplies($process->getOutput());
        $stderr = self::withoutForeignReplies($process->getErrorOutput());
        $exitCode = $process->getExitCode();

        return [
            ...self::deliveryOutcome($stdout."\n".$stderr, $exitCode),
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exit_code' => $exitCode,
        ];
    }

    /**
     * What happened to the message, read from the log lines `exim -v` prints. Exit code 0 only says exim
     * accepted it: a deferral (`==`) leaves it on the queue for a retry, and a bounce (`**`) exits 0 as well.
     * A discard is logged as a delivery to `:blackhole:`, so it is told apart by that address. A delivery after a failed
     * STARTTLS that Exim retried in plain text is `delivered_unencrypted`, with the TLS failure as its reason, and a
     * deferral after the relay refused the login with a 5xx is `failed`, with that refusal as its reason.
     *
     * @return array{status: string, delivered: bool, reason: ?string}
     */
    public static function deliveryOutcome(string $output, ?int $exitCode): array
    {
        preg_match_all(
            '/^\s*(?:\d{4}-\d\d-\d\d [\d:.]+ (?:\[\d+\] )?(?:[\w-]+ )?)?(=>|->|==|\*\*) (\S+) ?(.*)$/m',
            $output,
            $lines,
            PREG_SET_ORDER
        );
        $first = [];
        foreach ($lines as [, $flag, $address, $rest]) {
            if ($flag !== '**' && $flag !== '==' && $address === self::BLACKHOLE) {
                $first[self::BLACKHOLE] ??= trim($address.' '.$rest);

                continue;
            }
            $first[$flag] ??= trim($rest);
        }

        $delivered = isset($first['=>']) || isset($first['->']);
        $tls = [];
        $login = [];
        // Exim logs a failed STARTTLS it retried in plain text before the delivery line, which then looks clean.
        $unencrypted = $delivered && preg_match('/^.*?(TLS session: .*delivering unencrypted to .*)$/m', $output, $tls) === 1;

        // A relay that refuses the login (535) is often left by closing the connection when Exim tries its next
        // authenticator, so the deferral names only the closed connection; the refusal is the earlier line.
        $refusedLogin = preg_match('/^\h*(?:\d{4}-\d\d-\d\d [\d:.]+ (?:\[\d+\] )?(?:[\w-]+ )?)?(\w+ authenticator failed .*?\h5\d\d(?:[ -].*)?)$/m', $output, $login) === 1;

        [$status, $reason] = match (true) {
            isset($first['**']) => ['failed', $first['**']],
            isset($first['==']) && $refusedLogin => ['failed', trim($login[1])],
            isset($first['==']) => ['deferred', $first['==']],
            $unencrypted => ['delivered_unencrypted', trim($tls[1])],
            $delivered => ['delivered', null],
            isset($first[self::BLACKHOLE]) => ['discarded', $first[self::BLACKHOLE]],
            default => [$exitCode === 0 ? 'unknown' : 'not_sent', null],
        };

        return [
            'status' => $status,
            'delivered' => $status === 'delivered' || $status === 'delivered_unencrypted',
            'reason' => $reason,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function eximConfig(): array
    {
        return Setting::getEximConfig();
    }
}
