<?php

namespace Tests\Unit\Project\Image;

use App\Lib\Project\Image\ImageSource;
use App\Lib\Upload\ArchiveSource;
use PHPUnit\Framework\TestCase;

class ImageSourceTest extends TestCase
{
    public function test_the_one_port_the_image_exposes_is_taken_when_none_was_sent(): void
    {
        $source = ImageSource::fromArray(['image' => 'nginx'])->completedWith([80], []);

        $this->assertSame(80, $source->port);
    }

    public function test_a_port_sent_wins_over_what_the_image_exposes(): void
    {
        $this->assertSame(8080, ImageSource::fromArray(['image' => 'nginx', 'port' => 8080])->completedWith([80], [])->port);
    }

    public function test_several_exposed_ports_choose_none(): void
    {
        $this->assertNull(ImageSource::fromArray(['image' => 'minio/minio'])->completedWith([9000, 9001], [])->port);
    }

    public function test_every_declared_volume_not_sent_gets_a_named_one(): void
    {
        $source = ImageSource::fromArray(['image' => 'postgres:17', 'volumes' => ['db' => '/var/lib/postgresql/data']])
            ->completedWith([5432], ['/var/lib/postgresql/data', '/backups']);

        $this->assertSame(['db' => '/var/lib/postgresql/data', 'backups' => '/backups'], $source->volumes);
    }

    public function test_the_recorded_source_never_carries_the_login_name_and_says_a_token_is_used(): void
    {
        $recorded = ImageSource::fromArray(['image' => 'ghcr.io/acme/app:1', 'port' => 3000, 'username' => 'bot'])->recorded();

        $this->assertSame(['type' => 'image', 'image' => 'ghcr.io/acme/app:1', 'port' => 3000, 'auth' => 'token'], $recorded);
    }

    public function test_an_image_archive_source_survives_the_queue_and_records_the_image(): void
    {
        $source = ImageSource::fromArray(['image' => 'nginx:1.27', 'port' => 80, 'volumes' => ['html' => '/usr/share/nginx/html']]);

        $queued = ArchiveSource::fromArray(ArchiveSource::image($source)->toArray());

        $this->assertNotNull($queued);
        $this->assertTrue($queued->isDropped());
        $this->assertEquals($source, $queued->imageSource());
        $this->assertSame('image', $queued->recorded()['type']);
        $this->assertSame(['image' => 'nginx:1.27'], $queued->taskDetails());
    }
}
