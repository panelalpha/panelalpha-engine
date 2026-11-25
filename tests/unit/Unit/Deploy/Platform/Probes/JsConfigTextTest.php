<?php

namespace Tests\Unit\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\Probes\JsConfigText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A key counts where it applies to every build of the config's own object, under exactly the keys of its path.
 */
class JsConfigTextTest extends TestCase
{
    private const OUT_DIR = '/\boutDir\s*:\s*([\'"])([^\'"]*)\1/';

    /** @return array<string, array{0: string, 1: list<string>, 2: list<string>}> */
    public static function ownKeys(): array
    {
        return [
            'top level' => ["export default defineConfig({ outDir: 'a' })", [], ['a']],
            'module.exports' => ["module.exports = { outDir: 'a' }", [], ['a']],
            'under a key' => ["export default { build: { outDir: 'a' } }", ['build'], ['a']],
            'not under another key' => ["export default { test: { outDir: 'a' } }", ['build'], []],
            'line comment' => ["export default {\n  // outDir: 'old',\n  outDir: 'a' }", [], ['a']],
            'trailing comment' => ["export default { base: '/', // outDir: 'old'\n outDir: 'a' }", [], ['a']],
            'block comment' => ["export default { /* outDir: 'old', */ outDir: 'a' }", [], ['a']],
            'a url is no comment' => ["export default { site: 'https://x.dev', outDir: 'a' }", [], ['a']],
            'inside a string' => ["export default { note: \"outDir: 'old'\", outDir: 'a' }", [], ['a']],
            'a regex with quotes' => ["export default { test: /['\"]/, outDir: 'a' }", [], ['a']],
            'a regex with slashes' => ["export default { rules: [{ test: /.*src\\/app\\/.*\\.html$/ }], outDir: 'a' }", [], ['a']],
            'a plugin option' => ["export default { plugins: [x({ outDir: 'p' })], outDir: 'a' }", [], ['a']],
            'a call under a key' => ["export default { adapter: node({ outDir: 'p' }) }", [], []],
            'ternary branch' => ["export default { ...(prod ? { outDir: 'p' } : {}) }", [], []],
            'ternary else' => ["export default dev ? {} : { outDir: 'p' }", [], []],
            'and' => ["export default { ...(prod && { outDir: 'p' }) }", [], []],
            'or' => ["export default custom || { outDir: 'p' }", [], []],
            'nullish' => ["export default custom ?? { outDir: 'p' }", [], []],
            'if block' => ["export default defineConfig(({ mode }) => {\n  if (mode === 'lib') { return { outDir: 'p' } }\n  return { outDir: 'a' }\n})", [], ['a']],
            'else block' => ["export default () => { if (x) { y() } else { return { outDir: 'p' } } }", [], []],
            'switch case' => ["export default (m) => { switch (m) { case 'a': return { outDir: 'p' } } }", [], []],
            'arrow returning an object' => ["export default defineConfig(({ command }) => ({ build: { outDir: 'a' } }))", ['build'], ['a']],
            'typed arrow' => ["export default defineConfig(({ mode }): UserConfig => ({ outDir: 'a' }))", [], ['a']],
            'function body' => ["export default function config() { return { outDir: 'a' } }", [], ['a']],
            'arrow under a key' => ["export default { vite: () => ({ build: { outDir: 'p' } }) }", ['build'], []],
            'method under a key' => ["export default { vite() { return { build: { outDir: 'p' } } } }", ['build'], []],
            'wrapped twice' => ["module.exports = withA(opts)(withB({ outDir: 'a' }))", [], ['a']],
            'quoted key path' => ["export default { 'build': { outDir: 'a' } }", ['build'], ['a']],
            'variable then export' => ["const config = { outDir: 'a' };\nexport default config;", [], ['a']],
            'array of configs' => ["module.exports = [{ outDir: 'a' }, { outDir: 'b' }]", [], ['a', 'b']],
        ];
    }

    /**
     * @param  list<string>  $path
     * @param  list<string>  $expected
     */
    #[DataProvider('ownKeys')]
    public function test_own_matches(string $config, array $path, array $expected): void
    {
        $values = array_map(static fn (array $m): string => $m[2], JsConfigText::of($config)->ownMatches(self::OUT_DIR, $path));

        $this->assertSame($expected, $values);
    }

    public function test_comments_are_blanked_and_strings_kept(): void
    {
        $code = JsConfigText::withoutComments("a = 'x // y'; // gone\n/* gone */ b = \"https://z\";");

        $this->assertStringContainsString("'x // y'", $code);
        $this->assertStringContainsString('"https://z"', $code);
        $this->assertStringNotContainsString('gone', $code);
        $this->assertSame(2, substr_count($code, "\n") + 1);
    }
}
