<?php

namespace Tests\Unit\Ssl;

use App\Lib\Ssl\CertificateFacts;
use App\Lib\Ssl\CertificateStatus;
use PHPUnit\Framework\TestCase;

/**
 * The engine signs a name longer than 64 characters (a 63-character first label) without a common name, which OpenSSL
 * caps there; its own certificate is still self-signed, not `untrusted_issuer`. The fixture is such a certificate, as
 * the engine signs it, valid until 2036.
 */
class SelfSignedWithoutCommonNameTest extends TestCase
{
    private const LONG_NAME = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.10-10-14-23.nip.io';

    private const ENGINE_SIGNED = <<<'PEM'
-----BEGIN CERTIFICATE-----
MIIDqzCCApOgAwIBAgIUQiV875ACL0uZOR44HeXR2Rhw+fcwDQYJKoZIhvcNAQEL
BQAwRTELMAkGA1UEBhMCVVMxEzARBgNVBAgMCkNhbGlmb3JuaWExEzARBgNVBAoM
ClBhbmVsQWxwaGExDDAKBgNVBAsMA09yZzAeFw0yNjEyMTMxNDM4MzNaFw0zNjEy
MTAxNDM4MzNaMEUxCzAJBgNVBAYTAlVTMRMwEQYDVQQIDApDYWxpZm9ybmlhMRMw
EQYDVQQKDApQYW5lbEFscGhhMQwwCgYDVQQLDANPcmcwggEiMA0GCSqGSIb3DQEB
AQUAA4IBDwAwggEKAoIBAQDAKFodCzQY1dCGeqzmnw5eWpdHxyQ4WY2U0dc5RBgW
I+UZ77c8HCRf9QdPvobgKwm6Wh7B5C0OcyEISPWYqdCRAyDbRq4nRP745sE7QA3Y
m1wT43sqapZoWO68K+cFMvY8nnDovOVR78+FoYc4O9RDUxMy1QhCxUw32RkO7xg4
6zvqCSbz3vTKp4ecu4etX3nJkTY2AHgxa8WupkyL/HIGCT7TK8pr1Z7JGvvIHqR7
ntzjeMfTdUh/8G45dQLWOjxj55xK71ANS+Pj+yyslYgbMw0Y2YVL68muzBor+3NP
5ZZrZL0ODMn+Kj8lOd7Wbsl1WBPx5hpdB1mEAceqiw05AgMBAAGjgZIwgY8wHQYD
VR0OBBYEFD3kayU5t++hHnTjWAl9bRDEqWRHMA8GA1UdEwEB/wQFMAMBAf8wXQYD
VR0RBFYwVIJSYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFh
YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhLjEwLTEwLTE0LTIzLm5pcC5pbzANBgkq
hkiG9w0BAQsFAAOCAQEAIihgtvXASBnu1xHZ57nzPwenrW+aI7n4yZClCzbbIQWT
wGsaAIFtXdAm3basnnTs7dxcusoK/bYsXp+xfgsc/YmJ066cgWiwzNAzLiXD71ZJ
bWg9GZss4S13TfiUWdPsTJFxxuSlXVaLYFF4L8qFP/gtdVSlN74naZI+wkyEON0B
WZA2/FpX5QkVzkFAZxUL8jmYSLernL+SmRnOXVa4olApTjzfRY/lpkDLFLwInpKi
UgJUax5zLKBusrWoARU7vxfWg8LDDgTTRKwx5jq7yJkBSCxhaRTll2FV8vmpJBkV
2uxPvCwCcWY7Q9tpdvj++/bThSsE5c/SqL1nOIccCg==
-----END CERTIFICATE-----
PEM;

    public function test_the_engines_certificate_for_a_name_too_long_for_a_common_name_is_self_signed(): void
    {
        $facts = CertificateFacts::fromPem(self::ENGINE_SIGNED);
        $this->assertNotNull($facts);
        $this->assertSame('', $facts['common_name'], 'the fixture has no common name');

        $status = CertificateStatus::of($facts, self::LONG_NAME, (int) $facts['not_before'] + 86400);

        $this->assertTrue($status['self_signed']);
        $this->assertSame(CertificateStatus::SELF_SIGNED, $status['status']);
        $this->assertTrue($status['covers_domain']);
    }

    public function test_names_without_a_common_name_are_self_signed_only_when_issuer_and_subject_are_one(): void
    {
        $facts = [
            'common_name' => '',
            'issuer_name' => 'Some CA',
            'issuer_common_name' => '',
            'not_before' => time() - 86400,
            'not_after' => time() + 86400,
            'domains' => [self::LONG_NAME],
        ];

        $this->assertFalse(CertificateStatus::of($facts + ['self_issued' => false], self::LONG_NAME)['self_signed']);
        $this->assertFalse(CertificateStatus::of($facts, self::LONG_NAME)['self_signed']);
        $this->assertTrue(CertificateStatus::of($facts + ['self_issued' => true], self::LONG_NAME)['self_signed']);
    }
}
