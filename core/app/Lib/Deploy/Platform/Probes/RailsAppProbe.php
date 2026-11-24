<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\PlatformProbe;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\Ruby\RubyApp;

/**
 * A Rails application by what it loads: a Sinatra or Hanami app keeps a config/application.rb too, and would get
 * `rails db:prepare`.
 */
final class RailsAppProbe implements PlatformProbe
{
    public function id(): string
    {
        return 'rails-app';
    }

    public function evaluate(ProjectContext $context): bool
    {
        return (new RubyApp($context))->isRails();
    }
}
