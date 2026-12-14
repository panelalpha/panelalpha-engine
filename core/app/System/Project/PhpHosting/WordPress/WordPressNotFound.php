<?php

namespace App\System\Project\PhpHosting\WordPress;

/**
 * No running container of the project has both PHP and a WordPress tree at the requested path for WP-CLI.
 * A RuntimeException like the runner's other failures, so callers that do not ask for it report it the same way.
 */
class WordPressNotFound extends \RuntimeException {}
