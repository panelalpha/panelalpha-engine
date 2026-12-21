<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use App\Integrations\Tunnels\Cloudflare;
use App\Lib\Apis\Cloudflare\CloudflareException;
use App\Lib\Deploy\Dind\RegistryAuth;
use App\Lib\Deploy\Platform\Serve\ServeOverride;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Domains\DomainPlan;
use App\Lib\Project\WorkloadChange;
use App\Models\Tunnel;
use App\Models\User;
use App\System;
use App\System\Project as UserProject;

class Settings
{
    public const string KEY_CLOUDFLARE_API_TOKEN = 'cloudflare-api-token';

    /** Private image registry logins, one `host username token` line each. */
    public const string KEY_REGISTRY_AUTH = 'registry-auth';

    /** Container paths kept on named volumes across deploys, comma-separated. */
    public const string KEY_PERSIST_PATHS = 'persist-paths';

    /** How a host build is served, {@see ServeOverride}: static, spa or server. */
    public const string KEY_SERVE = ServeOverride::KEY;

    /** The folder a host build's files are served from, relative to the application. */
    public const string KEY_OUTPUT_DIRECTORY = 'output-directory';

    /**
     * While on, no API or MCP token may delete, stop or redeploy the project; only the operator's `pae` commands can.
     * Read-only over the API, so a token cannot clear the flag that refuses it.
     */
    public const string KEY_PROTECTED = User::DETAIL_PROTECTED;

    /**
     * The engine's own application: no token but the project's own sees or reaches it, and it is protected.
     * Read-only over the API, like `protected`.
     */
    public const string KEY_SYSTEM = User::DETAIL_SYSTEM;

    /** `web` or `worker`: what the project runs as. Setting it redeploys the project, whose routes follow. */
    public const string KEY_WORKLOAD = WorkloadChange::FIELD;

    /**
     * Domains the project may send mail from beyond its own, subdomains included, comma-separated. The operator's: a
     * project-scoped token reads it and cannot change it.
     */
    public const string KEY_MAIL_SENDER_DOMAINS_EXTRA = 'mail.sender_domains_extra';

    /**
     * `on`: the project may send mail from any domain, except the server's own sending name and a system project's
     * domains. The operator's, like {@see KEY_MAIL_SENDER_DOMAINS_EXTRA}.
     */
    public const string KEY_MAIL_ANY_SENDER = 'mail.any_sender';

    /** @var list<string> */
    public const array MAIL_KEYS = [
        self::KEY_MAIL_SENDER_DOMAINS_EXTRA,
        self::KEY_MAIL_ANY_SENDER,
    ];

    /**
     * Keys a token limited to projects may not set: the sender rule keeps one project from mailing as another, and a
     * `worker` workload drops the project's domain, as the project update refuses such a token.
     *
     * @var list<string>
     */
    public const array PROJECT_TOKEN_REFUSED_KEYS = [
        ...self::MAIL_KEYS,
        self::KEY_WORKLOAD,
    ];

    public const string DETAIL_MAIL_SENDER_DOMAINS_EXTRA = 'mail_sender_domains_extra';

    public const string DETAIL_MAIL_ANY_SENDER = 'mail_any_sender';

    /** @var list<string> */
    public const array OPERATOR_KEYS = [
        self::KEY_PROTECTED,
        self::KEY_SYSTEM,
    ];

    /** @var list<string> */
    public const array KEYS = [
        self::KEY_CLOUDFLARE_API_TOKEN,
        self::KEY_REGISTRY_AUTH,
        self::KEY_PERSIST_PATHS,
        self::KEY_SERVE,
        self::KEY_OUTPUT_DIRECTORY,
        self::KEY_PROTECTED,
        self::KEY_SYSTEM,
        self::KEY_WORKLOAD,
        self::KEY_MAIL_SENDER_DOMAINS_EXTRA,
        self::KEY_MAIL_ANY_SENDER,
    ];

    /** @var list<string> */
    public const array SECRET_KEYS = [
        self::KEY_CLOUDFLARE_API_TOKEN,
        self::KEY_REGISTRY_AUTH,
    ];

    /** A relative folder of plain names. */
    private const string OUTPUT_DIRECTORY = '~\A[A-Za-z0-9_@.+-]+(?:/[A-Za-z0-9_@.+-]+)*\z~';

    /** Longest output-directory, in characters: a folder inside the application, far below any filesystem's limit. */
    public const int OUTPUT_DIRECTORY_MAX = 255;

