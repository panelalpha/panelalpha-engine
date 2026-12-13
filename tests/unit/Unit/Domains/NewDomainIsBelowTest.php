<?php

namespace Tests\Unit\Domains;

use App\Lib\Domains\NewDomain;
use PHPUnit\Framework\TestCase;

/** A subdomain is a name below its parent, not any name that happens to end with the parent's letters. */
class NewDomainIsBelowTest extends TestCase
{
    public function test_a_name_below_the_parent_is_below_it(): void
    {
        $this->assertTrue(NewDomain::isBelow('shop.example.com', 'example.com'));
        $this->assertTrue(NewDomain::isBelow('a.b.example.com', 'example.com'));
        $this->assertTrue(NewDomain::isBelow('Shop.Example.COM', 'example.com'));
        $this->assertTrue(NewDomain::isBelow('shop.example.com.', 'example.com.'));
    }

    public function test_a_sibling_that_ends_with_the_parents_letters_is_not(): void
    {
        $this->assertFalse(NewDomain::isBelow('evil-example.com', 'example.com'));
        $this->assertFalse(NewDomain::isBelow('myexample.com', 'example.com'));
    }

    public function test_the_parent_itself_another_name_and_an_empty_parent_are_not(): void
    {
        $this->assertFalse(NewDomain::isBelow('example.com', 'example.com'));
        $this->assertFalse(NewDomain::isBelow('shop.other.com', 'example.com'));
        $this->assertFalse(NewDomain::isBelow('shop.example.com', ''));
        $this->assertFalse(NewDomain::isBelow('shop.example.com', '.'));
    }
}
