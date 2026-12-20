<?php

namespace Tests\Integration\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * A Chainlit app, started by `chainlit run <script>`.
 *
 * tarun7r/deep-research-agent ran as `python app.py`, whose `__main__` block calls `run_chainlit(__file__)`: Chainlit then
 * served on its default loopback address, and the deploy ended partial with `loopback-only`. A Chainlit `app.py` without such
 * a block (sankalp-nagaonkar/dialectic) imports its handlers and exits.
 */
class ChainlitStartCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-pychainlit-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0o755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function write(string $name, string $contents): void
    {
        file_put_contents($this->dir.'/'.$name, $contents);
    }

    private function start(string $requirements): string
    {
        $this->write('requirements.txt', $requirements);

        return PythonRuntime::startCommand($this->dir, [$requirements]);
    }

    private function chainlit(string $script): string
    {
        return '.venv/bin/chainlit run '.$script.' --host '.TestNetwork::ANY.' --port 8000 --headless';
    }

    public function test_an_app_py_calling_run_chainlit_is_run_by_chainlit(): void
    {
        $this->write('app.py', "import chainlit as cl\n\n@cl.on_message\nasync def main(message):\n    pass\n\n"
            ."if __name__ == \"__main__\":\n    from chainlit.cli import run_chainlit\n    run_chainlit(__file__)\n");
        $this->write('main.py', "import asyncio\n\nif __name__ == \"__main__\":\n    asyncio.run(None)\n");

        $this->assertSame($this->chainlit('app.py'), $this->start("chainlit>=1.0.0\naiohttp\n"));
    }

    public function test_a_chainlit_script_without_a_main_block_is_run_by_chainlit(): void
    {
        $this->write('app.py', "from chainlit import on_message\n");

        $this->assertSame($this->chainlit('app.py'), $this->start("chainlit\n"));
    }

    public function test_the_one_root_script_importing_chainlit_is_found_under_any_name(): void
    {
        $this->write('chat.py', "import chainlit as cl\n");
        $this->write('config.py', "KEY = 1\n");

        $this->assertSame($this->chainlit('chat.py'), $this->start("chainlit\n"));
    }

    public function test_two_chainlit_scripts_are_not_guessed_between(): void
    {
        $this->write('app.py', "import chainlit as cl\n");
        $this->write('ui.py', "import chainlit as cl\n");

        $this->assertSame('.venv/bin/python app.py', $this->start("chainlit\n"));
    }

    public function test_a_script_importing_chainlit_without_it_declared_is_left_alone(): void
    {
        $this->write('app.py', "import chainlit as cl\n");

        $this->assertSame('.venv/bin/python app.py', $this->start("pandas\n"));
    }

    public function test_a_declared_server_with_a_root_application_still_comes_first(): void
    {
        $this->write('app.py', "from fastapi import FastAPI\nfrom chainlit.utils import mount_chainlit\n\napp = FastAPI()\n");
        $this->write('chat.py', "import chainlit as cl\n");

        $this->assertSame(
            '.venv/bin/uvicorn app:app --host '.TestNetwork::ANY.' --port 8000',
            $this->start("fastapi\nuvicorn\nchainlit\n")
        );
    }

    public function test_streamlit_still_wins_when_both_are_declared(): void
    {
        $this->write('streamlit_app.py', "import streamlit as st\n");
        $this->write('chat.py', "import chainlit as cl\n");

        $this->assertStringStartsWith('.venv/bin/streamlit run streamlit_app.py', $this->start("streamlit\nchainlit\n"));
    }
}