    /** @var array<string, string> */
    private const array SERVE_MESSAGES = [
        ServeOverride::STATIC => 'A host build is served as a site of pages from the next deploy: a path that is no page is a 404.',
        ServeOverride::SPA => 'A host build is served as a single-page app from the next deploy: a path that is no file answers with index.html.',
        ServeOverride::SERVER => 'A host build is run with its start command from the next deploy, whatever files it writes.',
    ];

    public function __construct(
        private readonly UserProject $project,
    ) {}

    public static function normalizeKey(string $key): string
    {
        return strtolower(trim($key));
    }

    public static function assertKnownKey(string $key): void
    {
        $key = self::normalizeKey($key);
        if (! in_array($key, self::KEYS, true)) {
            throw new \InvalidArgumentException(
                "Unknown project setting '{$key}'. Known: ".implode(', ', self::KEYS)
            );
        }
    }

    public static function isSecret(string $key): bool
    {
        return in_array(self::normalizeKey($key), self::SECRET_KEYS, true);
    }

    public static function redact(string $value): string
    {
        $len = strlen($value);
        if ($len <= 8) {
            return str_repeat('*', max(4, $len));
        }

        return substr($value, 0, 4).str_repeat('*', max(4, $len - 8)).substr($value, -4);
    }

    /**
     * @return array{key: string, value: ?string, set: bool, secret: bool}
     */
    public function get(string $key): array
    {
        $key = self::normalizeKey($key);
        self::assertKnownKey($key);

        $value = $this->storedValue($key);
        $secret = self::isSecret($key);

        return [
            'key' => $key,
            'value' => $value === null ? null : ($secret ? self::redact($value) : $value),
            'set' => $value !== null && $value !== '',
            'secret' => $secret,
        ];
    }

    /**
     * @return list<array{key: string, value: ?string, set: bool, secret: bool}>
     */
    public function list(): array
    {
        $out = [];
        foreach (self::KEYS as $key) {
            $out[] = $this->get($key);
        }

        return $out;
    }

    /**
     * @return array{message?: string, account_id?: string, account_name?: string}
     */
    public function set(string $key, string $value): array
    {
        $key = self::normalizeKey($key);
        self::assertKnownKey($key);

        $projectUser = $this->project->model();

        return match ($key) {
            self::KEY_CLOUDFLARE_API_TOKEN => $this->setCloudflareApiToken($projectUser, $value),
            self::KEY_REGISTRY_AUTH => $this->setRegistryAuth($projectUser, $value),
            self::KEY_PERSIST_PATHS => $this->setPersistPaths($projectUser, $value),
            self::KEY_SERVE => $this->setServe($projectUser, $value),
            self::KEY_OUTPUT_DIRECTORY => $this->setOutputDirectory($projectUser, $value),
            self::KEY_PROTECTED => $this->setProtected($projectUser, $value),
            self::KEY_SYSTEM => $this->setSystem($projectUser, $value),
            self::KEY_WORKLOAD => $this->setWorkload($projectUser, $value),
            self::KEY_MAIL_SENDER_DOMAINS_EXTRA => $this->setMailSenderDomainsExtra($projectUser, $value),
            self::KEY_MAIL_ANY_SENDER => $this->setMailAnySender($projectUser, $value),
            default => throw new \InvalidArgumentException("No setter for '{$key}'."),
        };
    }

    /**
     * @param  bool  $force  When unsetting cloudflare-api-token with existing tunnels, tear them down
     */
    public function unset(string $key, bool $force = false): void
    {
        $key = self::normalizeKey($key);
        self::assertKnownKey($key);

        $projectUser = $this->project->model();

        if ($key === self::KEY_CLOUDFLARE_API_TOKEN) {
            $this->unsetCloudflareApiToken($projectUser, $force);

            return;
        }

        if (in_array($key, [self::KEY_REGISTRY_AUTH, self::KEY_PERSIST_PATHS, self::KEY_SERVE, self::KEY_OUTPUT_DIRECTORY], true)) {
            $this->forgetDetail($projectUser, str_replace('-', '_', $key));

            return;
        }

        if ($key === self::KEY_PROTECTED) {
            self::assertNotSystem($projectUser);
            $this->forgetDetail($projectUser, self::KEY_PROTECTED);

            return;
        }

        if ($key === self::KEY_SYSTEM) {
            $this->forgetDetail($projectUser, self::KEY_SYSTEM);

            return;
        }

        if ($key === self::KEY_MAIL_SENDER_DOMAINS_EXTRA || $key === self::KEY_MAIL_ANY_SENDER) {
            $this->forgetDetail($projectUser, $key === self::KEY_MAIL_ANY_SENDER ? self::DETAIL_MAIL_ANY_SENDER : self::DETAIL_MAIL_SENDER_DOMAINS_EXTRA);
            self::refreshMailSenders();

            return;
        }

        if ($key === self::KEY_WORKLOAD) {
            throw new \InvalidArgumentException('workload cannot be unset: set it to '.implode(' or ', Workload::VALUES).'.');
        }

        throw new \InvalidArgumentException("No unsetter for '{$key}'.");
    }

