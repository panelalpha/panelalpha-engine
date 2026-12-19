<?php

namespace Tests\Support;

use App\System;
use App\System\Projects;
use App\System\Services\Mysql\DatabaseCopyResult;

/**
 * A System whose staging copy copies nothing, bound for `project:staging` tests of a refusal: a command the refusal
 * does not stop must not go on to provision and copy a real account on the test host.
 */
final class CopiesNothing
{
    public static function system(): System
    {
        return new class extends System
        {
            public function projects(): Projects
            {
                return new class($this) extends Projects
                {
                    public function copy(string $sourceUsername, string $targetUsername, bool $copyDatabases = true, ?callable $log = null): ?DatabaseCopyResult
                    {
                        return null;
                    }
                };
            }
        };
    }
}
