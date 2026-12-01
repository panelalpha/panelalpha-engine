<?php

namespace App\System\Project\PhpHosting\WordPress;

/** What a WordPress says when asked whether it is installed. */
enum InstallState
{
    case Installed;

    /** Its database answers without its tables, it has no wp-config.php, or there is no WordPress to ask. */
    case NotInstalled;

    /** It could not be asked or failed to load, as while its database is still starting. */
    case NotAnswering;
}
