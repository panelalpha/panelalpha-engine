<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeHarden;
use App\Lib\Deploy\Compose\ComposeOverride;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Compose hands the builder a build's context, Dockerfile and additional contexts as files the account reads:
 * `context: /etc` with `COPY passwd` served the build environment's passwd. They may name what a bind source may
 * name, and a removed one is reported like a removed mount or env file.
 */
class ComposeBuildSourceConfinementTest extends TestCase
{
    private const PROJECT = '/nonexistent-core-view/acct/project';

    public function test_a_build_context_outside_the_project_is_replaced_by_the_checkout_and_reported(): void
    {
        $compose = ['services' => [
            'web' => ['build' => ['context' => '/etc', 'dockerfile_inline' => "FROM nginx:alpine\nCOPY passwd /x\n"]],
            'short' => ['build' => '../../etc'],
            'home' => ['build' => ['context' => '~/']],
            'interpolated' => ['build' => ['context' => '${CTX:-/etc}']],
        ]];

        $result = ComposeHarden::applyReporting($compose, accountUser: 'acct', projectDir: self::PROJECT);

        $this->assertSame([
            'web: build context /etc',
            'short: build context ../../etc',
            'home: build context ~/',
            'interpolated: build context ${CTX:-/etc}',
        ], $result['removed']);
        foreach (['web', 'short', 'home', 'interpolated'] as $name) {
            $this->assertSame('.', $result['compose']['services'][$name]['build']['context'], $name);
        }
    }

    public function test_an_additional_context_outside_the_project_is_removed_and_reported(): void
    {
        $compose = ['services' => [
            'map' => ['build' => ['context' => '.', 'additional_contexts' => [
                'etc' => '/etc',
                'shared' => './shared',
                'base' => 'docker-image://alpine:3.20',
                'other' => 'service:base',
            ]]],
            'list' => ['build' => ['context' => '.', 'additional_contexts' => ['etc=/etc', 'lib=./lib']]],
            'only' => ['build' => ['context' => '.', 'additional_contexts' => ['up' => '../../']]],
        ]];

        $result = ComposeHarden::applyReporting($compose, accountUser: 'acct', projectDir: self::PROJECT);

        $this->assertSame([
            'map: build additional_contexts etc=/etc',
            'list: build additional_contexts etc=/etc',
            'only: build additional_contexts up=../../',
        ], $result['removed']);
        $services = $result['compose']['services'];
        $this->assertSame(
            ['shared' => './shared', 'base' => 'docker-image://alpine:3.20', 'other' => 'service:base'],
            $services['map']['build']['additional_contexts']
        );
        $this->assertSame(['lib=./lib'], $services['list']['build']['additional_contexts']);
        $this->assertArrayNotHasKey('additional_contexts', $services['only']['build']);
    }

    public function test_a_dockerfile_outside_the_project_is_removed_and_reported(): void
    {
        $compose = ['services' => [
            'absolute' => ['build' => ['context' => '.', 'dockerfile' => '/etc/Dockerfile']],
            'climbing' => ['build' => ['context' => './app', 'dockerfile' => '../../../etc/Dockerfile']],
        ]];

        $result = ComposeHarden::applyReporting($compose, accountUser: 'acct', projectDir: self::PROJECT);

        $this->assertSame([
            'absolute: build dockerfile /etc/Dockerfile',
            'climbing: build dockerfile ../../../etc/Dockerfile',
        ], $result['removed']);
        $this->assertArrayNotHasKey('dockerfile', $result['compose']['services']['absolute']['build']);
        $this->assertArrayNotHasKey('dockerfile', $result['compose']['services']['climbing']['build']);
    }

    public function test_a_build_source_a_variable_or_a_scheme_leads_outside_is_removed(): void
    {
        $builds = [
            'undotted' => ['context' => '${CTX:-x/../../../etc}'],
            'layout' => ['context' => '.', 'additional_contexts' => ['a' => '${LAYOUT:-oci-layout:///etc}']],
            'scheme' => ['context' => 'a://../../../etc'],
            'dockerfile' => ['context' => './app', 'dockerfile' => '${FILE:-/etc/Dockerfile}'],
        ];
        $compose = ['services' => array_map(static fn (array $build): array => ['build' => $build], $builds)];

        $result = ComposeHarden::applyReporting($compose, accountUser: 'acct', projectDir: self::PROJECT);

        $this->assertSame([
            'undotted: build context ${CTX:-x/../../../etc}',
            'layout: build additional_contexts a=${LAYOUT:-oci-layout:///etc}',
            'scheme: build context a://../../../etc',
            'dockerfile: build dockerfile ${FILE:-/etc/Dockerfile}',
        ], $result['removed']);
    }

    /** The checkout by any spelling, its folders, a git or HTTP context and the Dockerfile in a remote one stay. */
    public function test_builds_inside_the_project_or_remote_are_kept_and_not_reported(): void
    {
        $builds = [
            'dot' => '.',
            'folder' => ['context' => './api', 'dockerfile' => 'docker/Dockerfile.prod'],
            'plain' => ['context' => 'web', 'dockerfile' => '../Dockerfile.web'],
            'absolute' => ['context' => '/home/acct/project/api', 'dockerfile' => 'Dockerfile'],
            'git' => ['context' => 'https://github.com/example/app.git#main', 'dockerfile' => '../Dockerfile'],
            'ssh' => 'git@github.com:example/app.git',
            'interpolated' => ['context' => '${CTX:-./app}'],
            'undotted' => ['context' => '${CTX:-app}', 'dockerfile' => '${FILE:-Dockerfile}'],
            'unset' => ['context' => '${CTX}', 'dockerfile' => 'docker/Dockerfile'],
            'chosen' => ['context' => '${CTX:-https://github.com/example/app.git}'],
            'token' => ['context' => 'https://${HOSTNAME}@github.com/example/app.git'],
        ];
        $compose = ['services' => array_map(static fn (array|string $build): array => ['build' => $build], $builds)];

        $result = ComposeHarden::applyReporting($compose, accountUser: 'acct', projectDir: self::PROJECT);

        $this->assertSame([], $result['removed']);
        foreach ($builds as $name => $build) {
            $kept = $result['compose']['services'][$name]['build'];
            if (is_string($build)) {
                $this->assertSame($build, $kept, $name);

                continue;
            }
            foreach ($build as $key => $value) {
                $this->assertSame($value, $kept[$key] ?? null, "{$name}: {$key}");
            }
        }
    }

    /** An override is hardened on its own; a build source outside the project is no way around the check there either. */
    public function test_an_override_build_context_outside_the_project_is_removed(): void
    {
        $override = "services:\n  web:\n    build:\n      context: /etc\n";

        $result = ComposeOverride::harden($override, null, [], 'acct', self::PROJECT);

        $this->assertSame('.', Yaml::parse($result['yaml'])['services']['web']['build']['context']);
        $this->assertContains('web: build sources outside the project', $result['removed']);
    }
}
