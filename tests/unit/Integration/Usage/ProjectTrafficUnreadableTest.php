<?php

namespace Tests\Integration\Usage;

use App\Integrations\Statistics\Statistics;
use App\Lib\Usage\ProjectTraffic;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A project whose transfer cannot be read is skipped and logged, one whose visitors cannot be read keeps its transfer. */
class ProjectTrafficUnreadableTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_an_unreadable_project_is_left_out_of_the_sample(): void
    {
        $this->makeMainDomain($this->makeUser('shop'), 'shop.example.test');
        $this->makeMainDomain($this->makeUser('blog'), 'blog.example.test');
        $statistics = Mockery::mock(Statistics::class);
        $statistics->shouldReceive('projectCalendarMonthBytes')->with(['shop.example.test'])->andThrow(new \RuntimeException('awstats data unreadable'));
        $statistics->shouldReceive('projectCalendarMonthBytes')->with(['blog.example.test'])->andReturn(2048);
        $statistics->shouldReceive('projectCalendarMonthVisitors')->with(['blog.example.test'])->andReturn(['unique' => 3, 'visits' => 9]);
        Log::spy();

        $this->assertSame(1, (new ProjectTraffic($statistics))->sample());

        $this->assertSame(['blog'], array_keys(ProjectTraffic::all()));
        $this->assertSame(2048, ProjectTraffic::all()['blog']['used_bytes']);
        Log::shouldHaveReceived('warning')->with("Could not read this month's transfer of shop: awstats data unreadable");
    }

    public function test_unreadable_visitors_keep_the_transfer(): void
    {
        $this->makeMainDomain($this->makeUser('shop'), 'shop.example.test');
        $statistics = Mockery::mock(Statistics::class);
        $statistics->shouldReceive('projectCalendarMonthBytes')->with(['shop.example.test'])->andReturn(4096);
        $statistics->shouldReceive('projectCalendarMonthVisitors')->with(['shop.example.test'])->andThrow(new \RuntimeException('awstats data unreadable'));
        Log::spy();

        $this->assertSame(1, (new ProjectTraffic($statistics))->sample());

        $this->assertSame(['used_bytes' => 4096, 'unique' => null, 'visits' => null], array_slice(ProjectTraffic::all()['shop'], 1, 3));
        Log::shouldHaveReceived('warning')->with("Could not read this month's visitors of shop: awstats data unreadable");
    }
}
