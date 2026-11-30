<?php

namespace Tests\Unit\Models;

use App\Models\ProxyRule;
use PHPUnit\Framework\TestCase;

/**
 * Which upstream protocol a generated rule ends a sync with: a recipe's https, a deploy's
 * measured https, an operator's hand switch to https, and the plain http everything falls back to.
 */
class ProxyRuleProtocolTest extends TestCase
{
    public function test_https_from_the_project_is_written(): void
    {
        $this->assertSame('https', ProxyRule::upstreamProtocolAfter(true, 'http', null, 'https'));
        $this->assertSame('https', ProxyRule::upstreamProtocolAfter(false, null, null, 'https'));
    }

    /** Nothing says https now: a new rule is http, and so is one that had no protocol yet. */
    public function test_nothing_declared_is_plain_http(): void
    {
        $this->assertSame('http', ProxyRule::upstreamProtocolAfter(false, null, null, null));
        $this->assertSame('http', ProxyRule::upstreamProtocolAfter(true, null, null, null));
        $this->assertSame('http', ProxyRule::upstreamProtocolAfter(true, 'http', null, null));
    }

    /** An operator switched a generated rule to https by hand; the deploy leaves it alone. */
    public function test_an_operators_switch_to_https_stays(): void
    {
        $this->assertSame('https', ProxyRule::upstreamProtocolAfter(true, 'https', null, null));
    }

    /** A recipe dropped its `port_scheme: https`, so the https it had asked for goes back to http. */
    public function test_a_recipe_that_drops_the_key_reverts_to_http(): void
    {
        $this->assertSame('http', ProxyRule::upstreamProtocolAfter(true, 'https', 'recipe', null));
    }

    /**
     * A deploy measured the app port over TLS and kept it; the next deploy passes https again
     * (the project remembers it) and the rule keeps it. Only when the probe no longer finds TLS
     * does a measured https go back to http -- a measurement never outlives the next one.
     */
    public function test_a_measured_https_follows_the_probe(): void
    {
        $this->assertSame('https', ProxyRule::upstreamProtocolAfter(true, 'https', 'probe', 'https'));
        $this->assertSame('http', ProxyRule::upstreamProtocolAfter(true, 'https', 'probe', null));
    }
}
