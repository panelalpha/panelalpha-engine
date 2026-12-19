<?php

namespace Tests\Integration\System\Services;

use App\System;
use App\System\Filesystem;
use App\System\Services\Exim;
use Tests\TestCase;

/** The smarthost transport's TLS options, rendered from the shipped template. */
class EximTransportTlsTest extends TestCase
{
    private const DEFAULTS = [
        'smarthost_provider' => '',
        'sendgrid_api_token' => '',
        'mailchannels_username' => '',
        'mailchannels_password' => '',
        'amazon_ses_smtp_endpoint' => '',
        'amazon_ses_starttls_port' => '',
        'amazon_ses_smtp_username' => '',
        'amazon_ses_smtp_password' => '',
        'smtp_host' => '',
        'smtp_port' => '',
        'smtp_username' => '',
        'smtp_password' => '',
        'smtp_implicit_tls' => '',
        'sender_domain' => '',
    ];

    public function test_implicit_tls_applies_to_the_smtp_relay(): void
    {
        $transport = $this->transport(['smarthost_provider' => 'smtp', 'smtp_host' => 'smtp.example.net', 'smtp_port' => '465', 'smtp_implicit_tls' => '1']);

        $this->assertStringContainsString('REMOTE_SMTP_SMARTHOST_PROTOCOL = smtps', $transport);
    }

    /** The flag stays stored when the provider changes, as smtp_host does; their STARTTLS port got a TLS handshake. */
    public function test_implicit_tls_kept_from_the_smtp_relay_is_not_applied_to_another_provider(): void
    {
        $kept = ['smtp_host' => 'smtp.example.net', 'smtp_port' => '465', 'smtp_implicit_tls' => '1'];
        $providers = [
            'sendgrid' => ['sendgrid_api_token' => 'SG.token'],
            'mailchannels' => ['mailchannels_username' => 'mc', 'mailchannels_password' => 'secret'],
            'amazon_ses' => ['amazon_ses_smtp_endpoint' => 'email-smtp.eu-west-1.amazonaws.com', 'amazon_ses_starttls_port' => '587',
                'amazon_ses_smtp_username' => 'AKIA', 'amazon_ses_smtp_password' => 'secret'],
            '' => [],
        ];
        foreach ($providers as $provider => $fields) {
            $transport = $this->transport(['smarthost_provider' => $provider, ...$kept, ...$fields]);

            $this->assertStringNotContainsString('REMOTE_SMTP_SMARTHOST_PROTOCOL', $transport, "provider '{$provider}'");
        }
    }

    /** @param  array<string, string>  $config */
    private function transport(array $config): string
    {
        return (new Exim($this->system()))->transportConf([...self::DEFAULTS, ...$config]);
    }

    private function system(): System
    {
        return new class (dirname(__DIR__, 5)) extends System {
            public function __construct(private string $root)
            {
            }

            public function engineDirPath(): string
            {
                return $this->root;
            }

            public function filesystem(): Filesystem
            {
                return new class extends Filesystem {
                    public function __construct()
                    {
                    }

                    public function fileGetContents(string $path): string
                    {
                        $contents = file_get_contents($path);
                        if ($contents === false) {
                            throw new \RuntimeException("Cannot read {$path}");
                        }

                        return $contents;
                    }
                };
            }
        };
    }
}
