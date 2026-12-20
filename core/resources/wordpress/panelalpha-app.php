<?php
/**
 * Plugin Name: PanelAlpha
 * Description: CLI user management and SSO login handler for PanelAlpha app management.
 */
/** The user who receives a deleted user's content, or 0 when there is nobody to hand it to. */
function panelalpha_reassign_target(int $deleteId, int $requested): int
{
    if ($requested > 0 && $requested !== $deleteId && get_user_by('id', $requested)) {
        return $requested;
    }

    return panelalpha_administrator_ids($deleteId)[0] ?? 0;
}

/**
 * The other users whose role is administrator. The role query also matches a capability key spelled in another case,
 * such as "Administrator", which grants nothing, so each user's own roles decide.
 */
function panelalpha_administrator_ids(int $exclude): array
{
    $ids = [];
    foreach (get_users(['role' => 'administrator', 'exclude' => [$exclude]]) as $user) {
        if (in_array('administrator', (array) $user->roles, true)) {
            $ids[] = (int) $user->ID;
        }
    }

    return $ids;
}

function panelalpha_is_last_administrator(int $userId): bool
{
    $user = get_user_by('id', $userId);

    return $user && in_array('administrator', (array) $user->roles, true) && panelalpha_administrator_ids($userId) === [];
}

/**
 * Why WordPress would refuse the administrator wp_install() creates (the checks of wp_insert_user()), or null.
 * wp_install() ignores that refusal and leaves an installed site with no user, which no later install can fix.
 */
function panelalpha_install_admin_problem(string $login, string $email): ?string
{
    $kept = trim(sanitize_user($login, true));
    if ($kept === '' || sanitize_title(mb_substr($kept, 0, 50)) === '') {
        return 'admin_user must contain a letter or a digit.';
    }
    if (mb_strlen($kept) > 60) {
        return 'admin_user can be at most 60 characters long.';
    }
    if (mb_strlen($email) > 100) {
        return 'admin_email can be at most 100 characters long.';
    }
    if (! is_email($email)) {
        return 'admin_email is not an e-mail address WordPress accepts.';
    }

    return null;
}

function panelalpha_fail(string $message): void
{
    fwrite(STDERR, json_encode(['error' => $message], JSON_PRETTY_PRINT));
    exit(1);
}

