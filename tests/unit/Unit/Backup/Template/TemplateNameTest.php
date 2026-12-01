<?php

namespace Tests\Unit\Backup\Template;

use App\Lib\Backup\Template\TemplateName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The names a client may give a template, which become its folder in a store. */
class TemplateNameTest extends TestCase
{
    #[DataProvider('names')]
    public function test_a_name(string $name, bool $valid): void
    {
        $this->assertSame($valid, TemplateName::isValid($name));
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function names(): iterable
    {
        yield 'one letter' => ['a', true];
        yield 'letters, digits, - and _' => ['wp-shop_2', true];
        yield 'sixty-four characters' => [str_repeat('a', 64), true];
        yield 'sixty-five characters' => [str_repeat('a', 65), false];
        yield 'an upper-case letter' => ['Shop', false];
        yield 'a leading dash' => ['-shop', false];
        yield 'a trailing underscore' => ['shop_', false];
        yield 'a dot' => ['shop.v2', false];
        yield 'a slash' => ['shop/v2', false];
        yield 'a parent folder' => ['..', false];
        yield 'empty' => ['', false];
        yield 'a trailing newline' => ["shop\n", false];
        yield 'digits only, a backup id of a project named templates' => ['42', false];
        yield 'digits and a letter' => ['42a', true];
    }
}
