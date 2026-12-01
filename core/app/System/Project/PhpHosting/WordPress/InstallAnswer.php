<?php

namespace App\System\Project\PhpHosting\WordPress;

/** `wp core is-installed`: WP-CLI exits 1 in silence for a database without the tables, and prints why WordPress could not load. */
final readonly class InstallAnswer
{
    private const int EXIT_INSTALLED = 0;

    private const int EXIT_NOT_INSTALLED = 1;

    /** WP-CLI's untranslated errors for a path without core or without its wp-config.php. */
    private const array NOTHING_TO_INSTALL = [Core::NO_CORE_MESSAGE, Core::NO_CONFIG_MESSAGE];

    private function __construct(
        public InstallState $state,
        public string $said = '',
    ) {}

    public static function from(WpCli $cli): self
    {
        try {
            $result = $cli->run(['core', 'is-installed']);
        } catch (WordPressNotFound $e) {
            return new self(InstallState::NotInstalled, $e->getMessage());
        } catch (\RuntimeException $e) {
            return new self(InstallState::NotAnswering, $e->getMessage());
        }

        return self::read($result['exit_code'], Core::output($result));
    }

    public function isInstalled(): bool
    {
        return $this->state === InstallState::Installed;
    }

    private static function read(int $exitCode, string $output): self
    {
        if ($exitCode === self::EXIT_INSTALLED) {
            return new self(InstallState::Installed);
        }
        $settled = $exitCode === self::EXIT_NOT_INSTALLED && self::saysNotInstalled($output);

        return new self($settled ? InstallState::NotInstalled : InstallState::NotAnswering, $output);
    }

    private static function saysNotInstalled(string $output): bool
    {
        foreach (self::NOTHING_TO_INSTALL as $message) {
            if (str_contains($output, $message)) {
                return true;
            }
        }

        return Core::withoutPhpDiagnostics($output) === '';
    }
}
