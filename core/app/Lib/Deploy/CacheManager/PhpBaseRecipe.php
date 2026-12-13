<?php

namespace App\Lib\Deploy\CacheManager;

use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\Php\PhpApacheConfig;
use App\Lib\Deploy\Platform\Runtime\Php\PhpIniDefaults;
use App\Lib\Deploy\Platform\Runtime\Php\PhpProxyHeaders;
use App\Lib\Deploy\Template\Template;
use App\Lib\Deploy\Template\TemplateLoader;
use App\System\Privileged\Arguments;

/** The Dockerfile of {@see PhpBaseImage}. */
final class PhpBaseRecipe implements HostImageRecipe
{
    public const STUB = 'dockerfile/php-base';

    /**
     * @param  list<string>  $extras  normalised
     * @param  list<string>  $packages  normalised
     */
    public function __construct(
        public readonly string $phpImage,
        public readonly array $extras,
        public readonly array $packages,
    ) {}

    public function dockerfile(): string
    {
        return Template::named(self::STUB)->render([
            'php_image' => Arguments::image($this->phpImage),
            'installer_image' => Images::PHP_EXTENSION_INSTALLER_IMAGE,
            'extensions' => implode(' ', PhpBaseImage::EXTENSIONS),
            'extras' => implode(' ', array_map(Arguments::name(...), $this->extras)),
            'system_packages' => implode(' ', array_map(Arguments::aptPackage(...), $this->packages)),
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
            'serve_script' => rtrim(TemplateLoader::asset(PhpBaseImage::SERVE_ASSET)),
            'entrypoint_path' => PhpBaseImage::ENTRYPOINT_PATH,
            'entrypoint_script' => rtrim(TemplateLoader::asset(PhpBaseImage::ENTRYPOINT_ASSET)),
            'port' => PhpBaseImage::PORT,
        ]);
    }
}