    /**
     * @return array{message: string, account_id: string, account_name: string}
     */
    private function setCloudflareApiToken(User $projectUser, string $value): array
    {
        Cloudflare::assertDinD($projectUser);
        $account = Cloudflare::setApiToken($projectUser, $value);

        return [
            'message' => 'Cloudflare API token saved.',
            'account_id' => $account['account_id'],
            'account_name' => $account['account_name'],
        ];
    }

    /**
     * @return array{message: string}
     */
    private function setRegistryAuth(User $projectUser, string $value): array
    {
        $auth = RegistryAuth::parse($value);
        if ($auth->isEmpty()) {
            throw new \InvalidArgumentException("registry-auth needs at least one 'host username token' line.");
        }
        $projectUser->setDetails(['registry_auth' => trim($value)]);
        $projectUser->save();

        return ['message' => 'Registry logins saved for: '.implode(', ', $auth->hosts()).'.'];
    }

    /**
     * @return array{message: string}
     */
    private function setMailSenderDomainsExtra(User $projectUser, string $value): array
    {
        $domains = self::mailSenderDomains($value);
        $projectUser->setDetails([self::DETAIL_MAIL_SENDER_DOMAINS_EXTRA => $domains]);
        $projectUser->save();
        self::refreshMailSenders();

        return ['message' => "Project '{$projectUser->username}' may also send mail from: ".implode(', ', $domains).', subdomains included.'];
    }

    /**
     * @return array{message: string}
     */
    private function setMailAnySender(User $projectUser, string $value): array
    {
        $on = match (strtolower(trim($value))) {
            'on', 'true', '1', 'yes' => true,
            'off', 'false', '0', 'no' => false,
            default => throw new \InvalidArgumentException("mail.any_sender takes on or off, not '".self::quoted($value)."'."),
        };
        if ($on) {
            $projectUser->setDetails([self::DETAIL_MAIL_ANY_SENDER => true]);
            $projectUser->save();
        } else {
            $this->forgetDetail($projectUser, self::DETAIL_MAIL_ANY_SENDER);
        }
        self::refreshMailSenders();

        return ['message' => $on
            ? "Project '{$projectUser->username}' may send mail from any domain, never the server's own sending name or a system project's domain."
            : "Project '{$projectUser->username}' sends mail only from its own domains and its additional sender domains."];
    }

    /**
     * Domain names, lowercased, each once: no address, no wildcard (subdomains are always included) and no name under
     * PanelAlpha's shared zones, which many unrelated servers send from.
     *
     * @return list<string>
     */
    public static function mailSenderDomains(string $value): array
    {
        $domains = [];
        foreach (preg_split('/[\s,]+/', $value) ?: [] as $domain) {
            $domain = rtrim(strtolower(trim($domain)), '.');
            if ($domain === '') {
                continue;
            }
            if (filter_var(trim($domain, '[]'), FILTER_VALIDATE_IP) !== false
                || preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $domain) !== 1) {
                throw new \InvalidArgumentException("mail.sender_domains_extra: '".self::quoted($domain)."' is not a domain name (e.g. example.com; its subdomains are included).");
            }
            if (DomainPlan::isSharedZone($domain)) {
                throw new \InvalidArgumentException("mail.sender_domains_extra: '{$domain}' is under a shared PanelAlpha domain, which no project may send from.");
            }
            $domains[$domain] = $domain;
        }
        if ($domains === []) {
            throw new \InvalidArgumentException('mail.sender_domains_extra needs at least one domain, e.g. example.com,example.org; unset it to clear the list.');
        }