// Only when run as a script: WP-CLI and wp-cron load this file too.
if (PHP_SAPI === 'cli' && (get_included_files()[0] ?? '') === __FILE__) {
    global $argv;
    // For the install action use the provided URL's host so wp_guess_url() returns the
    // right value.  For all other actions fall back to localhost (the real siteurl comes
    // from the DB and is used only when WordPress is already installed).
    if (($argv[1] ?? '') === 'install' && !empty($argv[2])) {
        $_SERVER['HTTP_HOST'] = parse_url($argv[2], PHP_URL_HOST) ?: 'localhost';
    } else {
        $_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
    }
    // WP_INSTALLING suppresses wp_not_installed()'s wp_die() so we can load WordPress
    // regardless of whether the setup wizard has been completed.
    define('WP_INSTALLING', true);
    require_once dirname(__FILE__, 3) . '/wp-load.php';
    if (($argv[1] ?? '') !== 'install' && !is_blog_installed()) {
        fwrite(STDERR, json_encode(['error' => 'WordPress is not installed yet.'], JSON_PRETTY_PRINT));
        exit(1);
    }
    switch ($argv[1] ?? '') {
        case 'users:list':
            $out = [];
            foreach (get_users() as $u) {
                $obj   = new WP_User($u->ID);
                $roles = array_values((array) $obj->roles);
                $out[] = [
                    'id' => (string) $u->ID,
                    'username' => $u->user_login,
                    'email' => $u->user_email,
                    'role' => $roles[0] ?? 'subscriber'
                ];
            }
            echo json_encode($out);
            break;

        case 'users:add': // users:add <login> <email> <password> <role>
            $role = $argv[5] ?? 'subscriber';
            if (! wp_roles()->is_role($role)) {
                panelalpha_fail("The site has no role '{$role}'. Roles: " . implode(', ', array_keys(wp_roles()->roles)) . '.');
            }
            $id = wp_create_user($argv[2], $argv[4], $argv[3]);
            if (is_wp_error($id)) {
                panelalpha_fail($id->get_error_message());
            }
            (new WP_User($id))->set_role($role);
            echo json_encode(['id' => (string) $id]);
            break;

        case 'users:delete': // users:delete <user_id> [<reassign_user_id>]
            require_once ABSPATH . 'wp-admin/includes/user.php';
            $deleteId = (int) $argv[2];
            if (panelalpha_is_last_administrator($deleteId)) {
                panelalpha_fail("User {$deleteId} is the site's last administrator. Make another user an administrator first.");
            }
            $reassign = panelalpha_reassign_target($deleteId, (int) ($argv[3] ?? 0));
            if ($reassign <= 0) {
                fwrite(STDERR, json_encode([
                    'error' => "No user to reassign the deleted user's content to. Pass a reassign user id.",
                ], JSON_PRETTY_PRINT));
                exit(1);
            }
            wp_delete_user($deleteId, $reassign);
            echo json_encode(['success' => true]);
            break;

        case 'users:reset-password': // users:reset-password <user_id> <password>
            wp_set_password($argv[3], (int) $argv[2]);
            echo json_encode(['success' => true]);
            break;

        case 'roles:list':
            $roles = array_keys(wp_roles()->roles);
            echo json_encode($roles);
            break;

        case 'users:sso': // users:sso <user_id>
            $userId = (int)$argv[2];
            $user = get_user_by( 'id', $userId );
            if ( ! $user ) {
                fwrite(STDERR, json_encode(['error' => 'User not found.']) . "\n");
                exit(1);
            }
            $expires = time() + 60;
		    $token   = (string) $expires . '_' . wp_generate_password( 64, false );
            update_user_meta( (int) $userId, 'panelalpha_sso', sha1( $token ) );
            echo json_encode(['url' => rtrim(get_option('siteurl'), '/') . '/?panelalpha_sso=' . $token]);
            break;

        case 'install': // install <url> <title> <admin_user> <admin_email> <admin_password>
            if (is_blog_installed()) {
                panelalpha_fail('WordPress is already installed. Add administrators as app users instead.');
            }
            $problem = panelalpha_install_admin_problem($argv[4], $argv[5]);
            if ($problem !== null) {
                panelalpha_fail($problem);
            }
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $installed = wp_install($argv[3], $argv[4], $argv[5], true, '', wp_slash($argv[6]));
            $adminId = $installed['user_id'] ?? null;
            if (is_wp_error($adminId) || ! get_user_by('id', (int) $adminId)) {
                panelalpha_fail('WordPress was installed, but it created no administrator'
                    . (is_wp_error($adminId) ? ': ' . $adminId->get_error_message() : '.'));
            }
            // Override whatever siteurl wp_install guessed with the URL we were given.
            update_option('siteurl', rtrim($argv[2], '/'));
            update_option('home', rtrim($argv[2], '/'));
            echo json_encode(['success' => true]);
            break;

        default:
            fwrite(STDERR, json_encode(['error' => 'Unknown action: ' . ($argv[1] ?? '')]) . "\n");
            exit(1);
    }
    exit(0);
}

// Every webserver the engine runs WordPress behind rewrites URLs: Apache and the LiteSpeed pair read .htaccess, nginx
// sends a missing path to index.php. WordPress only guesses that from the server's name and PHP's modules, and under
// PHP-FPM or WP-CLI it guesses wrong: it writes no rules to .htaccess and offers no pretty permalinks.
add_filter('got_rewrite', '__return_true');
add_filter('got_url_rewrite', '__return_true');

// Web mode: handle SSO token login on every request.
add_action('init', function () {
    if ( empty( $_REQUEST['panelalpha_sso'] )) {
        return;
    }
    $token = sanitize_text_field( wp_unslash( $_REQUEST['panelalpha_sso'] ) );
    $users = get_users(
        array(
            'meta_key'   => 'panelalpha_sso',
            'meta_value' => sha1( $token ),
            'number'     => 1,
            'fields'     => 'id',
        )
    );
    if ( empty( $users ) ) {
        return;
    }
    $userId = (int) $users[0];
    [$expires]   = explode( '_', $token );
    $expiresTime = (int) $expires;
    if ( time() > $expiresTime ) {
        delete_user_meta( $userId, 'panelalpha_sso' );
        return;
    }
    delete_user_meta( $userId, 'panelalpha_sso' );
    wp_set_current_user($userId);
    wp_set_auth_cookie($userId);
    wp_safe_redirect(user_admin_url());
    exit;
});
