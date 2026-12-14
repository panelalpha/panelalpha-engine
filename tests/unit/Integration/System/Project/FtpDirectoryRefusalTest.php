<?php

namespace Tests\Integration\System\Project;

use App\Models\User;
use App\System;
use App\System\Project\Ftp;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** A refused FTP directory is a validation error on `directory`, as a client sent it. */
class FtpDirectoryRefusalTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->home = sys_get_temp_dir() . '/pa-ftp-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/site', 0777, true);
        mkdir($this->home . '/.panelalpha/state', 0777, true);
        symlink('/etc', $this->home . '/escape');
        symlink('.panelalpha', $this->home . '/engine-state');
    }

    protected function tearDown(): void
    {
        unlink($this->home . '/escape');
        unlink($this->home . '/engine-state');
        rmdir($this->home . '/.panelalpha/state');
        rmdir($this->home . '/.panelalpha');
        rmdir($this->home . '/site');
        rmdir($this->home);
        parent::tearDown();
    }

    public function test_a_link_out_of_the_home_is_refused_under_directory(): void
    {
        $this->routeCreatingInto('escape');

        $response = $this->postJson('/api/test-ftp-directory');

        $response->assertStatus(422);
        $response->assertJsonPath('errors.directory.0', 'The directory must be an existing directory inside the project home.');
        $response->assertJsonPath('problems.0.field', 'directory');
        $response->assertJsonPath('problems.0.code', 'directory_invalid');
    }

    public function test_a_missing_directory_is_refused_under_directory(): void
    {
        $this->routeCreatingInto('nowhere');

        $this->postJson('/api/test-ftp-directory')
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'directory');
    }

    /** The engine's own folder holds the project's secrets; a document root and a git checkout refuse it too. */
    public function test_the_engines_own_folder_is_refused_under_directory(): void
    {
        foreach (['.panelalpha', '.panelalpha/state', 'engine-state'] as $directory) {
            $this->routeCreatingInto($directory);

            $this->postJson('/api/test-ftp-directory')
                ->assertStatus(422)
                ->assertJsonPath('errors.directory.0', "The .panelalpha folder is the engine's own and cannot be an FTP account's directory.")
                ->assertJsonPath('problems.0.field', 'directory');
        }
    }

    private function routeCreatingInto(string $directory): void
    {
        $ftp = new Ftp($this->system()->project(User::make(['username' => 'alice', 'details' => ['UID' => 1001, 'GID' => 1001]])));
        Route::post('/api/test-ftp-directory', static function () use ($ftp, $directory): void {
            $ftp->create('ftp1@alice.example.test', 'secret-password', '/' . $directory);
        });
    }

    private function system(): System
    {
        return new class ($this->home) extends System {
            public function __construct(private string $home)
            {
            }

            public function projectHomeDirPath(string $username): string
            {
                return $this->home;
            }
        };
    }
}
