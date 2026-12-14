<?php

namespace Tests\Integration\Project;

use App\Lib\Domains\DomainPlan;
use App\Lib\Project\NewProjectRules;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * A PanelAlpha Online tunnel serves the name it is attached to, so a create that names another domain with one is
 * refused, while one that names its panelalpha.online name or none at all goes through. A name under panelalpha.online
 * answers only through that tunnel, so asking for none with one is refused too.
 */
class NewProjectRulesTunnelTest extends TestCase
{
    public function test_an_online_tunnel_with_a_domain_of_its_own_is_refused(): void
    {
        $errors = $this->errors('shop.example.com', DomainPlan::TUNNEL_PANELALPHA);

        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('A PanelAlpha Online tunnel serves the name it is attached to', $errors[0]);
        $this->assertStringEndsWith('use the tunnels endpoint for shop.example.com.', $errors[0]);
    }

    public function test_an_online_tunnel_on_its_own_name_or_without_one_is_accepted(): void
    {
        $this->assertSame([], $this->errors('shop.'.DomainPlan::PANELALPHA_ONLINE, DomainPlan::TUNNEL_PANELALPHA));
        $this->assertSame([], $this->errors(null, DomainPlan::TUNNEL_PANELALPHA));
        $this->assertSame([], $this->errors('shop.example.com', DomainPlan::TUNNEL_NONE));
    }

    /** Without the PanelAlpha Online tunnel the name was never registered, and its public address served another site. */
    public function test_no_tunnel_on_a_name_under_panelalpha_online_is_refused(): void
    {
        foreach (['shop.'.DomainPlan::PANELALPHA_ONLINE, 'Shop.'.DomainPlan::PANELALPHA_ONLINE.'.', 'www.shop.'.DomainPlan::PANELALPHA_ONLINE] as $domain) {
            $errors = $this->errors($domain, DomainPlan::TUNNEL_NONE);

            $this->assertCount(1, $errors, $domain);
            $this->assertStringStartsWith('A name under panelalpha.online is served only through its PanelAlpha Online tunnel', $errors[0]);
        }
    }

    /** @return list<string> */
    private function errors(?string $domain, string $tunnel): array
    {
        $rules = NewProjectRules::rules('name', $domain, true);

        return Validator::make(['tunnel' => $tunnel], ['tunnel' => $rules['tunnel']])->errors()->get('tunnel');
    }
}
