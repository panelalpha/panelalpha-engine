<?php

namespace Tests\Integration\Mcp;

use App\Console\Commands\Mcp\GenerateApiToolsCommand;
use App\Mcp\Tools\Api\ApiTool;
use App\Mcp\Tools\Api\FTPAccounts\FtpAccountCreateTool;
use App\Mcp\Tools\Api\FTPAccounts\FtpAccountDeleteTool;
use App\Mcp\Tools\Api\FTPAccounts\FtpAccountUpdateTool;
use App\Mcp\Tools\Api\SFTPAccounts\SftpAccountCreateTool;
use App\Mcp\Tools\Api\SFTPAccounts\SftpAccountDeleteTool;
use App\Mcp\Tools\Api\SFTPAccounts\SftpAccountUpdateTool;
use App\Mcp\Tools\Api\SFTPAccounts\SftpSessionKillTool;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * An FTP account is `user` on every FTP tool and an SFTP account is
 * `sftp_username` on every SFTP tool -- the names their create tools already
 * used. Delete, update and kill-sessions spelled them `ftpUser`/`sftpUser`
 * after the API's path parameters, so those spellings stay accepted as
 * aliases: a client written against the old schema still works, while the
 * advertised schema shows one name per thing.
 */
class ApiToolArgumentAliasesTest extends TestCase
{
    /** What the stubbed endpoints were called with. */
    private static array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$calls = [];

