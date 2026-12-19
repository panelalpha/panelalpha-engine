<?php

namespace Tests\Integration\Ssl;

use App\Models\CertificateAttempt;
use App\Models\Domain;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A name's certificate backoff goes with the domain: a domain deleted and added again waited out the backoff the
 * earlier one ran up, as only the automatic issuance's own run ever pruned the rows.
 */
class CertificateAttemptsForgottenTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_deleted_domain_takes_its_backoff_with_it(): void
    {
        $domain = $this->makeMainDomain($this->makeUser('alice', [], 'shop.test'), 'shop.test');
        $this->backoff('shop.test');
        $this->backoff('other.test');

        $domain->delete();

        $this->assertNull(CertificateAttempt::for('shop.test'));
        $this->assertNotNull(CertificateAttempt::for('other.test'), 'another name keeps its own');
    }

    public function test_a_name_added_again_starts_without_the_earlier_backoff(): void
    {
        $this->backoff('shop.test');

        $this->makeMainDomain($this->makeUser('bob', [], 'shop.test'), 'shop.test');

        $this->assertNull(CertificateAttempt::for('shop.test'));
    }

    public function test_domains_whose_project_is_gone_take_their_backoff_with_them(): void
    {
        DB::table('domains')->insert([
            'user_id' => 999,
            'domain' => 'orphan.test',
            'type' => 'main',
            'details' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->backoff('orphan.test');

        $this->assertSame(['orphan.test'], Domain::deleteWithoutProject());

        $this->assertNull(CertificateAttempt::for('orphan.test'));
    }

    private function backoff(string $name): void
    {
        (new CertificateAttempt([
            'domain' => $name,
            'attempts' => 5,
            'next_attempt_at' => Carbon::now()->addHours(6),
            'last_reason' => 'DNS problem: NXDOMAIN',
        ]))->save();
    }
}
