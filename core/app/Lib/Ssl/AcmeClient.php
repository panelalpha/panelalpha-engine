<?php

namespace App\Lib\Ssl;

use skoerfgen\ACMECert\ACME_Exception;
use skoerfgen\ACMECert\ACMECert;

/**
 * ACMECert that sends a refused request once. On a `rateLimited` answer with a Retry-After the library sent the same
 * request again at once, waiting only when the wait was under five minutes: Let's Encrypt's weekly limits name hours,
 * so every refused order was a second refused new-order. The refusal is a {@see RateLimited} with the authority's
 * retry time instead, for the caller to wait on. A stale nonce is still retried once, as the library does.
 */
final class AcmeClient extends ACMECert
{
    public const RATE_LIMITED = 'urn:ietf:params:acme:error:rateLimited';

    private const BAD_NONCE = 'urn:ietf:params:acme:error:badNonce';

    /**
     * @param  string  $type
     * @param  mixed  $payload
     * @param  bool  $retry
     * @return mixed
     */
    protected function request($type, $payload = '', $retry = false)
    {
        try {
            return parent::request($type, $payload, true);
        } catch (ACME_Exception $e) {
            if ($e->getType() === self::RATE_LIMITED) {
                $retryAt = $this->delay_until;
                // Read here, and not slept on by the next request this client makes.
                $this->delay_until = null;

                throw RateLimited::from($e->getMessage(), $retryAt === null ? null : (int) $retryAt, $e);
            }
            if (! $retry && $e->getType() === self::BAD_NONCE) {
                $this->log('Replay-Nonce expired, retrying previous request');

                return $this->request($type, $payload, true);
            }

            throw $e;
        }
    }
}
