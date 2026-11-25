<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeFileInspector;
use PHPUnit\Framework\TestCase;

/**
 * An image-only service that runs the project's own dev server on the checkout it mounts is a laptop's live preview:
 * astro-paper's compose.yaml ran `pnpm run dev` in `ghcr.io/pnpm/pnpm`, and the deployed site answered 403
 * "Blocked request" from Vite's host check while the repository's production Dockerfile went unused.
 */
class ComposeDevServerTest extends TestCase
{
    private const ASTRO_PAPER = <<<'YAML'
services:
  app:
    image: ghcr.io/pnpm/pnpm:11.3.0
    ports:
      - 4321:4321
    working_dir: /app
    command: >
      bash -c "
      pnpm runtime set node 24 -g
      && pnpm install --frozen-lockfile
      && pnpm prune
      && pnpm run dev"
    volumes:
      - ./:/app
      - /app/node_modules
YAML;

    public function test_a_dev_server_on_the_mounted_checkout_is_a_workstation_compose(): void
    {
        $this->assertSame(
            'service `app` runs `pnpm run dev` on the project root it mounts',
            ComposeFileInspector::localDevComposeReasonYaml(self::ASTRO_PAPER)
        );
        $this->assertTrue(ComposeFileInspector::isLocalDevComposeYaml(self::ASTRO_PAPER));
    }

    public function test_a_framework_dev_command_in_list_form_counts(): void
    {
        $yaml = "services:\n  web:\n    image: node:22\n    command: [npx, astro, dev, --host]\n    volumes: ['.:/srv']\n";

        $this->assertSame(
            'service `web` runs `astro dev` on the project root it mounts',
            ComposeFileInspector::localDevComposeReasonYaml($yaml)
        );
    }

    public function test_a_dev_server_without_the_checkout_mounted_is_not_a_workstation_compose(): void
    {
        $yaml = "services:\n  app:\n    image: acme/site:1\n    command: npm run dev\n    volumes: ['data:/data']\n";

        $this->assertNull(ComposeFileInspector::localDevComposeReasonYaml($yaml));
    }

    public function test_an_image_serving_the_mounted_checkout_is_still_a_deployment(): void
    {
        $yaml = "services:\n  web:\n    image: php:8.3-apache\n    volumes: ['./:/var/www/html']\n"
            ."  worker:\n    image: node:22\n    command: npm run start\n    volumes: ['./:/app']\n";

        $this->assertNull(ComposeFileInspector::localDevComposeReasonYaml($yaml));
    }

    public function test_a_script_merely_named_like_dev_is_not_a_dev_server(): void
    {
        $yaml = "services:\n  app:\n    image: node:22\n    command: npm run devops-report\n    volumes: ['./:/app']\n";

        $this->assertNull(ComposeFileInspector::localDevComposeReasonYaml($yaml));
    }
}
