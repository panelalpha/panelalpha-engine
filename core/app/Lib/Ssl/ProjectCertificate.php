<?php

namespace App\Lib\Ssl;

use App\Exceptions\ProblemException;
use App\Exceptions\WebserverConfigRejectedException;
use App\Lib\Project\ProjectCreator;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Project\Dind;
use App\System\Services\Webserver\VhostLock;
use RuntimeException;

/**
 * A certificate for one project domain on demand: one sequence for `ssl:project-cert:request` and `POST …/request-ssl-cert`
 * so neither drifts, and one for `ssl:project-cert:remove` and `DELETE …/installed-ssl-cert`.
 */
final class ProjectCertificate
{
    /**
     * Request, install and report. The array is the same shape
     * {@see CertificateStatus} returns everywhere else.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException when the name is one no authority will issue
     *                          for; the caller turns that into its own kind of refusal
     * @throws \Throwable when the authority declined — the site keeps the
     *                    certificate it already had
     * @throws ProblemException 409 certificate_order_running while another order for the name runs
     */
    public static function request(Domain $domain, bool $staging = false): array
    {
        $name = $domain->domain;
        $issuer = self::issuer($staging);

        $reason = self::sslOffReason($domain) ?? $issuer->ineligibleReason($name);
        if ($reason !== null) {
            throw new RuntimeException($reason);
        }

        return CertificateOrderLock::forOrder($name, function () use ($domain, $name, $issuer, $staging): array {
            // A delete that ran while this order waited for its turn took the vhost and the files with it.
            if (! Domain::query()->whereKey($domain->getKey())->exists()) {
                throw new RuntimeException("{$name} was deleted, so no certificate was ordered for it.");
            }

            $connection = $domain->projectDomain();
            if ($staging) {
                return self::rehearsed($issuer->rehearse($connection), $name);
            }
            $issuer->issue($connection);

            $connection->rebuild();
            self::remember($domain->user);

            return CertificateStatus::of($connection->getSslCertificateInfo(), $name) + ['installed' => true];
        });
    }

    /**
     * A staging order is a rehearsal: it is run to the end, and the certificate it ends in is reported, not installed,
     * so the live site never carries a certificate no browser trusts.
     *
     * @param  array{certificate: string, intermediates: string}  $issued
     * @return array<string, mixed>
     */
    private static function rehearsed(array $issued, string $name): array
    {
        $facts = CertificateFacts::fromPem($issued['certificate'], $issued['intermediates']) ?? [];

        return CertificateStatus::of($facts, $name) + ['installed' => false, 'rehearsal' => true];
    }

    /**
     * Refresh a DinD project's `details.ssl` after its certificate changed.
     * User::project() is the System\Project wrapper; the DinD driver is its runtime().
     */
    public static function remember(?User $user): void
    {
        $runtime = $user?->project(app(System::class))->runtime();
        if ($runtime instanceof Dind) {
            $runtime->appCertificate()->remember();
        }
    }

    /**
     * Put a certificate somebody brought on a domain: `ssl:project-cert:install` and `PUT …/install-ssl-cert`.
     * The caller has checked the certificate.
     *
     * @return bool false when the domain was deleted while the install waited for the vhost lock
     *
     * @throws ProblemException ssl_disabled, or 409 webserver_switching while the webserver is being changed
     * @throws WebserverConfigRejectedException when the webserver refused it; the domain keeps the certificate it had
     */
    public static function install(Domain $domain, string $cert, string $key, string $ca = ''): bool
    {
        $sslOff = self::sslOffReason($domain);
        if ($sslOff !== null) {
            throw ProblemException::one('domain', 'ssl_disabled', $sslOff);
        }
        // A switch rebuilds every vhost from the files on disk, so an install during it would fail to reload and yet
        // be served once the switch ends.
        ProjectCreator::refuseWhileWebserverSwitches();

        // A domain still being added or removed holds the vhost lock and writes its own certificate files: the
        // install waits for it, so it neither has its files replaced nor writes them under a name that is gone.
        return VhostLock::run(static function () use ($domain, $cert, $key, $ca): bool {
            if (! VhostLock::stillStored($domain)) {
                return false;
            }
            $hosted = $domain->projectDomain();
            $previous = $hosted->certificateSnapshot();
            $hosted->installCertificate($cert, $key, $ca);

            try {
                $domain->getUser()->project()->reloadWebserver();
                app(System::class)->webserver()->reload();
            } catch (WebserverConfigRejectedException $e) {
                // The 409 says the sites keep what they had; with the refused files left in place the next change of
                // any site on the host would be refused too.
                $hosted->restoreCertificateSnapshot($previous);

                throw $e;
            }

            return true;
        });
    }

