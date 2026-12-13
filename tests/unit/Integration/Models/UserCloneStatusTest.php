<?php

namespace Tests\Integration\Models;

use App\Lib\Domains\CopyDomain;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A clone is a new active project from the moment its rows are saved, like a create, unless its source is suspended. */
class UserCloneStatusTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_clone_is_active_from_the_start(): void
    {
        $live = $this->makeUser('shop', ['template' => 'dind'], 'shop.example.com');

        $clone = $live->makeClone('shopcopy', CopyDomain::forClone($live->domain, null));

        $this->assertSame('active', $clone->status);
        $this->assertSame('active', $clone->refresh()->status);
    }

    /** A suspension is the operator's: a clone of a suspended project came out active and served its site. */
    public function test_a_clone_of_a_suspended_project_is_suspended_too(): void
    {
        $live = $this->makeUser('shop', ['template' => 'dind'], 'shop.example.com');
        $live->status = 'suspended';
        $live->save();

        $clone = $live->makeClone('shopcopy', CopyDomain::forClone($live->domain, null));

        $this->assertSame('suspended', $clone->refresh()->status);
    }
}
