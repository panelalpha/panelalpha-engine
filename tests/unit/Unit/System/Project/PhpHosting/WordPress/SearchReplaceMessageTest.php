<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use Mockery;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeWordPressSite;

/**
 * The message a search-replace answers with is what WP-CLI said: its summary, or the warning it writes to stderr when
 * it skips the run, as for a replacement identical to the search, where the message used to be empty.
 */
class SearchReplaceMessageTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_a_run_answers_with_wp_clis_summary(): void
    {
        $site = new FakeWordPressSite([], ['home' => 'https://old.test']);

        $result = $site->wordPress()->searchReplace()->run('old.test', 'new.test');

        $this->assertSame('Success', $result['message']);
    }

    public function test_a_skipped_run_answers_with_wp_clis_warning(): void
    {
        $site = new FakeWordPressSite([], ['home' => 'https://same.test']);

        $result = $site->wordPress()->searchReplace()->run('same.test', 'same.test');

        $this->assertSame("Replacement value 'same.test' is identical to search value 'same.test'. Skipping operation.", $result['message']);
        $this->assertSame('https://same.test', $site->options['home']);
    }
}