    /**
     * Drop the certificate installed on a domain and give it the one a new domain gets: the engine's own where that
     * covers the name, otherwise what the issuer setting names. The old one's ACME state goes with it. A domain already
     * on a certificate the engine made keeps it, so nothing is issued again.
     *
     * @return array<string, mixed> the certificate the domain carries now, as `installed-ssl-cert` reports it
     *
     * @throws ProblemException ssl_disabled, when the domain has SSL turned off and so no certificate to put back; 409
     *                          domain_deleted, when the domain was deleted while the removal waited for the vhost lock
     */
    public static function remove(Domain $domain): array
    {
        if (! $domain->sslEnabled()) {
            throw ProblemException::one(
                'domain',
                'ssl_disabled',
                "{$domain->domain} has SSL turned off, so it has no certificate to put back."
            );
        }

        // An install of the same name writes these files under the vhost lock: without it a removal sent alongside wrote
        // its own certificate over the install's half way, and one of the two answered a bare 500 (502 in the panel).
        return VhostLock::run(static function () use ($domain): array {
            if (! VhostLock::stillStored($domain)) {
                throw ProblemException::conflict(
                    'domain',
                    'domain_deleted',
                    "{$domain->domain} was deleted while its certificate was being removed."
                );
            }
            $connection = $domain->getUser()->project(app(System::class))->domain($domain);
            if (! $connection->carriesEngineCertificate()) {
                $connection->resetCertificate();
                self::remember($domain->getUser());
            }

            return $connection->getSslCertificateInfo();
        });
    }

    /**
     * What a request would do, without doing it.
     *
     * @return array<string, mixed>
     */
    public static function plan(Domain $domain, bool $staging = false): array
    {
        $name = $domain->domain;
        $ineligible = self::sslOffReason($domain) ?? self::issuer($staging)->ineligibleReason($name);

        return [
            'domain' => $name,
            'authority' => $staging ? AcmeIssuer::LETS_ENCRYPT_STAGING : Issuers::directoryUrl(),
            'account_email' => Issuers::email(),
            'challenge' => 'http-01',
            'challenge_url' => "http://{$name}/.well-known/acme-challenge/",
            'ineligible_reason' => $ineligible,
            'issuable' => $ineligible === null,
        ];
    }

    /** A domain added without SSL has no server on 443, so a certificate for it would never be served. */
    public static function sslOffReason(Domain $domain): ?string
    {
        return $domain->sslEnabled() ? null : "{$domain->domain} has SSL turned off, so a certificate for it would never be served.";
    }

    /**
     * Staging keeps its own accounting and trust, so a request is rehearsed there without spending anything that counts:
     * the shared zones' fleet budget guards production only. Renewal asks here too, as the constructor's default refuses
     * names the setting allows.
     */
    public static function issuer(bool $staging): AcmeIssuer
    {
        return $staging
            ? new AcmeIssuer(AcmeIssuer::LETS_ENCRYPT_STAGING, Issuers::email(), null, null, sharedZoneAllowed: true)
            : new AcmeIssuer(Issuers::directoryUrl(), Issuers::email(), null, null, Issuers::sharedZoneIssuanceAllowed());
    }
}
