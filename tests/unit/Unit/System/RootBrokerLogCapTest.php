<?php

namespace Tests\Unit\System;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The root broker writes its audit, one line per request, to stdout: Docker keeps that log, and with no cap
 * it grows until the disk is full.
 */
class RootBrokerLogCapTest extends TestCase
{
    private const COMPOSE = __DIR__.'/../../../../docker-compose.yml';

    public function test_the_root_broker_log_is_capped_in_size_and_files(): void
    {
        $logging = Yaml::parseFile(self::COMPOSE)['services']['root-broker']['logging'] ?? [];

        $this->assertSame('json-file', $logging['driver'] ?? null);
        $this->assertMatchesRegularExpression('/^[1-9][0-9]*[kmg]$/', (string) ($logging['options']['max-size'] ?? ''));
        $this->assertMatchesRegularExpression('/^[1-9][0-9]*$/', (string) ($logging['options']['max-file'] ?? ''));
    }
}
