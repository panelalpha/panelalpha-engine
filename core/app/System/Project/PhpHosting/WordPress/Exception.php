<?php

namespace App\System\Project\PhpHosting\WordPress;

/**
 * A named WordPress operation failed. Controllers map this to an HTTP error
 * whose body carries the WP-CLI output; it is never a 200 with exit_code.
 */
class Exception extends \RuntimeException
{
    /**
     * The message is made valid UTF-8 first: it carries WP-CLI's and the MySQL client's output, which echoes what it
     * read, and a `.gz`, binary or UTF-16 dump put bytes into it that the JSON answer could not encode, so the import's
     * refusal became a 500.
     */
    public function __construct(string $message, public int $httpStatus = 422)
    {
        parent::__construct(mb_scrub($message, 'UTF-8'));
    }
}
