<?php

namespace Tests\Unit\System\Project\Git;

use App\System\Project\Git\Ref as GitRef;
use PHPUnit\Framework\TestCase;

class GitRefTest extends TestCase
{
    public function test_accepts_normal_branch_names(): void
    {
        $this->assertTrue(GitRef::isValidName('main'));
        $this->assertTrue(GitRef::isValidName('feature/foo'));
        $this->assertTrue(GitRef::isValidName('v1.2.3'));
    }

    public function test_rejects_option_injection_and_unsafe_names(): void
    {
        $this->assertFalse(GitRef::isValidName(''));
        $this->assertFalse(GitRef::isValidName('-a'));
        $this->assertFalse(GitRef::isValidName('--output=/tmp/x'));
        $this->assertFalse(GitRef::isValidName('foo..bar'));
        $this->assertFalse(GitRef::isValidName('foo@{bar'));
        $this->assertFalse(GitRef::isValidName('foo:bar'));
        $this->assertFalse(GitRef::isValidName('.hidden'));
        $this->assertFalse(GitRef::isValidName('foo.lock'));
    }

    public function test_rejects_shell_metacharacters_git_itself_would_take(): void
    {
        foreach (['main;id', 'a&b', 'a|b', 'a$b', 'a`id`', 'a<b', 'a>b', "a'b", 'a"b', "a\x7fb"] as $name) {
            $this->assertFalse(GitRef::isValidName($name), $name);
        }
    }

    public function test_still_accepts_punctuation_branch_names_carry(): void
    {
        foreach (['release/1.2', 'fix-#12', 'user+topic', 'feat_x', 'a,b', 'v1(beta)', 'a=b', 'a%b'] as $name) {
            $this->assertTrue(GitRef::isValidName($name), $name);
        }
    }
}
