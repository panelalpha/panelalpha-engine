<?php

namespace Tests\Integration\Project\Create;

use App\Exceptions\ProblemException;
use App\Lib\Project\Create\CreateFields;
use Tests\TestCase;

/** A typed create's refusal names the fields the caller sent, in the message as well as in `field`. */
class CreateFieldsTest extends TestCase
{
    public function test_a_hint_naming_the_flat_field_names_the_typed_one(): void
    {
        $refusal = ProblemException::of([[
            'field' => 'git_branch',
            'code' => 'git_branch_not_found',
            'message' => "example.test has no branch or tag named 'gałąź'. The default branch is 'main'; omit `git_branch` to use it.",
        ]]);

        $renamed = CreateFields::renamed($refusal);

        $this->assertInstanceOf(ProblemException::class, $renamed);
        $this->assertSame('source.branch', $renamed->problems[0]['field']);
        $this->assertSame('git_branch_not_found', $renamed->problems[0]['code']);
        $this->assertSame(
            "example.test has no branch or tag named 'gałąź'. The default branch is 'main'; omit `source.branch` to use it.",
            $renamed->problems[0]['message'],
        );
    }

    public function test_a_message_without_the_field_in_backticks_is_left_as_it_is(): void
    {
        $refusal = ProblemException::of([['field' => 'git_branch', 'code' => 'branch_invalid', 'message' => 'git_branch is not a valid ref.']]);

        $this->assertSame('git_branch is not a valid ref.', CreateFields::renamed($refusal)->problems[0]['message']);
    }
}