        return array_values($domains);
    }

    /** @return list<string> */
    public static function mailSenderDomainsExtraOf(User $projectUser): array
    {
        $stored = $projectUser->getDetails()[self::DETAIL_MAIL_SENDER_DOMAINS_EXTRA] ?? [];

        return is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [];
    }

    public static function mailAnySenderOf(User $projectUser): bool
    {
        return ($projectUser->getDetails()[self::DETAIL_MAIL_ANY_SENDER] ?? false) === true;
    }

    /** The relay reads the sender map per message, so the change applies to the next one and nothing restarts. */
    private static function refreshMailSenders(): void
    {
        app(System::class)->exim()->refreshSenderMap();
    }

    /**
     * @return array{message: string}
     */
    private function setProtected(User $projectUser, string $value): array
    {
        if (strtolower(trim($value)) !== User::PROTECTED_ON) {
            throw new \InvalidArgumentException("protected takes only 'on'; unset it to turn protection off.");
        }

        $projectUser->setDetails([self::KEY_PROTECTED => User::PROTECTED_ON]);
        $projectUser->save();

        return ['message' => "Project '{$projectUser->username}' is protected from API and MCP tokens: they can no longer delete, stop or redeploy it."];
    }

    /**
     * @return array{message: string, task_id?: int}
     */
    private function setWorkload(User $projectUser, string $value): array
    {
        $workload = strtolower(trim($value));
        try {
            $task = app(WorkloadChange::class)->apply($projectUser, $workload);
        } catch (ProblemException $e) {
            throw new \InvalidArgumentException($e->getMessage(), 0, $e);
        }
        if ($task === null) {
            return ['message' => "Project '{$projectUser->username}' runs as {$workload} from its next deploy."];
        }

        return ['message' => "Project '{$projectUser->username}' is being redeployed as {$workload}; its routes follow.", 'task_id' => (int) $task->getKey()];
    }

    /**
     * @return array{message: string}
     */
    private function setPersistPaths(User $projectUser, string $value): array
    {
        $requested = self::persistPaths($value);
        $paths = self::storedPathsFirst($projectUser->getPersistPaths(), $requested);
        $projectUser->setDetails(['persist_paths' => $paths]);
        $projectUser->save();

        return ['message' => 'Kept across deploys from the next one: '.implode(', ', $paths).'.'];
    }

    /**
     * @return array{message: string}
     */
    private function setServe(User $projectUser, string $value): array
    {
        $serve = strtolower(trim($value));
        if (! in_array($serve, ServeOverride::VALUES, true)) {
            throw new \InvalidArgumentException("serve takes static, spa or server, not '".self::quoted($value)."'.");
        }
        $projectUser->setDetails([ServeOverride::KEY => $serve]);
        $projectUser->save();

        return ['message' => self::SERVE_MESSAGES[$serve]];
    }

    /**
     * @return array{message: string}
     */
    private function setOutputDirectory(User $projectUser, string $value): array
    {
        $folder = trim(trim($value), '/');
        if (mb_strlen($folder) > self::OUTPUT_DIRECTORY_MAX) {
            throw new \InvalidArgumentException('output-directory takes at most '.self::OUTPUT_DIRECTORY_MAX.' characters; this one has '.mb_strlen($folder).'.');
        }
        if (preg_match(self::OUTPUT_DIRECTORY, $folder) !== 1 || in_array('..', explode('/', $folder), true)) {
            throw new \InvalidArgumentException("output-directory: '".self::quoted($value)."' is not a folder inside the application (e.g. dist or build/client).");
        }
        $projectUser->setDetails([ServeOverride::OUTPUT_KEY => $folder]);
        $projectUser->save();

        return ['message' => "A host build is served from {$folder}/ from the next deploy, when its build writes index.html there."];
    }

    /**
     * Paths already kept stay first: GeneratedCompose::volumeNamesFor() gives a
     * slug's legacy volume to the first path that claims it.
     *
     * @param  list<string>  $stored
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function storedPathsFirst(array $stored, array $paths): array
    {
        return array_values(array_merge(array_intersect($stored, $paths), array_diff($paths, $stored)));
    }

    private function unsetCloudflareApiToken(User $projectUser, bool $force): void
    {
        if (Tunnel::projectHasCloudflareTunnels($projectUser) && ! $force) {
            throw new CloudflareException(
                "Project '{$projectUser->username}' still has Cloudflare tunnel hostname(s). "
                .'Delete them first, or pass --force to tear down Cloudflare tunnels and clear the token.'
            );
        }

        if (Tunnel::projectHasCloudflareTunnels($projectUser) || $projectUser->getCloudflareTunnelId() !== null) {
            Cloudflare::teardownProject($projectUser);
        } else {
            Cloudflare::clearConnectorState($projectUser);
        }
    }

    private function forgetDetail(User $projectUser, string $detailKey): void
    {
        $details = $projectUser->getDetails();
        unset($details[$detailKey]);
        $projectUser->details = $details;
        $projectUser->save();
    }

    /**
     * Absolute container paths, each a plain directory name a compose volume
     * can be mounted on.
     *
     * @return list<string>
     */
    public static function persistPaths(string $value): array
    {
        $paths = [];
        foreach (explode(',', $value) as $path) {
            $path = trim($path);
            if ($path === '') {
                continue;
            }
            $normal = self::normalizePersistPath($path);
            $paths[$normal] = $normal;
        }
        if ($paths === []) {
            throw new \InvalidArgumentException('persist-paths needs at least one absolute path, e.g. /app/storage,/app/public/uploads.');
        }

        return array_values($paths);
    }

    /** Longest part of a refused value a message quotes back. */
    public const int QUOTE_MAX = 80;

    /**
     * A refused value as an error message quotes it: cut to {@see self::QUOTE_MAX}
     * characters, so a long value is not sent back in full (the API repeats the
     * message in `message`, `errors` and `problems`).
     */
    public static function quoted(string $value): string
    {
        return mb_strlen($value) > self::QUOTE_MAX ? mb_substr($value, 0, self::QUOTE_MAX).'…' : $value;
    }

    /** Collapses repeated and trailing slashes; refuses a relative path, `/`, odd characters and `.`/`..` segments. */
    private static function normalizePersistPath(string $path): string
    {
        $normal = '/'.trim((string) preg_replace('#/+#', '/', $path), '/');
        if (! str_starts_with($path, '/') || $normal === '/'
            || preg_match('#^(/[A-Za-z0-9._@+-]+)+$#', $normal) !== 1
            || preg_match('#/\.\.?(/|$)#', $normal) === 1) {
            throw new \InvalidArgumentException(
                "persist-paths: '".self::quoted($path)."' is not an absolute path inside the container (e.g. /app/storage)."
            );
        }

        return $normal;
    }

    /**
     * @return array{message: string}
     */
    private function setSystem(User $projectUser, string $value): array
    {
        if (strtolower(trim($value)) !== User::SYSTEM_ON) {
            throw new \InvalidArgumentException("system takes only 'on'; unset it to make the project an ordinary one again.");
        }

        $projectUser->setDetails([self::KEY_SYSTEM => User::SYSTEM_ON]);
        $projectUser->save();

        return ['message' => "Project '{$projectUser->username}' is a system project: no API or MCP token but its own "
            .'sees or reaches it, and it is protected.'];
    }

    private static function assertNotSystem(User $projectUser): void
    {
        if ($projectUser->isSystem()) {
            throw new \InvalidArgumentException("'{$projectUser->username}' is a system project, which is always "
                .'protected; unset system first.');
        }
    }

    private function storedValue(string $key): ?string
    {
        if ($key === self::KEY_CLOUDFLARE_API_TOKEN) {
            return $this->project->model()->getCloudflareApiToken();
        }
        if ($key === self::KEY_REGISTRY_AUTH) {
            return $this->project->model()->getRegistryAuth();
        }
        if ($key === self::KEY_PERSIST_PATHS) {
            $paths = $this->project->model()->getPersistPaths();

            return $paths === [] ? null : implode(',', $paths);
        }

        if ($key === self::KEY_SERVE || $key === self::KEY_OUTPUT_DIRECTORY) {
            $value = $this->project->model()->getDetails()[str_replace('-', '_', $key)] ?? null;

            return is_string($value) ? $value : null;
        }

        if ($key === self::KEY_PROTECTED) {
            return $this->project->model()->isProtected() ? User::PROTECTED_ON : null;
        }

        if ($key === self::KEY_SYSTEM) {
            return $this->project->model()->isSystem() ? User::SYSTEM_ON : null;
        }

        if ($key === self::KEY_WORKLOAD) {
            return $this->project->model()->getWorkloadSetting();
        }

        if ($key === self::KEY_MAIL_SENDER_DOMAINS_EXTRA) {
            $domains = self::mailSenderDomainsExtraOf($this->project->model());

            return $domains === [] ? null : implode(',', $domains);
        }

        if ($key === self::KEY_MAIL_ANY_SENDER) {
            return self::mailAnySenderOf($this->project->model()) ? 'on' : null;
        }

        return null;
    }
}
