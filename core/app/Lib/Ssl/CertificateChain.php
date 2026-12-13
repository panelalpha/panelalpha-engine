<?php

namespace App\Lib\Ssl;

/**
 * Puts an installed certificate and its CA bundle in signing order, since a client that takes the chain in the order
 * given fails to verify an out-of-order one: the leaf, then each certificate followed by the one that signed it, then
 * the certificates that sign none of them, in the order they were sent. A chain already in order is left exactly as
 * sent, comment lines included.
 */
final class CertificateChain
{
    /**
     * The certificate field keeps as many certificates as it was sent with, so a file that serves only the certificate
     * field still holds the same number of them.
     *
     * @return array{cert: string, ca: string}
     */
    public static function inSigningOrder(string $cert, string $ca = ''): array
    {
        $certBlocks = self::blocks($cert);
        $caBlocks = trim($ca) === '' ? [] : self::blocks($ca);
        $given = [...$certBlocks, ...$caBlocks];
        if (count($given) < 3) {
            // A leaf and one more: the other one either signed the leaf or signs nothing here, so the order holds.
            return ['cert' => $cert, 'ca' => $ca];
        }

        $ordered = self::ordered($given);
        if ($ordered === $given) {
            return ['cert' => $cert, 'ca' => $ca];
        }

        $inCert = count($certBlocks);

        return [
            'cert' => implode(PHP_EOL, array_slice($ordered, 0, $inCert)).PHP_EOL,
            'ca' => $caBlocks === [] ? '' : implode(PHP_EOL, array_slice($ordered, $inCert)).PHP_EOL,
        ];
    }

    /**
     * The first block is the leaf: its key was checked against it. Each next one is the first of the rest that signed
     * the one before, until a self-issued certificate (a root) or one whose signer was not sent.
     *
     * @param  non-empty-list<string>  $given
     * @return list<string>
     */
    private static function ordered(array $given): array
    {
        $current = $given[0];
        $ordered = [$current];
        $rest = array_slice($given, 1);

        while ($rest !== [] && ! self::isSelfIssued($current)) {
            $signer = null;
            foreach ($rest as $index => $candidate) {
                if (@openssl_x509_verify($current, $candidate) === 1) {
                    $signer = $index;
                    break;
                }
            }
            if ($signer === null) {
                break;
            }
            $current = $rest[$signer];
            $ordered[] = $current;
            unset($rest[$signer]);
        }

        return [...$ordered, ...array_values($rest)];
    }

    /** @return list<string> */
    private static function blocks(string $pem): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pem, $matches);

        return $matches[0];
    }

    private static function isSelfIssued(string $cert): bool
    {
        $parsed = @openssl_x509_parse($cert);

        return is_array($parsed) && ($parsed['subject'] ?? null) === ($parsed['issuer'] ?? null);
    }
}
