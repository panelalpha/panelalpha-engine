<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\BuiltImageTags;
use App\Lib\Deploy\Compose\ComposeImageRefs;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * ethlance (`${DOCKER_REGISTRY}/ethlance-server:latest`), scratchpads2 (`…scratchpads.varnish:${TAG}`) and mprove
 * (`ghcr.io/mprove-io/mprove-front:$MPROVE_RELEASE_TAG`) build those images, with the variable unset: docker refused
 * the tag ("invalid tag …: invalid reference format") and the deploy failed without building anything.
 */
class BuiltImageTagsTest extends TestCase
{
    public function test_an_empty_registry_prefix_is_dropped(): void
    {
        $result = BuiltImageTags::apply([
            'server' => ['image' => '${DOCKER_REGISTRY}/ethlance-server:latest', 'build' => ['context' => '.']],
            'ui' => ['image' => '${DOCKER_REGISTRY}/ethlance-ui:latest', 'build' => ['context' => '.']],
            'db' => ['image' => 'postgres'],
        ], []);

        $this->assertSame('ethlance-server:latest', $result['services']['server']['image']);
        $this->assertSame('ethlance-ui:latest', $result['services']['ui']['image']);
        $this->assertSame('postgres', $result['services']['db']['image']);
        $this->assertCount(2, $result['retagged']);
        $this->assertSame(['server'], $result['retagged'][0]['services']);
        $this->assertSame('/ethlance-server:latest', $result['retagged'][0]['resolved']);
    }

    public function test_an_empty_tag_is_read_as_latest(): void
    {
        $result = BuiltImageTags::apply([
            'apache' => ['image' => 'naturalhistorymuseum/scratchpads.apache:latest', 'build' => './docker/apache'],
            'varnish' => ['image' => 'naturalhistorymuseum/scratchpads.varnish:${TAG}', 'build' => ['context' => './docker/varnish']],
            'front' => ['image' => 'ghcr.io/mprove-io/mprove-front:$MPROVE_RELEASE_TAG', 'build' => '.'],
        ], ['TAG' => ['', null]]);

        $this->assertSame('naturalhistorymuseum/scratchpads.apache:latest', $result['services']['apache']['image']);
        $this->assertSame('naturalhistorymuseum/scratchpads.varnish:latest', $result['services']['varnish']['image']);
        $this->assertSame('ghcr.io/mprove-io/mprove-front:latest', $result['services']['front']['image']);
        $this->assertSame(['varnish', 'front'], array_merge(...array_column($result['retagged'], 'services')));
    }

    /** dpaste-style: the worker runs the build by its name, so it must still name the same image. */
    public function test_a_service_running_the_build_by_name_gets_the_same_tag(): void
    {
        $result = BuiltImageTags::apply([
            'web' => ['image' => 'app:$TAG', 'build' => '.'],
            'worker' => ['image' => 'app:$TAG', 'command' => 'worker'],
        ], []);

        $this->assertSame('app:latest', $result['services']['web']['image']);
        $this->assertSame('app:latest', $result['services']['worker']['image']);
        $this->assertSame(['web', 'worker'], $result['retagged'][0]['services']);
    }

    /** Nothing builds it, so it is pulled: no tag is guessed, ComposeImageRefs names the variable instead. */
    public function test_an_image_only_run_is_left_alone(): void
    {
        $services = ['web' => ['image' => 'sio2project/oioioi:$OIOIOI_VERSION']];

        $this->assertSame(['services' => $services, 'retagged' => []], BuiltImageTags::apply($services, []));
    }

    public function test_a_tag_that_resolves_or_cannot_be_told_is_left_alone(): void
    {
        $services = [
            'set' => ['image' => 'app:$TAG', 'build' => '.'],
            'default' => ['image' => 'other:${OTHER:-1.0}', 'build' => '.'],
            'maybe' => ['image' => 'third:$MAYBE', 'build' => '.'],
        ];

        $result = BuiltImageTags::apply($services, ['TAG' => '2.0', 'MAYBE' => ['3.0', null]]);

        $this->assertSame($services, $result['services']);
        $this->assertSame([], $result['retagged']);
    }

    public function test_an_image_that_cannot_be_made_whole_is_left_out_of_a_build(): void
    {
        $result = BuiltImageTags::apply([
            'name' => ['image' => '${IMAGE}', 'build' => '.'],
            'digest' => ['image' => 'ghcr.io/an/app@sha256:replace-me', 'build' => '.'],
        ], []);

        $this->assertArrayNotHasKey('image', $result['services']['name']);
        $this->assertArrayNotHasKey('image', $result['services']['digest']);
        $this->assertSame('.', $result['services']['name']['build']);
        $this->assertNull($result['retagged'][0]['tag']);
    }

    /** Left out, the worker would have neither an image nor a build: compose's refusal is the better outcome. */
    public function test_an_unusable_name_another_service_runs_is_kept(): void
    {
        $services = [
            'web' => ['image' => '${IMAGE}', 'build' => '.'],
            'worker' => ['image' => '${IMAGE}'],
        ];

        $this->assertSame($services, BuiltImageTags::apply($services, [])['services']);
    }

    /** Once retagged, the preflight that refuses unusable images has nothing left to refuse. */
    public function test_the_preflight_accepts_the_result(): void
    {
        $result = BuiltImageTags::apply([
            'server' => ['image' => '${DOCKER_REGISTRY}/ethlance-server:latest', 'build' => '.'],
            'varnish' => ['image' => 'naturalhistorymuseum/scratchpads.varnish:${TAG}', 'build' => '.'],
        ], []);

        $this->assertSame([], ComposeImageRefs::unusable(Yaml::dump(['services' => $result['services']], 6, 2), []));
    }

    public function test_the_log_line_names_the_service_the_value_and_the_new_tag(): void
    {
        $result = BuiltImageTags::apply([
            'varnish' => ['image' => 'naturalhistorymuseum/scratchpads.varnish:${TAG}', 'build' => '.'],
        ], []);

        $this->assertSame(
            'Service varnish names its image naturalhistorymuseum/scratchpads.varnish:${TAG}, which resolves to '
            .'"naturalhistorymuseum/scratchpads.varnish:" (its tag is empty because TAG is not set in the project\'s environment) '
            .'and Docker cannot use as a tag; the image is built here, not pulled, so the build is tagged '
            .'naturalhistorymuseum/scratchpads.varnish:latest instead',
            BuiltImageTags::line($result['retagged'][0])
        );
    }
}
