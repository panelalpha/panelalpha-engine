<?php

namespace App\System\Project\PhpHosting\WordPress;

/**
 * A WordPress operation stopped by the project's disk or inode limit. mysqldump, sed, cat and WP-CLI each word it
 * their own way, so the answer is this sentence instead, which the routes give the file manager's
 * `disk_quota_exceeded` code.
 */
final class QuotaExceeded extends Exception
{
    public const MESSAGE = "The project has reached its disk space or file limit, so WordPress could not write what this needs: free some space or raise the project's limits, then try again.";

    /** EDQUOT as the C library words it, and as mysqldump and PHP give its number (122 on Linux). */
    private const PATTERN = '/Disk quota exceeded|\berrno[ =:]*122\b|\bErrcode: 122\b/i';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public static function in(string $output): bool
    {
        return preg_match(self::PATTERN, $output) === 1;
    }
}