        foreach ([
            ['put', '/api/projects/{username}/ftp-accounts/{ftpUser}'],
            ['delete', '/api/projects/{username}/ftp-accounts/{ftpUser}'],
            ['put', '/api/projects/{username}/sftp-accounts/{sftpUser}'],
            ['delete', '/api/projects/{username}/sftp-accounts/{sftpUser}'],
            ['post', '/api/projects/{username}/sftp-accounts/{sftpUser}/kill-sessions'],
        ] as [$verb, $uri]) {
            Route::{$verb}($uri, static function (HttpRequest $r) {
                self::$calls[] = [
                    'account' => $r->route('ftpUser') ?? $r->route('sftpUser'),
                    'body' => $r->all(),
                ];

                return response()->json(['account' => $r->route('ftpUser') ?? $r->route('sftpUser')]);
            });
        }
    }

    /**
     * @return iterable<string, array{0: class-string<ApiTool>, 1: string, 2: string}>
     */
    public static function accountTools(): iterable
    {
        yield 'ftp create' => [FtpAccountCreateTool::class, 'user', 'ftpUser'];
        yield 'ftp delete' => [FtpAccountDeleteTool::class, 'user', 'ftpUser'];
        yield 'ftp update' => [FtpAccountUpdateTool::class, 'user', 'ftpUser'];
        yield 'sftp create' => [SftpAccountCreateTool::class, 'sftp_username', 'sftpUser'];
        yield 'sftp delete' => [SftpAccountDeleteTool::class, 'sftp_username', 'sftpUser'];
        yield 'sftp update' => [SftpAccountUpdateTool::class, 'sftp_username', 'sftpUser'];
        yield 'sftp session kill' => [SftpSessionKillTool::class, 'sftp_username', 'sftpUser'];
    }

    /**
     * The tool the alias belongs to, by the API operation it calls, for the
     * dispatch tests below.
     *
     * @return iterable<string, array{0: class-string<ApiTool>, 1: string, 2: array<string, mixed>, 3: array<string, mixed>}>
     */
    public static function aliasedCalls(): iterable
    {
        yield 'ftp delete, old name' => [FtpAccountDeleteTool::class, 'ftpUser', ['name' => 'proj', 'confirm' => true, 'ftpUser' => 'backup'], ['account' => 'backup', 'body' => []]];
        yield 'ftp delete, new name' => [FtpAccountDeleteTool::class, 'ftpUser', ['name' => 'proj', 'confirm' => true, 'user' => 'backup'], ['account' => 'backup', 'body' => []]];
        yield 'ftp update, old name with a body' => [FtpAccountUpdateTool::class, 'ftpUser', ['name' => 'proj', 'ftpUser' => 'backup', 'quota' => 50], ['account' => 'backup', 'body' => ['quota' => 50]]];
        yield 'sftp delete, old name' => [SftpAccountDeleteTool::class, 'sftpUser', ['name' => 'proj', 'confirm' => true, 'sftpUser' => 'proj_backup'], ['account' => 'proj_backup', 'body' => []]];
        yield 'sftp delete, new name' => [SftpAccountDeleteTool::class, 'sftpUser', ['name' => 'proj', 'confirm' => true, 'sftp_username' => 'proj_backup'], ['account' => 'proj_backup', 'body' => []]];
        yield 'sftp update, old name' => [SftpAccountUpdateTool::class, 'sftpUser', ['name' => 'proj', 'sftpUser' => 'proj_backup', 'auth_method' => 'password'], ['account' => 'proj_backup', 'body' => ['auth_method' => 'password']]];
        yield 'sftp session kill, old name' => [SftpSessionKillTool::class, 'sftpUser', ['name' => 'proj', 'sftpUser' => 'proj_backup'], ['account' => 'proj_backup', 'body' => []]];
    }

    /**
     * @param  class-string<ApiTool>  $class
     */
    #[DataProvider('accountTools')]
    public function test_every_account_tool_takes_the_create_tools_name(string $class, string $argument, string $oldName): void
    {
        $schema = (new $class)->toArray()['inputSchema'];

        $this->assertArrayHasKey($argument, $schema['properties']);
        $this->assertContains($argument, $schema['required']);
        $this->assertArrayNotHasKey($oldName, $schema['properties'], "{$class} still advertises the old name");
    }

    /**
     * @param  class-string<ApiTool>  $class
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('aliasedCalls')]
    public function test_an_old_name_reaches_the_api_as_the_argument_that_replaced_it(string $class, string $oldName, array $arguments, array $expected): void
    {
        $response = (new $class)->handle(new Request($arguments));

        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertSame([$expected], self::$calls);
    }

    /** A wrong value under the old name is the new argument's mistake, said so. */
    public function test_an_alias_value_is_validated_under_the_argument_that_replaced_it(): void
    {
        $body = $this->refusal(new FtpAccountDeleteTool, ['name' => 'proj', 'confirm' => true, 'ftpUser' => ['backup']]);

        $this->assertSame(422, $body['status']);
        $this->assertSame(['The user must be a string.'], $body['data']['errors']['user']);
        $this->assertSame('user', $body['data']['problems'][0]['field']);
        $this->assertSame('user_string', $body['data']['problems'][0]['code']);
        $this->assertSame([], self::$calls);

        $body = $this->refusal(new SftpSessionKillTool, ['name' => 'proj', 'sftpUser' => ['backup']]);

        $this->assertSame(['The sftp username must be a string.'], $body['data']['errors']['sftp_username']);
        $this->assertSame('sftp_username_string', $body['data']['problems'][0]['code']);
        $this->assertSame([], self::$calls);
    }

    /** Two values for one account cannot be told apart, so neither is guessed at. */
    public function test_a_call_sending_both_names_is_refused(): void
    {
        $body = $this->refusal(new FtpAccountDeleteTool, ['name' => 'proj', 'confirm' => true, 'user' => 'a', 'ftpUser' => 'b']);

        $this->assertSame(
            ['`ftpUser` is an old name for `user`. Send one of them, not both.'],
            $body['data']['errors']['user']
        );
        $this->assertSame('user_alias_conflict', $body['data']['problems'][0]['code']);
        $this->assertSame([], self::$calls);
    }

    /**
     * An alias is never advertised, names an argument the tool has, and is
     * only ever the old spelling of one: nothing is accepted globally, so
     * `username` on a tool that takes `name` stays an unknown argument.
     */
    public function test_aliases_are_unadvertised_and_name_a_real_argument(): void
    {
        /** @var array<int, class-string<ApiTool>> $classes */
        $classes = require app_path('Mcp/Tools/Api/generated-tools.php');

        foreach ($classes as $class) {
            $tool = new $class;
            $properties = (array) ($tool->toArray()['inputSchema']['properties'] ?? []);

            foreach ($this->invoke($tool, 'argumentAliases') as $alias => $argument) {
                $this->assertArrayNotHasKey($alias, $properties, "{$tool->name()} advertises its alias `{$alias}`");
                $this->assertArrayHasKey($argument, $properties, "{$tool->name()} aliases `{$alias}` onto `{$argument}`, which it does not take");
            }
        }
    }

    /** Every legacy name is declared, renamed, and maps to the argument the rename gave it. */
    public function test_every_legacy_name_aliases_the_argument_the_rename_made(): void
    {
        /** @var array<int, class-string<ApiTool>> $classes */
        $classes = require app_path('Mcp/Tools/Api/generated-tools.php');

        $byOperation = [];
        foreach ($classes as $class) {
            $tool = new $class;
            $byOperation[$tool->operationKey()] = $tool;
        }

        foreach (GenerateApiToolsCommand::LEGACY_ARGUMENT_NAMES as $operation => $apiNames) {
            $this->assertArrayHasKey($operation, $byOperation, "LEGACY_ARGUMENT_NAMES names {$operation}, which no tool calls");

            $tool = $byOperation[$operation];
            $aliases = $this->invoke($tool, 'argumentAliases');

            foreach ($apiNames as $apiName) {
                $this->assertArrayHasKey($apiName, $aliases, "{$tool->name()} does not accept `{$apiName}`");
                $this->assertSame($this->invoke($tool, 'argument', $apiName), $aliases[$apiName]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function refusal(ApiTool $tool, array $arguments): array
    {
        $response = $tool->handle(new Request($arguments));

        $this->assertTrue($response->isError(), 'expected the call to be refused');

        return json_decode((string) $response->content(), true);
    }

    private function invoke(ApiTool $tool, string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod($tool, $method))->invoke($tool, ...$args);
    }
}
