<?php

namespace Tests\Integration\System\Webserver;

use App\Lib\Domains\NamingZones;
use App\System\Services\Webserver\CookieScope;
use App\System\Services\Webserver\LiteSpeedPhpCookieIsolation;
use Illuminate\Filesystem\Filesystem;
use PanelAlpha\CookieIsolation;
use Tests\TestCase;

/**
 * The functions the LiteSpeed prepend runs in the account's PHP: they decide a cookie and a request as the nginx rules
 * do, and find the prepend the project itself asked for.
 */
class PhpCookieIsolationPrependTest extends TestCase
{
    private const string NAME = 'shop-4f2a.panelalpha.online';

    /** @var array<string, mixed> */
    private array $globals = [];

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once LiteSpeedPhpCookieIsolation::libraryPath();
        $this->globals = ['cookie' => $_COOKIE, 'server' => $_SERVER, 'request' => $_REQUEST, 'get' => $_GET, 'post' => $_POST];
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->globals['cookie'];
        $_SERVER = $this->globals['server'];
        $_REQUEST = $this->globals['request'];
        $_GET = $this->globals['get'];
        $_POST = $this->globals['post'];
        if ($this->dir !== '') {
            (new Filesystem)->deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    public function test_a_shared_parent_is_narrowed_to_the_host_as_the_nginx_filter_writes_it(): void
    {
        $cases = [
            'sid=1; Path=/; Domain=.panelalpha.online; HttpOnly' => 'sid=1; Path=/; Domain='.self::NAME.'; HttpOnly',
            'sid=1; domain=PanelAlpha.Online' => 'sid=1; Domain='.self::NAME,
            'sid=1; Domain="panelalpha.online"; Secure' => 'sid=1; Domain='.self::NAME.'; Secure',
            'sid=1; Domain = panelalpha.online ; SameSite=Lax' => 'sid=1; Domain='.self::NAME.'; SameSite=Lax',
        ];
        foreach ($cases as $sent => $narrowed) {
            $this->assertSame($narrowed, CookieIsolation\scopedSetCookie($sent, $this->sharedParents(), self::NAME), $sent);
        }
    }

    public function test_the_projects_own_name_and_an_unrelated_domain_are_kept(): void
    {
        foreach ([
            'sid=1; Domain='.self::NAME.'; Path=/',
            'sid=1; Domain=.'.self::NAME,
            'sid=1; Domain=example.org; Path=/',
            'sid=1; Domain=evil.panelalpha.online',
            'sid=1; Path=/; HttpOnly',
        ] as $cookie) {
            $this->assertSame($cookie, CookieIsolation\scopedSetCookie($cookie, $this->sharedParents(), self::NAME), $cookie);
        }
    }

    public function test_without_a_host_the_shared_domain_is_dropped(): void
    {
        $this->assertSame('sid=1; Path=/', CookieIsolation\scopedSetCookie('sid=1; Domain=.panelalpha.online; Path=/', $this->sharedParents(), ''));
    }

    public function test_only_the_set_cookie_lines_of_a_response_are_read(): void
    {
        $this->assertSame(
            ['a=1; Domain=.panelalpha.online', 'b=2'],
            CookieIsolation\setCookieValues(['Content-Type: text/html', 'Set-Cookie: a=1; Domain=.panelalpha.online', 'set-cookie:b=2']),
        );
    }

    public function test_the_host_is_read_as_nginx_reads_it(): void
    {
        $this->assertSame(self::NAME, CookieIsolation\requestHost(['HTTP_HOST' => 'Shop-4F2A.PanelAlpha.Online:8443']));
        $this->assertSame('', CookieIsolation\requestHost(['HTTP_HOST' => 'x; Domain=evil']));
        $this->assertSame('', CookieIsolation\requestHost([]));
    }

    public function test_a_neighbours_request_is_one_the_nginx_pattern_matches(): void
    {
        $scope = LiteSpeedPhpCookieIsolation::scopeData($this->scope());
        $neighbour = fn (array $server): bool => CookieIsolation\isNeighbourRequest($server, (string) $scope['exposed'], (string) $scope['neighbour']);

        $this->assertTrue($neighbour($this->request('cors', 'POST', ['HTTP_ORIGIN' => 'https://evil.panelalpha.online'])));
        $this->assertTrue($neighbour($this->request('no-cors', 'GET', ['HTTP_REFERER' => 'https://evil.panelalpha.online/x'])));
        $this->assertTrue($neighbour($this->request('navigate', 'POST', ['HTTP_ORIGIN' => 'https://evil.panelalpha.online'])));
        $this->assertTrue($neighbour($this->request('cors', 'POST', ['HTTP_ORIGIN' => 'null', 'HTTP_REFERER' => 'https://evil.panelalpha.online/'])));
        $this->assertTrue($neighbour($this->request('cors', 'POST', [])));

        $this->assertFalse($neighbour($this->request('navigate', 'GET', ['HTTP_REFERER' => 'https://evil.panelalpha.online/'])));
        $this->assertFalse($neighbour($this->request('cors', 'POST', ['HTTP_ORIGIN' => 'https://SHOP.example.com'])));
        $this->assertFalse($neighbour($this->request('cors', 'POST', ['HTTP_REFERER' => 'https://'.self::NAME.':8443/page'])));
        $this->assertFalse($neighbour(['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_SEC_FETCH_MODE' => 'cors', 'REQUEST_METHOD' => 'POST', 'HTTP_HOST' => self::NAME]));
        $this->assertFalse($neighbour(['HTTP_SEC_FETCH_SITE' => 'same-site', 'HTTP_SEC_FETCH_MODE' => 'cors', 'REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'shop.example.com']));
    }

    public function test_the_fields_are_the_string_nginx_builds(): void
    {
        $this->assertSame(
            '1|same-site|cors|POST|evil.panelalpha.online',
            CookieIsolation\requestFields(
                $this->request('cors', 'POST', ['HTTP_REFERER' => 'https://other.panelalpha.online/', 'HTTP_ORIGIN' => 'https://evil.panelalpha.online']),
                (string) LiteSpeedPhpCookieIsolation::scopeData($this->scope())['exposed'],
            ),
        );
    }

    public function test_a_neighbours_request_reaches_the_application_without_cookies(): void
    {
        $_GET = ['page' => '2'];
        $_POST = ['comment' => 'hi'];
        $_COOKIE = ['PHPSESSID' => 'victim', 'page' => 'from-cookie'];
        $_SERVER['HTTP_COOKIE'] = 'PHPSESSID=victim; page=from-cookie';
        $_REQUEST = ['page' => 'from-cookie', 'comment' => 'hi', 'PHPSESSID' => 'victim'];

        CookieIsolation\clearRequestCookies('GPC');

        $this->assertSame([], $_COOKIE);
        $this->assertSame('', $_SERVER['HTTP_COOKIE']);
        $this->assertSame(['page' => '2', 'comment' => 'hi'], $_REQUEST);
    }

    public function test_a_request_order_without_cookies_leaves_request_alone(): void
    {
        $_REQUEST = ['page' => '2'];
        $_COOKIE = ['PHPSESSID' => 'victim'];

        CookieIsolation\clearRequestCookies('GP');

        $this->assertSame([], $_COOKIE);
        $this->assertSame(['page' => '2'], $_REQUEST);
    }

    public function test_the_per_directory_ini_files_are_read_from_the_document_root_down(): void
    {
        $this->assertSame(
            ['/home/shop/site', '/home/shop/site/wp-admin', '/home/shop/site/wp-admin/x'],
            CookieIsolation\perDirectoryDirs('/home/shop/site/', '/home/shop/site/wp-admin/x/index.php'),
        );
        $this->assertSame(['/home/shop/site'], CookieIsolation\perDirectoryDirs('/home/shop/site', '/home/shop/site/index.php'));
        $this->assertSame(['/home/shop/other'], CookieIsolation\perDirectoryDirs('/home/shop/site', '/home/shop/other/index.php'));
        $this->assertSame(['/home/shop/site-2'], CookieIsolation\perDirectoryDirs('/home/shop/site', '/home/shop/site-2/index.php'));
    }

    public function test_the_projects_own_prepend_is_found_and_chained(): void
    {
        $root = $this->tree();
        $waf = $root.'/wordfence-waf.php';
        $deep = $root.'/sub/deep.php';
        file_put_contents($waf, '<?php');
        file_put_contents($deep, '<?php');
        file_put_contents($root.'/.htaccess', "<IfModule LiteSpeed>\nphp_value auto_prepend_file '{$waf}'\n</IfModule>\n");
        $dirs = [$root, $root.'/sub'];

        $this->assertSame($waf, CookieIsolation\htaccessPrepend($dirs));
        $this->assertNull(CookieIsolation\userIniPrepend($dirs, '.user.ini'));
        $this->assertSame($waf, CookieIsolation\chosenPrepend(null, CookieIsolation\htaccessPrepend($dirs), null, __FILE__));

        file_put_contents($root.'/sub/.user.ini', "auto_prepend_file = \"{$deep}\"\n");
        $this->assertSame($deep, CookieIsolation\userIniPrepend($dirs, '.user.ini'));
        $this->assertSame($deep, CookieIsolation\chosenPrepend($deep, $waf, null, __FILE__));
    }

    public function test_php_ini_is_chained_only_when_no_directory_sets_one(): void
    {
        $root = $this->tree();
        $global = $root.'/global.php';
        file_put_contents($global, '<?php');

        $this->assertSame($global, CookieIsolation\chosenPrepend(null, null, $global, __FILE__));
        $this->assertNull(CookieIsolation\chosenPrepend('', null, $global, __FILE__), 'a .user.ini that clears it wins');
        $this->assertSame('', CookieIsolation\htaccessPrepend($this->htaccessSaying($root, 'php_value auto_prepend_file none')));
    }

    public function test_nothing_is_chained_that_is_missing_or_the_prepend_itself(): void
    {
        $this->assertNull(CookieIsolation\chosenPrepend('/nowhere/waf.php', null, null, __FILE__));
        $this->assertNull(CookieIsolation\chosenPrepend(null, null, __FILE__, __FILE__));
        $this->assertNull(CookieIsolation\chosenPrepend(null, null, null, __FILE__));
    }

    /** @return list<string> */
    private function sharedParents(): array
    {
        return $this->scope()->sharedParents;
    }

    private function scope(): CookieScope
    {
        return CookieScope::of(
            NamingZones::of(['panelalpha.online', 'panelalpha.direct', 'sites.example.com']),
            [self::NAME],
            [self::NAME, 'shop.example.com'],
            false,
        );
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function request(string $mode, string $method, array $headers): array
    {
        return [
            'HTTP_HOST' => self::NAME,
            'HTTP_SEC_FETCH_SITE' => 'same-site',
            'HTTP_SEC_FETCH_MODE' => $mode,
            'REQUEST_METHOD' => $method,
            ...$headers,
        ];
    }

    private function tree(): string
    {
        $this->dir = sys_get_temp_dir().'/pa-prepend-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/sub', 0777, true);

        return $this->dir;
    }

    /** @return list<string> */
    private function htaccessSaying(string $root, string $line): array
    {
        file_put_contents($root.'/.htaccess', $line."\n");

        return [$root];
    }
}
