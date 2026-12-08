<?php

namespace App\Lib\Ssl;

use App\Models\CertificateAttempt;
use App\Models\Domain;
use App\System\Project\PhpHosting\WordPress\Migration\DestinationProbe;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gives a project domain still on the engine's self-signed certificate a trusted one once its DNS reaches this engine,
 * the way the engine's own name gets one. A domain is created self-signed so creating it never waits on an authority;
 * this is what replaces that certificate afterwards, whatever `ssl_issuer` was when the domain was made.
 *
 * Only names the production issuer accepts are tried, so the shared zones stay off while `ssl_shared_zone_issuance`
 * is. Each name not ready yet waits longer before the next try (5 minutes doubling to a day): Let's Encrypt allows
 * five failed validations per name an hour, and a name whose DNS never moves here must not be asked about forever
 * at the same pace.
 *
 * A rate limit is the authority saying when to come back: the name waits until then, the run sends no further order
 * (the limits are per account and per registered domain, so the next one would be refused too), and it is a warning,
 * not a failure.
 */
final class AutomaticCertificates
{
    /** Orders per run, so a first run on an engine full of domains spreads its orders over several runs. */
    public const ORDERS_PER_RUN = 10;

    private const FIRST_WAIT_MINUTES = 5;

    private const LONGEST_WAIT_MINUTES = 1440;

    /** @var Closure(string): list<string> */
    private Closure $resolveIpv4;

    /** @var Closure(Domain): bool */
    private Closure $onSelfSigned;

    /** @var Closure(Domain): void */
    private Closure $requestCertificate;

    private DestinationProbe $probe;

    /**
     * @param  (Closure(string): list<string>)|null  $resolveIpv4  the A records of a name
     * @param  (Closure(Domain): bool)|null  $onSelfSigned  whether the domain still carries the certificate the engine signed itself
     * @param  (Closure(Domain): void)|null  $requestCertificate  throws when the authority refuses
     */
    public function __construct(
        ?Closure $resolveIpv4 = null,
        ?Closure $onSelfSigned = null,
        ?Closure $requestCertificate = null,
        ?DestinationProbe $probe = null,
    ) {
        $this->resolveIpv4 = $resolveIpv4 ?? EngineAddresses::systemResolver(...);
        $this->onSelfSigned = $onSelfSigned ?? static fn (Domain $domain): bool => $domain->projectDomain()->carriesSelfSignedCertificate();
        $this->requestCertificate = $requestCertificate ?? static function (Domain $domain): void {
            ProjectCertificate::request($domain);
        };
        $this->probe = $probe ?? new DestinationProbe;
    }

