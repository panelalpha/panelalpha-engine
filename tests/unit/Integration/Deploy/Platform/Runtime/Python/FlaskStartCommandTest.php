<?php

namespace Tests\Integration\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * A root Flask app with no declared WSGI server was run as `python app.py`: `app.run()` binds Flask's development default, loopback
 * (on 5000 or the port it names), so the published port answered nothing (#3798, Monitoring problem group
 * 74ae32406c647cbb, github.com/BesianSherifaj-AI/PromptCraft). Flask's own CLI serves the same object on the published
 * address and port, taken only where the `__main__` block runs nothing but the app, so no setup the script does is skipped.
 */
class FlaskStartCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/pa-pyflask-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function start(string $file, string $contents, string $requirements = "Flask==3.0.0\nPillow\n"): string
    {
        file_put_contents($this->dir . '/' . $file, $contents);

        return PythonRuntime::startCommand($this->dir, [$requirements]);
    }

    private static function flaskRun(string $target): string
    {
        return 'env FLASK_APP=' . $target . ' .venv/bin/python -m flask run --host ' . TestNetwork::ANY . ' --port 8000';
    }

    /** PromptCraft's shape: the main block only starts the development server, on a port of its own. */
    public function test_app_run_on_its_own_port_is_served_by_the_flask_cli(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n\n"
            . "if __name__ == '__main__':\n    app.run(debug=True, port=5000)\n");

        $this->assertSame(self::flaskRun('app:app'), $command);
    }

    public function test_a_call_over_several_lines_with_comments_counts_as_only_the_run(): void
    {
        $command = $this->start('main.py', "import flask\napplication = flask.Flask(__name__)\n\n"
            . "if __name__ == \"__main__\":\n    # local only\n    application.run(\n        debug=True,\n"
            . "        port=int('5000'),\n    )\n\n@application.route('/')\ndef index():\n    return 'ok'\n");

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
            . "if __name__ == '__main__':\n    init_db()\n    app.run()\n");

        $this->assertSame('.venv/bin/python app.py', $command);
    }

    public function test_a_statement_after_the_run_is_left_alone(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\n\n"
            . "if __name__ == '__main__':\n    app.run(port=5000)\n    print('bye')\n");

        $this->assertSame('.venv/bin/python app.py', $command);
    }

    /** Flask-SocketIO serves through its own runner, which `flask run` is not. */
    public function test_another_runner_is_left_alone(): void
    {
        $command = $this->start('app.py', "from flask import Flask\napp = Flask(__name__)\nsocketio = SocketIO(app)\n\n"
            . "if __name__ == '__main__':\n    socketio.run(app)\n", "flask\nflask-socketio\n");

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

        $this->assertStringContainsString('gunicorn --bind ' . TestNetwork::ANY . ':8000', $command);
    }
}
