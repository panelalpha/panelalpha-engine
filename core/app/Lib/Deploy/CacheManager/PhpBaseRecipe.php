<?php

namespace App\Lib\Deploy\CacheManager;

use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\Php\PhpApacheConfig;
use App\Lib\Deploy\Platform\Runtime\Php\PhpIniDefaults;
use App\Lib\Deploy\Platform\Runtime\Php\PhpProxyHeaders;
use App\System\Privileged;

/** {@see PhpBaseImage} as the broker's `php-base` recipe. */
final class PhpBaseRecipe implements HostImageRecipe
{
    public const STUB = 'php-base.stub';

    public const FILES = 'php-base/';

    /**
     * @param  list<string>  $extras  normalised
     * @param  list<string>  $packages  normalised
     */
    public function __construct(
        public readonly string $phpImage,
        public readonly array $extras,
        public readonly array $packages,
    ) {}

    public static function asset(string $name): string
    {
        return RecipeFiles::contents(self::FILES.$name);
    }

    public function dockerfile(): string
    {
        return RecipeFiles::template(self::STUB)->render([
            'php_image' => $this->phpImage,
            'installer_image' => Images::PHP_EXTENSION_INSTALLER_IMAGE,
            'extensions' => implode(' ', PhpBaseImage::EXTENSIONS),
            'extras' => implode(' ', $this->extras),
            'system_packages' => implode(' ', $this->packages),
            'composer_image' => Images::COMPOSER_IMAGE,
            'composer_cache_dir' => PhpBaseImage::COMPOSER_CACHE_DIR,
            'apache_modules' => PhpApacheConfig::modules(),
            'ports_path' => PhpApacheConfig::PORTS_PATH,
            'ports_conf' => PhpApacheConfig::ports(PhpBaseImage::PORT),
            'vhost_path' => PhpApacheConfig::VHOST_PATH,
            'vhost_conf' => PhpApacheConfig::vhost(PhpBaseImage::PORT),
            'php_ini_path' => PhpIniDefaults::INI_PATH,
            'php_ini' => PhpIniDefaults::ini(),
            'proxy_script_dir' => PhpProxyHeaders::IMAGE_DIR,
            'proxy_script_path' => PhpProxyHeaders::IMAGE_PATH,
            'proxy_script' => rtrim(PhpProxyHeaders::script()),
            'proxy_ini_path' => PhpProxyHeaders::INI_PATH,
            'proxy_ini' => PhpProxyHeaders::ini(PhpProxyHeaders::IMAGE_PATH),
            'empty_docroot' => PhpBaseImage::EMPTY_DOCROOT,
            'serve_path' => PhpBaseImage::SERVE_PATH,
            'serve_script' => rtrim(self::asset(PhpBaseImage::SERVE_ASSET)),
            'entrypoint_path' => PhpBaseImage::ENTRYPOINT_PATH,
            'entrypoint_script' => rtrim(self::asset(PhpBaseImage::ENTRYPOINT_ASSET)),
            'port' => PhpBaseImage::PORT,
        ]);
    }

    public function buildLine(string $tag, bool $pull): string
    {
        return Privileged::dockerLines()->buildPhpBaseImage($tag, $pull, $this->phpImage, $this->extras, $this->packages);
    }
}
