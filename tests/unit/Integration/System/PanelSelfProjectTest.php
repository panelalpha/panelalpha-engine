<?php

namespace Tests\Integration\System;

use App\System;
use App\System\Filesystem;
use App\System\PanelSelfProject;
use PHPUnit\Framework\TestCase;

/**
 * Which system project is the engine-hosted panel, and the image its compose runs.
 */
class PanelSelfProjectTest extends TestCase
{
    private function panels(array $composes, array $system, array $markedSystem = []): PanelSelfProject
    {
        $fs = new class ($composes) extends Filesystem {
            /** @param array<string, string> $files */
            public function __construct(private array $files)
            {
            }

            public function cat(string $path): ?string
            {
                return $this->files[$path] ?? null;
            }
        };
        $host = new class ($fs) extends System {
            public function __construct(private Filesystem $fs)
            {
            }

            public function filesystem(): Filesystem
            {
                return $this->fs;
            }

            public function projectHomeDirPath(string $username): string
            {
                return "/home/{$username}";
            }
        };

        return new class ($host, $system, $markedSystem) extends PanelSelfProject {
            /**
             * @param list<string> $system
             * @param list<string> $markedSystem
             */
            public function __construct(System $host, private array $system, private array $markedSystem)
            {
                parent::__construct($host);
            }

            protected function systemProjects(): array
            {
                return $this->system;
            }

            protected function isSystem(string $username): bool
            {
                return in_array($username, $this->markedSystem, true);
            }
        };
    }

    private static function compose(string $image): string
    {
        return "services:\n  panel:\n    image: {$image}\n    restart: unless-stopped\nvolumes:\n  paneldata:\n";
    }

    public function test_the_image_is_the_panel_services(): void
    {
        $panels = $this->panels(['/home/panel/project/docker-compose.yml' => self::compose('ghcr.io/panelalpha/single-server-pro:v2.1.0')], []);

        $this->assertSame('ghcr.io/panelalpha/single-server-pro:v2.1.0', $panels->image('panel'));
        $this->assertNull($panels->image('other'));
    }

    public function test_a_compose_by_another_name_or_one_service_of_another_name_is_read(): void
    {
        $panels = $this->panels([
            '/home/a/project/compose.yaml' => self::compose('ghcr.io/panelalpha/panel:v2.1.0'),
            '/home/b/project/docker-compose.yml' => "services:\n  web:\n    image: ghcr.io/panelalpha/single-server-pro:v1\n",
            '/home/c/project/docker-compose.yml' => "services:\n  web:\n    image: a:1\n  db:\n    image: b:1\n",
            '/home/d/project/docker-compose.yml' => "services: [\n",
        ], []);

        $this->assertSame('ghcr.io/panelalpha/panel:v2.1.0', $panels->image('a'));
        $this->assertSame('ghcr.io/panelalpha/single-server-pro:v1', $panels->image('b'));
        $this->assertNull($panels->image('c'));
        $this->assertNull($panels->image('d'));
    }

    public function test_the_one_system_project_running_a_panel_image_is_the_panel(): void
    {
        $panels = $this->panels([
            '/home/panel/project/docker-compose.yml' => self::compose('ghcr.io/panelalpha/single-server-community:v2.1.0'),
            '/home/tools/project/docker-compose.yml' => self::compose('ghcr.io/acme/tools:1'),
        ], ['tools', 'panel']);

        $this->assertSame('panel', $panels->find(null));
        $this->assertSame('panel', $panels->find('shop'));
    }

    public function test_two_panels_name_none_unless_the_caller_is_one(): void
    {
        $composes = [
            '/home/panel/project/docker-compose.yml' => self::compose('ghcr.io/panelalpha/single-server-community:v2.1.0'),
            '/home/panel2/project/docker-compose.yml' => self::compose('ghcr.io/panelalpha/single-server-pro:v2.1.0'),
        ];

        $this->assertNull($this->panels($composes, ['panel', 'panel2'])->find(null));
        $this->assertSame('panel2', $this->panels($composes, ['panel', 'panel2'], ['panel2'])->find('panel2'));
    }

    public function test_a_project_that_is_not_a_system_one_is_never_the_panel(): void
    {
        $panels = $this->panels(['/home/shop/project/docker-compose.yml' => self::compose('ghcr.io/panelalpha/single-server-pro:v2.1.0')], []);

        $this->assertNull($panels->find('shop'));
        $this->assertNull($panels->find(null));
    }
}
