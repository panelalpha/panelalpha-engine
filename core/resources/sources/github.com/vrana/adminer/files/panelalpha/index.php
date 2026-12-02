<?php
// Adminer's entry point for a PanelAlpha project: the compiled single-file
// adminer.php plus one plugin. Adminer calls a global adminer_object() when it
// boots (adminer/include/bootstrap.inc.php), and a plugin is how upstream
// expects an installation to change what the login form asks for.
//
// Two things, and both are about the fact that this is somebody's preview
// rather than a database admin's own machine:
//
//   1. The login form opens on the database the engine gave the project.
//      Server and Database are filled in from DB_HOST / DB_DATABASE and are
//      read-only, so the visitor types the username and the password and
//      nothing else. Without them the Server field is empty and a visitor has
//      nothing to connect to.
//   2. credentials() pins the server to DB_HOST. The posted form is not
//      trusted with it: Adminer would otherwise let any visitor point it at any
//      host the account can route to and read the error back, which is a
//      scanner on a public page. The field is shown so the visitor can see
//      where they are connected, not to be changed.

function adminer_object(): Adminer\Adminer
{
    final class PanelAlphaAdminer extends Adminer\Adminer
    {
        /** The database server the engine provisioned, as DB_HOST spells it. */
        public static function panelAlphaServer(): string
        {
            $host = (string) getenv('DB_HOST');

            return $host !== '' ? $host : 'localhost';
        }

        /** The project's own database; empty when the engine provisioned none. */
        public static function panelAlphaDatabase(): string
        {
            return (string) getenv('DB_DATABASE');
        }

        /**
         * The server of the connection Adminer actually opens, whatever the
         * login form posted, so the field above cannot redirect the session.
         *
         * @return array{string, string, string}
         */
        public function credentials()
        {
            [$server, $username, $password] = parent::credentials();

            return [self::panelAlphaServer(), $username, $password];
        }

        /** Prefills the two fields this project has one answer to. */
        public function loginFormField($name, $heading, $value)
        {
            if ($name === 'server') {
                $value = "<input name='auth[server]' value='" . Adminer\h(self::panelAlphaServer())
                    . "' readonly autocapitalize='off'>";
            } elseif ($name === 'db') {
                $value = "<input name='auth[db]' value='" . Adminer\h(self::panelAlphaDatabase())
                    . "' readonly autocapitalize='off'>";
            }

            return parent::loginFormField($name, $heading, $value);
        }
    }

    return new PanelAlphaAdminer;
}

require __DIR__ . '/adminer.php';
