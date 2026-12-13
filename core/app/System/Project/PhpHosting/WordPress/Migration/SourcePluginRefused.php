<?php

namespace App\System\Project\PhpHosting\WordPress\Migration;

use RuntimeException;

/** An error answer from the PanelAlpha Migrator plugin itself, with the code it gave, so a step can say what it means. */
final class SourcePluginRefused extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $pluginCode = null)
    {
        parent::__construct($message);
    }
}
