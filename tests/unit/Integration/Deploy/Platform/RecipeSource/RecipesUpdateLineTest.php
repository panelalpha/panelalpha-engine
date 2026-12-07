<?php

namespace Tests\Integration\Deploy\Platform\RecipeSource;

use App\Console\Commands\Recipes\RecipesUpdateCommand;
use PHPUnit\Framework\TestCase;

/** The one line `pae recipes:update` prints. */
class RecipesUpdateLineTest extends TestCase
{
    public function test_a_message_without_a_full_stop_is_closed_before_the_commit(): void
    {
        $line = RecipesUpdateCommand::summary([
            'result' => 'failed',
            'message' => 'git ls-remote failed: fatal: unable to access the source: Could not connect to server',
            'commit' => str_repeat('a', 40),
        ]);

        $this->assertSame(
            'Recipes: failed. git ls-remote failed: fatal: unable to access the source: Could not connect to server. In use: '.str_repeat('a', 40).'.',
            $line
        );
    }

    public function test_a_message_with_a_full_stop_gets_no_second_one(): void
    {
        $line = RecipesUpdateCommand::summary(['result' => 'unchanged', 'message' => 'Up to date.', 'commit' => str_repeat('b', 40)]);

        $this->assertSame('Recipes: unchanged. Up to date. In use: '.str_repeat('b', 40).'.', $line);
    }

    public function test_no_commit_in_use_ends_with_the_message(): void
    {
        $line = RecipesUpdateCommand::summary(['result' => 'failed', 'message' => 'Could not check the source: it did not answer within 15 s.', 'commit' => null]);

        $this->assertSame('Recipes: failed. Could not check the source: it did not answer within 15 s.', $line);
    }

    public function test_an_empty_message_leaves_no_stray_full_stop(): void
    {
        $this->assertSame('Recipes: disabled.', RecipesUpdateCommand::summary(['result' => 'disabled', 'message' => '', 'commit' => null]));
    }
}
