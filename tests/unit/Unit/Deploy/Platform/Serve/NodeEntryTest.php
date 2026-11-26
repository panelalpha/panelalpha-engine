<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\NodeEntry;
use PHPUnit\Framework\TestCase;

/** The file a start command runs with node, read through the scripts it calls; anything unclear names none. */
class NodeEntryTest extends TestCase
{
    private const SCRIPTS = [
        'start' => 'cross-env NODE_ENV=production node --enable-source-maps dist/main',
        'start:prod' => 'npm run start',
        'serve' => 'nest start',
        'loop' => 'npm run loop',
    ];

    public function test_a_script_chain_is_followed_to_the_file_node_runs(): void
    {
        $this->assertSame('dist/main', $this->file('npm start'));
        $this->assertSame('dist/main', $this->file('yarn start:prod'));
        $this->assertSame('dist/main', $this->file('pnpm run start'));
    }

    public function test_options_and_their_values_are_skipped(): void
    {
        $this->assertSame('dist/main.js', $this->file('node -r dotenv/config --max-old-space-size=2048 ./dist/main.js'));
        $this->assertSame('server.mjs', $this->file('exec node --import tsx server.mjs'));
    }

    public function test_a_command_naming_no_file_it_can_read_names_none(): void
    {
        $this->assertNull($this->file('npm run serve'));
        $this->assertNull($this->file('node -e "require(1)"'));
        $this->assertNull($this->file('node "$(ls index.js server.js | head -n1)"'));
        $this->assertNull($this->file('node .'));
        $this->assertNull($this->file('npx ts-node src/main.ts'));
        $this->assertNull($this->file('npm run missing'));
        $this->assertNull($this->file('npm run loop'));
    }

    public function test_node_resolves_a_name_without_an_extension_as_it_would(): void
    {
        $this->assertSame(['dist/main', 'dist/main.js', 'dist/main.mjs', 'dist/main.cjs', 'dist/main/index.js'], NodeEntry::candidates('dist/main'));
        $this->assertSame(['server.ts'], NodeEntry::candidates('server.ts'));
    }

    private function file(string $command): ?string
    {
        return NodeEntry::fileRunBy($command, static fn (string $name): string => self::SCRIPTS[$name] ?? '');
    }
}
