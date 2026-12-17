<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeImageRefs;
use PHPUnit\Framework\TestCase;

/**
 * oioioi (`sio2project/oioioi:$OIOIOI_VERSION`), remix (`remixproject/remix-ide:$TAG`) and breeze
 * (`ghcr.io/…/binaries@sha256:replace-with-signed-release-digest`) reached `compose up`, which answered
 * "invalid reference format" and named neither the service nor the variable.
 */
class ComposeImageRefsTest extends TestCase
{
    public function test_a_tag_from_an_unset_variable_is_named_with_the_variable(): void
    {
        $yaml = <<<'YAML'
        services:
          web:
            image: remixproject/remix-ide:$TAG
        YAML;

        $unusable = ComposeImageRefs::unusable($yaml, []);

        $this->assertCount(1, $unusable);
        $this->assertSame('web', $unusable[0]['service']);
        $this->assertSame('remixproject/remix-ide:', $unusable[0]['resolved']);
        $this->assertSame(
            "its tag is empty because TAG is not set in the project's environment",
            $unusable[0]['reason']
        );
    }

    public function test_a_tag_from_an_empty_variable_is_the_same(): void
    {
        $yaml = "services:\n  web:\n    image: sio2project/oioioi:\${OIOIOI_VERSION}\n";

        $unusable = ComposeImageRefs::unusable($yaml, ['OIOIOI_VERSION' => ['', null]]);

        $this->assertSame('sio2project/oioioi:', $unusable[0]['resolved']);
        $this->assertStringContainsString('OIOIOI_VERSION', $unusable[0]['reason']);
    }

    /** ethlance: `${DOCKER_REGISTRY}/ethlance-server:latest` with the registry unset. */
    public function test_an_empty_registry_is_named_with_the_variable(): void
    {
        $yaml = "services:\n  server:\n    image: \${DOCKER_REGISTRY}/ethlance-server:latest\n";

        $unusable = ComposeImageRefs::unusable($yaml, []);

        $this->assertSame('/ethlance-server:latest', $unusable[0]['resolved']);
        $this->assertSame(
            'a part of its name before a "/" is empty because DOCKER_REGISTRY is not set in the project\'s environment',
            $unusable[0]['reason']
        );
    }

    public function test_a_digest_placeholder_is_not_a_digest(): void
    {
        $yaml = "services:\n  binaries:\n"
            ."    image: ghcr.io/lanternops/breeze/binaries@sha256:replace-with-signed-release-digest\n";

        $unusable = ComposeImageRefs::unusable($yaml, []);

        $this->assertCount(1, $unusable);
        $this->assertSame(
            'its digest is "sha256:replace-with-signed-release-digest", which is not a sha256 digest of 64 hex characters',
            $unusable[0]['reason']
        );
    }

    public function test_an_image_that_resolves_is_left_alone(): void
    {
        $yaml = <<<'YAML'
        services:
          wordpress:
            image: wordpress:${WORDPRESS_VERSION:-latest}
          db:
            image: mariadb
          built:
            build: ./app
        YAML;

        $this->assertSame([], ComposeImageRefs::unusable($yaml, []));
        $this->assertSame([], ComposeImageRefs::unusable($yaml, ['WORDPRESS_VERSION' => '6.7']));
    }

    public function test_a_required_variable_compose_itself_refuses_is_left_to_compose(): void
    {
        $yaml = "services:\n  api:\n    image: \${API_IMAGE:?Set API_IMAGE to a digest-pinned image ref}\n";

        $this->assertSame([], ComposeImageRefs::unusable($yaml, []));
    }

    public function test_two_possible_values_are_not_judged(): void
    {
        $yaml = "services:\n  api:\n    image: ghcr.io/an/app:\${TAG}\n";

        $this->assertSame([], ComposeImageRefs::unusable($yaml, ['TAG' => ['1.0', '']]));
    }

    public function test_a_service_behind_an_inactive_profile_never_starts(): void
    {
        $yaml = <<<'YAML'
        services:
          web:
            image: nginx:1-alpine
          tools:
            image: an/app:$TAG
            profiles: [debug]
        YAML;

        $this->assertSame([], ComposeImageRefs::unusable($yaml, []));
        $this->assertCount(1, ComposeImageRefs::unusable($yaml, [], ['debug']));
        // `*` starts every profile, as compose reads it.
        $this->assertCount(1, ComposeImageRefs::unusable($yaml, [], ['*']));
    }

    public function test_the_message_names_the_service_the_reference_and_the_variable(): void
    {
        $yaml = "services:\n  remixide:\n    image: remixproject/remix-ide:\$TAG\n";

        $message = ComposeImageRefs::message(ComposeImageRefs::unusable($yaml, []));

        $this->assertStringContainsString(
            'The compose file names an image Docker cannot use, so the app did not start:',
            $message
        );
        $this->assertStringContainsString(
            '- service "remixide": "remixproject/remix-ide:$TAG" resolves to "remixproject/remix-ide:"; '
            ."its tag is empty because TAG is not set in the project's environment.",
            $message
        );
        $this->assertStringContainsString('invalid reference format', $message);
    }

    public function test_several_broken_references_are_one_message(): void
    {
        $yaml = <<<'YAML'
        services:
          web:
            image: an/web:$TAG
          binaries:
            image: an/binaries@sha256:replace-with-signed-release-digest
        YAML;

        $unusable = ComposeImageRefs::unusable($yaml, []);
        $message = ComposeImageRefs::message($unusable);

        $this->assertCount(2, $unusable);
        $this->assertStringContainsString('names 2 images Docker cannot use', $message);
        $this->assertStringContainsString('service "web"', $message);
        $this->assertStringContainsString('service "binaries"', $message);
    }
}
