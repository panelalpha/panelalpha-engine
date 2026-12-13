<?php

namespace Tests\Unit\System\Project;

use App\System\Project\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/** `mail.sender_domains_extra` takes domain names only: the relay compares each, subdomains included, as written. */
class MailSenderDomainsTest extends TestCase
{
    public function test_names_are_lowercased_deduplicated_and_split_on_commas_and_spaces(): void
    {
        $this->assertSame(
            ['brand.example', 'shop.example.org', 'xn--bcher-kva.example'],
            Settings::mailSenderDomains(' Brand.Example, shop.example.org.  brand.example,,xn--bcher-kva.example ')
        );
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'an IPv4 address' => [TestNetwork::DOCUMENTATION_1],
            'a bracketed IPv6 address' => ['[2001:db8::1]'],
            'a wildcard' => ['*.example.com'],
            'a single label' => ['localhost'],
            'an address' => ['news@brand.example'],
            'a URL' => ['https://brand.example'],
            'a label starting with a hyphen' => ['-brand.example'],
            'a numeric top-level label' => ['brand.123'],
            'a name under panelalpha.online' => ['shop-ab12.panelalpha.online'],
            'panelalpha.direct itself' => ['panelalpha.direct'],
            'one bad name among good ones' => ['brand.example,*.shop.example'],
            'nothing' => [' , '],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_value_that_is_not_a_list_of_domain_names_is_refused(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Settings::mailSenderDomains($value);
    }

    public function test_both_keys_are_project_settings_a_project_token_may_not_change(): void
    {
        $this->assertContains(Settings::KEY_MAIL_SENDER_DOMAINS_EXTRA, Settings::KEYS);
        $this->assertContains(Settings::KEY_MAIL_ANY_SENDER, Settings::KEYS);
        $this->assertSame([Settings::KEY_MAIL_SENDER_DOMAINS_EXTRA, Settings::KEY_MAIL_ANY_SENDER], Settings::MAIL_KEYS);
    }
}
