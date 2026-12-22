<?php

namespace Tests\Integration\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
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
        foreach ([...glob($this->dir.'/*/*') ?: [], ...glob($this->dir.'/*') ?: []] as $path) {
            is_dir($path) ? rmdir($path) : unlink($path);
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

    /** @return array<string, array{string}> */
    public static function embeddingScripts(): array
    {
        return [
            'mount_chainlit' => ["from chainlit.utils import mount_chainlit\nfrom web import app\n\n"
                ."mount_chainlit(app=app, target='chat/ui.py', path='/chat')\n"],
            'FastAPI in the script' => ["import chainlit as cl\nfrom fastapi import FastAPI\n\napi = FastAPI()\n"],
            'uvicorn in the script' => ["import chainlit as cl\nimport uvicorn\n\n"
                ."if __name__ == '__main__':\n    uvicorn.run('web:app', host='".TestNetwork::ANY."', port=8000)\n"],
        ];
    }

    #[DataProvider('embeddingScripts')]
    public function test_an_application_embedding_chainlit_keeps_its_own_start(string $script): void
    {
        $this->write('main.py', $script);

        $this->assertSame('.venv/bin/python main.py', $this->start("fastapi\nchainlit\n"));
    }

    public function test_the_mounted_chainlit_script_is_not_started_in_place_of_the_application(): void
    {
        $this->write('main.py', "from fastapi import FastAPI\nfrom chainlit.utils import mount_chainlit\n\napp = FastAPI()\n"
            ."mount_chainlit(app=app, target='chat.py', path='/chat')\n");
        $this->write('chat.py', "import chainlit as cl\n");

        $this->assertSame('.venv/bin/python main.py', $this->start("fastapi\nchainlit\n"));
    }

    public function test_a_commented_out_mount_does_not_count(): void
    {
        $this->write('app.py', "import chainlit as cl\n# mount_chainlit(app, target='app.py', path='/')\n");

        $this->assertSame($this->chainlit('app.py'), $this->start("chainlit\n"));
    }

    /** @return array<string, array{string}> */
    public static function webEntryPoints(): array
    {
        return [
            'FastAPI with uvicorn' => ["import uvicorn\nfrom fastapi import FastAPI\n\napi = FastAPI()\n\n"
                ."if __name__ == '__main__':\n    uvicorn.run(api, host='".TestNetwork::ANY."', port=8000)\n"],
            'uvicorn over a nested application that may mount Chainlit' => ["from uvicorn import Config, Server\n\n"
                ."Server(Config('backend.web:app')).run()\n"],
            'an imported FastAPI application' => ["from fastapi.testclient import TestClient\nfrom backend.web import app\n"],
            'Flask on every address' => ["from flask import Flask\n\napp = Flask(__name__)\n"
                ."app.run(host='".TestNetwork::ANY."')\n"],
            'a plain HTTP server' => ["from http.server import ThreadingHTTPServer\n\n"
                ."ThreadingHTTPServer(('', 8000), None).serve_forever()\n"],
        ];
    }

    #[DataProvider('webEntryPoints')]
    public function test_a_web_application_beside_a_chainlit_script_keeps_its_own_start(string $main): void
    {
        $this->write('main.py', $main);
        $this->write('chat.py', "import chainlit as cl\n");

        $this->assertSame('.venv/bin/python main.py', $this->start("fastapi\nflask\nchainlit\n"));
    }

    public function test_a_flask_application_on_loopback_beside_a_chainlit_script_is_served_by_flask(): void
    {
        $this->write('app.py', "from flask import Flask\napp = Flask(__name__)\n\nif __name__ == '__main__':\n    app.run()\n");
        $this->write('chat.py', "import chainlit as cl\n");

        $this->assertStringStartsWith('env FLASK_APP=app:app ', $this->start("flask\nchainlit\n"));
    }

    public function test_any_root_script_naming_the_mount_keeps_the_start(): void
    {
        $this->write('main.py', "import web\n\nweb.start()\n");
        $this->write('web.py', "from ui import mount_chainlit\n");
        $this->write('chat.py', "import chainlit as cl\n");

        $this->assertSame('.venv/bin/python main.py', $this->start("chainlit\n"));
    }

    public function test_an_application_below_the_root_under_a_declared_server_keeps_its_start(): void
    {
        mkdir($this->dir.'/backend');
        $this->write('backend/main.py', "from fastapi import FastAPI\nfrom chainlit.utils import mount_chainlit\n\n"
            ."app = FastAPI()\nmount_chainlit(app=app, target='chat.py', path='/chat')\n");
        $this->write('chat.py', "import chainlit as cl\n");

        $this->assertStringStartsWith('.venv/bin/uvicorn ', $this->start("fastapi\nuvicorn\nchainlit\n"));
    }

    public function test_an_entry_point_that_serves_nothing_leaves_the_chainlit_script_to_chainlit(): void
    {
        $this->write('main.py', "import asyncio\n\nif __name__ == '__main__':\n    asyncio.run(None)\n");
        $this->write('chat.py', "import chainlit as cl\n");

        $this->assertSame($this->chainlit('chat.py'), $this->start("chainlit\n"));
    }

    /** @return array<string, array{string}> */
    public static function frameworkEntryPoints(): array
    {
        return [
            'Gradio' => ["import gradio as gr\n\ndemo = gr.Blocks()\n\nif __name__ == '__main__':\n    demo.launch(server_name='".TestNetwork::ANY."', server_port=8000)\n"],
            'Gradio among other imports' => ["import os, gradio as gr\n\ngr.Blocks().launch()\n"],
            'NiceGUI' => ["from nicegui import ui\n\nui.label('x')\nui.run(host='".TestNetwork::ANY."', port=8000)\n"],
            'Dash' => ["import dash\n\nweb = dash.Dash(__name__)\nweb.run_server(host='".TestNetwork::ANY."', port=8000)\n"],
            'tornado' => ["import tornado.web\n\ntornado.web.Application([]).listen(8000)\n"],
            'aiohttp server' => ["from aiohttp import ClientSession, web\n\nweb.Application()\n"],
            'a server started as a command' => ["import subprocess\n\nsubprocess.run(['uvicorn', 'backend.web:api', '--port', '8000'])\n"],
        ];
    }

    #[DataProvider('frameworkEntryPoints')]
    public function test_a_web_framework_entry_point_beside_a_chainlit_script_keeps_its_own_start(string $app): void
    {
        $this->write('app.py', $app);
        $this->write('chat.py', "import chainlit as cl\n");

        $this->assertSame('.venv/bin/python app.py', $this->start("gradio\nnicegui\ndash\ntornado\nchainlit\n"));
    }

    /** @return array<string, array{string, string, string}> */
    public static function importedServers(): array
    {
        $server = "import gradio as gr\n\ndef start():\n    gr.Blocks().launch()\n";

        return [
            'a module below the root' => ["from src.api import start\n\nstart()\n", 'src/api.py', $server],
            'a package' => ["import web\n\nweb.start()\n", 'web/__init__.py', $server],
            'a module named in parentheses' => ["from web import (\n    config,  # settings\n    server,\n)\n\nserver.start()\n", 'web/server.py', $server],
            'a module under src' => ["from api import start\n\nstart()\n", 'src/api.py', $server],
        ];
    }

    #[DataProvider('importedServers')]
    public function test_an_entry_point_importing_the_module_that_serves_keeps_its_own_start(string $main, string $file, string $module): void
    {
        $this->write('main.py', $main);
        $this->write('chat.py', "import chainlit as cl\n");
        mkdir($this->dir.'/'.dirname($file));
        $this->write($file, $module);

        $this->assertSame('.venv/bin/python main.py', $this->start("gradio\nchainlit\n"));
    }

    public function test_the_modules_an_entry_point_imports_are_followed_through_relative_imports(): void
    {
        $this->write('main.py', "from web.cli import main\n\nmain()\n");
        $this->write('chat.py', "import chainlit as cl\n");
        mkdir($this->dir.'/web');
        $this->write('web/cli.py', "from . import server\n\ndef main():\n    server.start()\n");
        $this->write('web/server.py', "from nicegui import ui\n\ndef start():\n    ui.run()\n");

        $this->assertSame('.venv/bin/python main.py', $this->start("nicegui\nchainlit\n"));
    }

    /** A command-line entry point sharing its modules with the chat, as deep-research-agent's does. */
    public function test_a_command_line_entry_point_and_its_modules_leave_the_chainlit_script_to_chainlit(): void
    {
        $this->write('main.py', "import asyncio\nimport aiohttp\nfrom src.graph import run\nfrom src import settings\n\n"
            ."if __name__ == '__main__':\n    asyncio.run(run(input('Topic: ')))\n");
        $this->write('chat.py', "import chainlit as cl\nfrom src.graph import run\n");
        mkdir($this->dir.'/src');
        $this->write('src/graph.py', "from .settings import KEY\nfrom .graph import run as again\n\nasync def run(topic):\n    return topic\n");
        $this->write('src/settings.py', "KEY = 1\n");

        $this->assertSame($this->chainlit('chat.py'), $this->start("chainlit\naiohttp\n"));
    }
}
