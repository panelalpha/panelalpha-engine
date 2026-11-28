<?php

namespace App\Console\Commands\Wp;

use App\Http\Requests\Wp\WpThemeInstallRequest;
use App\System\Project\PhpHosting\WordPress\ExtensionPackage;
use App\System\Project\PhpHosting\WordPress\WordPress;

class WpThemeInstallCommand extends WordPressCommand
{
    use InstallsExtension;

    protected $signature = 'wordpress:theme:install
                            {slug? : Theme slug on wordpress.org}
                            {--url= : HTTPS URL of a theme ZIP instead of a slug}
                            {--file= : Theme ZIP in the project home instead of a slug; removed after the install}
                            {--force : Replace an installed copy}';

    protected $description = 'Install a WordPress theme by slug, or from a ZIP';

    protected function perform(WordPress $wordpress): mixed
    {
        return $this->installExtension($wordpress, ExtensionPackage::THEME, (new WpThemeInstallRequest)->rules());
    }
}
