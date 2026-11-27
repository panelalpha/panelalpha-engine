<?php

namespace Tests\Support;

use App\Lib\Deploy\Telemetry\CheckoutFacts;

trait CheckoutFactsFixtures
{
    /**
     * A runner that answers from a table of checkout reads.
     *
     * @param array<string, ?string> $answers keyed by the read's name
     * @return callable(string, string): ?string
     */
    private function runner(array $answers, ?array &$seen = null): callable
    {
        $seen = [];

        return static function (string $read) use ($answers, &$seen): ?string {
            $seen[] = $read;

            return $answers[$read] ?? null;
        };
    }

    /**
     * @return array<string, ?string>
     */
    private function repository(array $overrides = []): array
    {
        return array_replace([
            CheckoutFacts::IS_WORK_TREE => "true\n",
            CheckoutFacts::REMOTE_URL => "https://github.com/vercel/next.js.git\n",
            CheckoutFacts::HEAD_COMMIT => "0d2f3a4b5c6d7e8f90a1b2c3d4e5f60718293a4b 1756000000\n",
            CheckoutFacts::BRANCH => "main\n",
            CheckoutFacts::IS_SHALLOW => "true\n",
        ], $overrides);
    }

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $this->cleanup = [];
        parent::tearDown();
    }
}
