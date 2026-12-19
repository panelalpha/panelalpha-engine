<?php

namespace Tests\Unit\System\Project\Dind;

use App\System\Project\Dind\FirstDeployVolumes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FirstDeployVolumesTest extends TestCase
{
    private const STARTED = 1_800_000_000;

    private const COMPOSE = ['com.docker.compose.project' => 'project', 'com.docker.compose.volume' => 'data'];

    public function test_volumes_compose_made_once_the_deploy_started_are_the_deploys(): void
    {
        $this->assertTrue(FirstDeployVolumes::allMadeByTheDeploy([
            self::volume('project_data', self::STARTED, self::COMPOSE),
            self::volume('project_cache', self::STARTED + 40, self::COMPOSE),
            self::volume(str_repeat('ab', 32), self::STARTED + 41, ['com.docker.volume.anonymous' => '']),
        ], 'project', self::STARTED));
    }

    public function test_an_account_with_no_volumes_has_none_older_than_the_deploy(): void
    {
        $this->assertTrue(FirstDeployVolumes::allMadeByTheDeploy([], 'project', self::STARTED));
    }

    /** @param list<array<string, mixed>> $volumes */
    #[DataProvider('olderOrNotTheStacks')]
    public function test_one_volume_older_or_not_the_stacks_keeps_them_all(array $volumes): void
    {
        $this->assertFalse(FirstDeployVolumes::allMadeByTheDeploy($volumes, 'project', self::STARTED));
    }

    /** @return array<string, array{list<array<string, mixed>>}> */
    public static function olderOrNotTheStacks(): array
    {
        $new = self::volume('project_cache', self::STARTED + 5, self::COMPOSE);

        return [
            'made a second before the deploy' => [[$new, self::volume('project_data', self::STARTED - 1, self::COMPOSE)]],
            'made by the engine, with no compose label' => [[$new, self::volume('project_data', self::STARTED + 5, null)]],
            'of another compose project' => [[$new, self::volume('other_data', self::STARTED + 5, ['com.docker.compose.project' => 'other'])]],
            'anonymous and older' => [[$new, self::volume(str_repeat('cd', 32), self::STARTED - 60, ['com.docker.volume.anonymous' => ''])]],
            'no creation time' => [[$new, ['Name' => 'project_data', 'Driver' => 'local', 'Labels' => self::COMPOSE]]],
            'a creation time that is not one' => [[$new, ['Name' => 'project_data', 'Labels' => self::COMPOSE, 'CreatedAt' => 'yesterday-ish']]],
        ];
    }

    public function test_a_creation_time_in_another_zone_is_compared_as_the_same_instant(): void
    {
        $at = static fn (int $time): array => [
            'Name' => 'project_data',
            'Labels' => self::COMPOSE,
            'CreatedAt' => (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone('+02:00'))->format(DATE_RFC3339),
        ];

        $this->assertTrue(FirstDeployVolumes::allMadeByTheDeploy([$at(self::STARTED)], 'project', self::STARTED));
        $this->assertFalse(FirstDeployVolumes::allMadeByTheDeploy([$at(self::STARTED - 1)], 'project', self::STARTED));
    }

    /**
     * @param ?array<string, string> $labels
     * @return array<string, mixed>
     */
    private static function volume(string $name, int $createdAt, ?array $labels): array
    {
        return ['Name' => $name, 'Driver' => 'local', 'Labels' => $labels, 'CreatedAt' => gmdate('Y-m-d\TH:i:s\Z', $createdAt)];
    }
}
