<?php

namespace App\System\Project\Dind;

use App\System\Project as UserProject;
use App\System\Project\PhpHosting\WordPress\TemplateSite;

/**
 * ~/.panelalpha/wordpress/wordpress.env, where the engine's container WordPress keeps its keys and salts: the image's
 * wp-config.php reads them from the environment, and a redeploy writes wp-config.php again from them.
 */
final readonly class WordPressEnvFile
{
    public const string PATH = '.panelalpha/wordpress/wordpress.env';

    private const string PREFIX = 'WORDPRESS_';

    public function __construct(private UserProject $project) {}

    /** @return bool false when the project keeps no such file */
    public function renewSalts(): bool
    {
        $path = rtrim($this->project->homeDirPath(), '/').'/'.self::PATH;
        $filesystem = $this->project->system()->filesystem();
        if (! $filesystem->fileExists($path)) {
            return false;
        }
        $filesystem->writeFileReplacingPath($path, self::renewed($filesystem->fileGetContents($path)), $this->project->model()->getChownString(), '600');

        return true;
    }

    /** Every key and salt line given a new value, and one that is missing added. */
    public static function renewed(string $contents): string
    {
        $lines = array_values(array_filter(
            preg_split('/\R/', $contents) ?: [],
            static fn (string $line): bool => $line !== '' && ! self::isSalt($line),
        ));
        foreach (TemplateSite::SALTS as $name) {
            $lines[] = self::PREFIX.$name.'='.bin2hex(random_bytes(32));
        }

        return implode("\n", $lines)."\n";
    }

    private static function isSalt(string $line): bool
    {
        foreach (TemplateSite::SALTS as $name) {
            if (str_starts_with($line, self::PREFIX.$name.'=')) {
                return true;
            }
        }

        return false;
    }
}