    /**
     * One pass over every domain, or only the one named, then whatever its wait: the installer asks for the panel's
     * name the moment the panel answers on it, rather than leaving it self-signed until the next scheduled run. One
     * domain's failure is recorded and does not stop the next. Each failure and rate limit is "<domain>: <reason>"; skipped
     * maps a name to why it was not tried.
     *
     * @return array{issued: list<string>, waiting: list<string>, failures: list<string>, skipped: array<string, string>, rate_limited: list<string>}
     */
    public function run(?string $only = null): array
    {
        $result = ['issued' => [], 'waiting' => [], 'failures' => [], 'skipped' => [], 'rate_limited' => []];
        if (! Issuers::automaticIssuanceEnabled()) {
            return $result;
        }

        $this->forgetRemovedDomains();
        $issuer = ProjectCertificate::issuer(false);
        $now = Carbon::now();
        $orders = 0;
        $domains = Domain::query();
        if ($only !== null) {
            $domains->where('domain', $only);
        }

        // Pages, not a cursor: an open cursor pins SQLite's read snapshot, and issuing writes details.ssl.
        foreach ($domains->lazyById() as $domain) {
            $name = (string) $domain->domain;
            if (! $domain->sslEnabled()) {
                $result['skipped'][$name] = 'TLS is off for it';

                continue;
            }
            $ineligible = $issuer->ineligibleReason($name);
            if ($ineligible !== null) {
                $result['skipped'][$name] = $ineligible;

                continue;
            }

            $attempt = CertificateAttempt::for($name);
            if ($only === null && $attempt !== null && ! $attempt->isDue($now)) {
                continue;
            }

            try {
                if (! ($this->onSelfSigned)($domain)) {
                    $attempt?->delete();
                    $result['skipped'][$name] = 'it already has a certificate other than the engine\'s self-signed one';

                    continue;
                }
            } catch (Throwable $e) {
                Log::warning("Could not read the certificate of {$name}: ".$e->getMessage());
                $result['skipped'][$name] = 'its certificate could not be read';

                continue;
            }

            $notReady = $this->notReadyReason($domain);
            if ($notReady !== null) {
                $this->postpone($name, $attempt, $notReady, $now);
                $result['waiting'][] = $name;

                continue;
            }

            if ($orders >= self::ORDERS_PER_RUN) {
                break;
            }
            $orders++;

            try {
                ($this->requestCertificate)($domain);
                $attempt?->delete();
                Log::info("Issued a certificate for {$name} automatically");
                $result['issued'][] = $name;
            } catch (RateLimited $e) {
                $until = $this->postpone($name, $attempt, $e->getMessage(), $now, $e->retryAfter);
                Log::warning("Automatic certificate for {$name} is rate limited by the authority; next try after {$until->toDateTimeString()} UTC: ".$e->getMessage());
                $result['rate_limited'][] = "{$name}: ".$e->getMessage();

                break;
            } catch (Throwable $e) {
                $this->postpone($name, $attempt, $e->getMessage(), $now);
                Log::warning("Automatic certificate for {$name} failed: ".$e->getMessage());
                $result['failures'][] = "{$name}: ".$e->getMessage();
            }
        }

        return $result;
    }

    /** Minutes to wait after the given number of unsuccessful tries. */
    public static function waitMinutes(int $attempts): int
    {
        $exponent = max(0, min($attempts - 1, 20));

        return min(self::FIRST_WAIT_MINUTES * (2 ** $exponent), self::LONGEST_WAIT_MINUTES);
    }

    private function notReadyReason(Domain $domain): ?string
    {
        $name = (string) $domain->domain;
        if (! EngineAddresses::pointsHere($domain, $this->resolveIpv4)) {
            return "{$name} does not resolve to this server yet";
        }
        if (! $this->probe->answers("http://{$name}/")) {
            return "{$name} does not answer on port 80 here yet";
        }

        return null;
    }

    /**
     * @param  Carbon|null  $notBefore  the authority's own retry time, when later than the usual wait
     * @return Carbon when the name is due again
     */
    private function postpone(string $name, ?CertificateAttempt $attempt, string $reason, Carbon $now, ?Carbon $notBefore = null): Carbon
    {
        $attempt ??= new CertificateAttempt(['domain' => $name, 'attempts' => 0]);
        $attempt->attempts++;
        // From the minute the run started: the scheduler starts runs on the minute, and a time seconds past it would
        // miss the run the wait was meant to land on.
        $next = $now->copy()->startOfMinute()->addMinutes(self::waitMinutes($attempt->attempts));
        if ($notBefore !== null && $notBefore->greaterThan($next)) {
            // The first run at or after it: runs start on the minute.
            $next = $notBefore->copy()->setTimezone($next->getTimezone());
            if ($next->second > 0) {
                $next = $next->startOfMinute()->addMinute();
            }
        }
        $attempt->next_attempt_at = $next;
        $attempt->last_reason = mb_substr($reason, 0, 1024);
        $attempt->save();

        return $next;
    }

    private function forgetRemovedDomains(): void
    {
        CertificateAttempt::query()
            ->whereNotIn('domain', Domain::query()->select('domain'))
            ->delete();
    }
}
