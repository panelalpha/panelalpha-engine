<?php

namespace App\Console\Commands\Wp;

use App\Http\Requests\Wp\WpPluginInstallRequest;
use App\System\Project\PhpHosting\WordPress\ExtensionPackage;
use App\System\Project\PhpHosting\WordPress\WordPress;

class WpPluginInstallCommand extends WordPressCommand
{
    use InstallsExtension;

    protected $signature = 'wordpress:plugin:install
                            {slug? : Plugin slug on wordpress.org}
                            {--url= : HTTPS URL of a plugin ZIP instead of a slug}
                            {--file= : Plugin ZIP in the project home instead of a slug; removed after the install}
                            {--force : Replace an installed copy}';

    protected $description = 'Install a WordPress plugin by slug, or from a ZIP';

    protected function perform(WordPress $wordpress): mixed
    {
        return $this->installExtension($wordpress, ExtensionPackage::PLUGIN, (new WpPluginInstallRequest)->rules());
    }
}
