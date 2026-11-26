<?php

namespace App\Lib\Deploy\Plan;

/**
 * One way a deploy ended up other than its plan said: which field, what the plan said and what happened.
 */
final class PlanCorrection
{
    public const SERVE_MODE = 'serve_mode';

    public const OUTPUT_DIR = 'output_dir';

    public const START_COMMAND = 'start_command';

    public const PORT = 'port';

    public const RECIPE = 'recipe';

    public const PACKAGE_MANAGER = 'package_manager';

    public const BUILD_PATH = 'build_path';

    public const WORKLOAD = 'workload';

    public const KINDS = [
        self::WORKLOAD,
        self::RECIPE,
        self::PACKAGE_MANAGER,
        self::BUILD_PATH,
        self::SERVE_MODE,
        self::OUTPUT_DIR,
        self::START_COMMAND,
        self::PORT,
    ];

    /** What a plan that served another way said of a folder or a command its outcome names. */
    public const NONE = 'none';

    /** The signal a correction is reported as, `plan-` and its kind. */
    public const SIGNAL_PREFIX = 'plan-';

    public function __construct(
        public readonly string $kind,
        public readonly string|int $planned,
        public readonly string|int $actual,
    ) {}

    /** Whether its values are the project's own folder and command names, which a report sends only with its log. */
    public function namesProjectFiles(): bool
    {
        return in_array($this->kind, [self::OUTPUT_DIR, self::START_COMMAND], true);
    }

    /** Whether $value, one side of this correction, is the project's own name rather than the engine's {@see NONE}. */
    public function isProjectName(string|int $value): bool
    {
        return $this->namesProjectFiles() && $value !== self::NONE;
    }

    public function signal(): string
    {
        return self::SIGNAL_PREFIX.str_replace('_', '-', $this->kind);
    }

    /** @return array{kind: string, planned: string|int, actual: string|int} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'planned' => $this->planned, 'actual' => $this->actual];
    }

    /** Null for anything {@see toArray()} did not write. */
    public static function fromArray(mixed $stored): ?self
    {
        if (! is_array($stored) || ! in_array($stored['kind'] ?? null, self::KINDS, true)) {
            return null;
        }
        $planned = $stored['planned'] ?? null;
        $actual = $stored['actual'] ?? null;
        if (! (is_string($planned) || is_int($planned)) || ! (is_string($actual) || is_int($actual))) {
            return null;
        }

        return new self($stored['kind'], $planned, $actual);
    }
}
