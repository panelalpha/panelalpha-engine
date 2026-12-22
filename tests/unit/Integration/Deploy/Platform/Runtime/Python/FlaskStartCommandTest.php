<?php

namespace Tests\Integration\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * A root Flask app with no declared WSGI server was run as `python app.py`: `app.run()` binds Flask's development default, loopback
 * (on 5000 or the port it names), so the published port answered nothing
 * (github.com/BesianSherifaj-AI/PromptCraft). Flask's own CLI serves the same object on the published
 * address and port, taken only where the `__main__` block runs nothing but the app, so no setup the script does is skipped,
 * and only where the script itself could not be reached.
 */
class FlaskStartCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-pyflask-'.bin2hex(random_bytes(6));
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

    private function start(string $file, string $contents, string $requirements = "Flask==3.0.0\nPillow\n"): string
    {
        file_put_contents($this->dir.'/'.$file, $contents);

        return PythonRuntime::startCommand($this->dir, [$requirements]);
    }

    private static function flaskRun(string $target): string
    {
        return 'env FLASK_APP='.$target.' .venv/bin/python -m flask run --host '.TestNetwork::ANY.' --port 8000';
    }

    /** PromptCraft's shape: the main block only starts the development server, on a port of its own. */
    public function test_app_run_on_its_own_port_is_served_by_the_flask_cli(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n\n"
            ."if __name__ == '__main__':\n    app.run(debug=True, port=5000)\n");

        $this->assertSame(self::flaskRun('app:app'), $command);
    }

    public function test_a_call_over_several_lines_with_comments_counts_as_only_the_run(): void
    {
        $command = $this->start('main.py', "import flask\napplication = flask.Flask(__name__)\n\n"
            ."if __name__ == \"__main__\":\n    # local only\n    application.run(\n        debug=True,\n"
            ."        port=int('5000'),\n    )\n\n@application.route('/')\ndef index():\n    return 'ok'\n");

        $this->assertSame(self::flaskRun('main:application'), $command);
    }

    /** Written for `flask run`: run as a script it imports and exits, and the account restart-loops. */
    public function test_a_module_with_no_main_block_is_served_by_the_flask_cli(): void
    {
        $this->assertSame(self::flaskRun('app:app'), $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n"));
    }

    /** Setup before the run would be skipped by the CLI, so the script is run as it is. */
    public function test_a_main_block_doing_more_than_the_run_is_left_alone(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n\n"
            ."if __name__ == '__main__':\n    init_db()\n    app.run()\n");

        $this->assertSame('.venv/bin/python app.py', $command);
    }

    public function test_a_statement_after_the_run_is_left_alone(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n\n"
            ."if __name__ == '__main__':\n    app.run(port=5000)\n    print('bye')\n");

        $this->assertSame('.venv/bin/python app.py', $command);
    }

    /** Flask-SocketIO serves through its own runner, which `flask run` is not. */
    public function test_another_runner_is_left_alone(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\nsocketio = SocketIO(app)\n\n"
            ."if __name__ == '__main__':\n    socketio.run(app)\n", "flask\nflask-socketio\n");

        $this->assertSame('.venv/bin/python app.py', $command);
    }

    /** Without Flask declared there is no `flask` module to run. */
    public function test_flask_not_declared_is_left_alone(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n", "flask-cors\n");

        $this->assertSame('.venv/bin/python app.py', $command);
    }

    /** Not a Flask application object: FastAPI and friends keep their own start. */
    public function test_a_non_flask_app_object_is_left_alone(): void
    {
        $command = $this->start('app.py', "from fastapi import FastAPI\napp = FastAPI()\n", "flask\nfastapi\n");

        $this->assertSame('.venv/bin/python app.py', $command);
    }

    /** A declared server still wins: gunicorn is the production answer when the project ships it. */
    public function test_a_declared_server_still_wins(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n", "flask\ngunicorn\n");

        $this->assertStringContainsString('gunicorn --bind '.TestNetwork::ANY.':8000', $command);
    }

    /** @return array<string, array{string}> */
    public static function reachableRuns(): array
    {
        $any = "'".TestNetwork::ANY."'";

        return [
            'published port' => ["app.run(host={$any}, port=8000)"],
            'port from the environment' => ["app.run(host={$any}, port=int(os.environ.get('PORT', 5000)))"],
            'port and debug, positional host' => ["app.run({$any}, 5000, True)"],
            'the default port, which the engine follows' => ["app.run(host={$any})"],
            'another web port, which the engine follows' => ["app.run(debug=True, host={$any}, port=5000)"],
            'every IPv6 address' => ["app.run(host='::', port=8000)"],
            'TLS of its own' => ["app.run(host={$any}, port=8000, ssl_context=('cert.pem', 'key.pem'))"],
            'HOST, which the container sets' => ["app.run(host=os.getenv('HOST', '".TestNetwork::LOOPBACK."'))"],
            'a host that cannot be read' => ['app.run(host=settings.host, port=settings.port)'],
            'unpacked options' => ['app.run(**options)'],
        ];
    }

    #[DataProvider('reachableRuns')]
    public function test_a_script_that_may_already_be_reachable_is_run_as_it_is(string $run): void
    {
        $command = $this->start('app.py', "import os\nfrom flask import Flask\napp = Flask(__name__)\n\n"
            ."if __name__ == '__main__':\n    {$run}\n");

        $this->assertSame('.venv/bin/python app.py', $command);
    }

    /** @return array<string, array{string}> */
    public static function unreachableRuns(): array
    {
        $loopback = "'".TestNetwork::LOOPBACK."'";

        return [
            'the default host' => ['app.run()'],
            'the default host, port from the environment' => ["app.run(port=int(os.environ.get('PORT', 5000)))"],
            'a loopback address' => ["app.run(host={$loopback}, port=8000)"],
            'a positional loopback address' => ["app.run({$loopback}, 8000)"],
            'localhost' => ['app.run(host="localhost")'],
            'no host' => ['app.run(host=None)'],
            'a loopback default of another variable' => ["app.run(host=os.environ.get('FLASK_HOST', {$loopback}))"],
            'TLS on loopback' => ["app.run(ssl_context='adhoc')"],
            'a port the engine does not forward to' => ["app.run(host='".TestNetwork::ANY."', port=50000)"],
        ];
    }

    #[DataProvider('unreachableRuns')]
    public function test_a_script_nothing_could_reach_is_served_by_the_flask_cli(string $run): void
    {
        $command = $this->start('app.py', "import os\nfrom flask import Flask\napp = Flask(__name__)\n\n"
            ."if __name__ == '__main__':\n    {$run}\n");

        $this->assertSame(self::flaskRun('app:app'), $command);
    }

    public function test_a_host_held_in_a_constant_is_read(): void
    {
        $script = "from flask import Flask\nHOST = '%s'\napp = Flask(__name__)\n\n"
            ."if __name__ == '__main__':\n    app.run(host=HOST, port=5000)\n";

        $this->assertSame('.venv/bin/python app.py', $this->start('app.py', sprintf($script, TestNetwork::ANY)));
        $this->assertSame(self::flaskRun('app:app'), $this->start('app.py', sprintf($script, TestNetwork::LOOPBACK)));
    }

    public function test_a_run_outside_a_main_block_is_judged_the_same_way(): void
    {
        $script = "from flask import Flask\napp = Flask(__name__)\n\napp.run(%s)\n";

        $this->assertSame(
            '.venv/bin/python app.py',
            $this->start('app.py', sprintf($script, "host='".TestNetwork::ANY."', port=8000"))
        );
        $this->assertSame(self::flaskRun('app:app'), $this->start('app.py', sprintf($script, 'debug=True')));
    }

    public function test_a_main_check_written_another_way_is_left_alone(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n\n"
            ."if '__main__' == __name__:\n    init_db()\n    app.run()\n");

        $this->assertSame('.venv/bin/python app.py', $command);
    }

    /** @return array<string, array{string}> */
    public static function unreadableRuns(): array
    {
        $deep = str_repeat('(', 200000).'8000'.str_repeat(')', 200000);
        $run = "app.run(port={$deep}, host='".TestNetwork::ANY."')\n";

        return [
            'in a main block' => ["if __name__ == '__main__':\n    ".$run],
            'with no main block' => [$run],
            'never closed' => ["app.run(host='".TestNetwork::ANY."'\n"],
        ];
    }

    /** A call the matcher gives up on says nothing about its host, so the script is run as it is. */
    #[DataProvider('unreadableRuns')]
    public function test_a_run_that_cannot_be_read_is_left_alone(string $run): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n\n".$run);

        $this->assertSame('.venv/bin/python app.py', $command);
    }

    public function test_a_large_script_is_still_judged_by_its_run(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n"
            .str_repeat("ROW = ('a', [1, 2, {'b': 3}])\n", 50000)."app.run(host='".TestNetwork::ANY."')\n");

        $this->assertSame('.venv/bin/python app.py', $command);
    }
}
