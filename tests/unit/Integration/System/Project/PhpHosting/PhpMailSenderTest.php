<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\PhpErrorLogConfig;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The envelope sender of a site's mail(): msmtp's --read-envelope-from sent nothing for a message without a From
 * header and refused a -f, so only wp_mail() and a script that wrote its own From header could send.
 */
class PhpMailSenderTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();

        $this->root = sys_get_temp_dir() . '/pa-php-mail-sender-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/engine/templates/user/default/project/php', 0777, true);
        file_put_contents($this->root . '/engine/templates/user/default/project/php/versions-available', "8.3\n");
        $this->writeMsmtp();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_mail_without_a_from_header_leaves_as_the_account_sender(): void
    {
        $this->assertSame(['sent' => true, 'envelope' => 'account'], $this->mail(''));
    }

    public function test_a_from_header_is_the_envelope_sender(): void
    {
        $this->assertSame(['sent' => true, 'envelope' => 'wordpress@shop.example'], $this->mail('From: WordPress <wordpress@shop.example>'));
        $this->assertSame(['sent' => true, 'envelope' => 'me@shop.example'], $this->mail("X-Mailer: test\r\nfrom: me@shop.example"));
    }

    public function test_a_from_in_the_body_is_not_a_header(): void
    {
        $this->assertSame(['sent' => true, 'envelope' => 'account'], $this->mail('', "Hello\nFrom: someone@else.example\n"));
    }

    /** PHPMailer passes its Sender this way, and mail()'s fifth argument is the documented one. */
    public function test_a_sender_given_with_f_is_the_envelope_sender(): void
    {
        $this->assertSame(['sent' => true, 'envelope' => 'bounce@shop.example'], $this->mail('', 'Hello', '-fbounce@shop.example'));
        $this->assertSame(['sent' => true, 'envelope' => 'bounce@shop.example'], $this->mail('From: me@shop.example', 'Hello', '-fbounce@shop.example'));
    }

    public function test_the_message_reaches_msmtp_whole_and_leaves_no_file_behind(): void
    {
        $tmp = $this->root . '/tmp';
        mkdir($tmp);

        $this->mail("From: me@shop.example\r\nX-Long: a\r\n folded", "line 1\n\nline 3", '', ['TMPDIR' => $tmp]);

        $message = (string) file_get_contents($this->root . '/message');
        $this->assertStringContainsString("Subject: hi\r\n", $message);
        $this->assertStringContainsString("X-Long: a\r\n folded\r\n", $message);
        $this->assertStringContainsString("line 1\n\nline 3", $message);
        $this->assertSame([], array_values(array_diff((array) scandir($tmp), ['.', '..'])));
    }

    public function test_an_existing_project_gets_the_line_that_replaced_the_engine_s_earlier_one(): void
    {
        $ini = $this->root . '/engine/users/alice/php/8.3/default.ini';
        mkdir(dirname($ini), 0777, true);
        file_put_contents($ini, "max_execution_time = 600\nsendmail_path = \"/usr/sbin/sendmail -t -i --read-envelope-from\"\n");

        (new PhpErrorLogConfig())->apply($this->project($this->makeUser('alice', ['template' => 'default'])));
        (new PhpErrorLogConfig())->apply($this->project(User::findByUsernameOrFail('alice')));

        $written = (string) file_get_contents($ini);
        $this->assertSame(1, substr_count($written, 'sendmail_path'));
        $this->assertStringContainsString("\n" . PhpErrorLogConfig::SENDMAIL_PATH_LINE . "\n", $written);
    }

    public function test_msmtp_sends_mail_that_names_no_sender_from_the_project_s_main_domain(): void
    {
        $msmtprc = $this->msmtprc("defaults\nauth           off\ntls            off\naccount default\nhost host.docker.internal\nport 25\nfrom no-reply@localhost\n");
        $inode = fileinode($msmtprc);
        $user = $this->makeUser('alice', ['template' => 'default']);
        $this->makeMainDomain($user, 'Shop.Example');

        (new PhpErrorLogConfig())->apply($this->project($user));

        $this->assertSame("defaults\nauth           off\ntls            off\naccount default\nhost host.docker.internal\nport 25\nfrom no-reply@shop.example\n", file_get_contents($msmtprc));
        clearstatcache();
        $this->assertSame($inode, fileinode($msmtprc), 'the container mounts the file itself, so it is rewritten in place');
    }

    public function test_the_sender_follows_the_main_domain_and_a_project_without_one_keeps_the_shipped_one(): void
    {
        $msmtprc = $this->msmtprc("account default\nfrom no-reply@localhost\n");
        $user = $this->makeUser('alice', ['template' => 'default']);

        (new PhpErrorLogConfig())->apply($this->project($user));
        $this->assertSame("account default\nfrom no-reply@localhost\n", file_get_contents($msmtprc));

        $domain = $this->makeMainDomain($user, 'old.example');
        (new PhpErrorLogConfig())->apply($this->project($user));
        $domain->update(['domain' => 'new.example']);
        (new PhpErrorLogConfig())->apply($this->project($user));

        $this->assertSame("account default\nfrom no-reply@new.example\n", file_get_contents($msmtprc));
    }

    /**
     * A new project's main domain is its generated name under panelalpha.direct, which the relay refuses as a sender, so
     * mail() without a sender failed with 550 on every new project.
     */
    public function test_a_main_domain_under_a_shared_zone_sends_from_another_of_the_projects_names(): void
    {
        $msmtprc = $this->msmtprc("account default\nfrom no-reply@localhost\n");
        $user = $this->makeUser('alice', ['template' => 'default']);
        $this->makeMainDomain($user, 'alice.host.panelalpha.direct');

        (new PhpErrorLogConfig())->apply($this->project($user));
        $this->assertSame("account default\nfrom no-reply@alice.host.panelalpha.direct\n", file_get_contents($msmtprc), 'nothing better yet');

        Domain::create(['user_id' => $user->id, 'domain' => 'own.example', 'type' => 'addon', 'details' => []]);
        (new PhpErrorLogConfig())->apply($this->project($user));

        $this->assertSame("account default\nfrom no-reply@own.example\n", file_get_contents($msmtprc));
    }

    /** The sender was written only at creation and by a PHP config refresh, so a rename or main switch left the old one. */
    public function test_the_sender_follows_the_projects_domains_when_they_change(): void
    {
        $msmtprc = $this->msmtprc("account default\nfrom no-reply@old.example\n");
        $user = $this->makeUser('alice', ['template' => 'default']);
        $domain = $this->makeMainDomain($user, 'old.example');
        $this->project($user);
        $domain->update(['domain' => 'renamed.example']);

        PhpErrorLogConfig::followDomains($user);

        $this->assertSame("account default\nfrom no-reply@renamed.example\n", file_get_contents($msmtprc));
    }

    public function test_a_sender_the_engine_did_not_write_is_kept(): void
    {
        $msmtprc = $this->msmtprc("account default\nfrom postmaster@relay.example\n");
        $user = $this->makeUser('alice', ['template' => 'default']);
        $this->makeMainDomain($user, 'shop.example');

        (new PhpErrorLogConfig())->apply($this->project($user));

        $this->assertSame("account default\nfrom postmaster@relay.example\n", file_get_contents($msmtprc));
    }

    /**
     * mail() through the shipped sendmail_path, read by PHP's own ini parser, with msmtp replaced by one that answers
     * as msmtp 1.8.23 does: --read-envelope-from takes the From header and refuses a message without one, and -f.
     *
     * @param  array<string, string>  $env
     * @return array{sent: bool, envelope: string}
     */
    private function mail(string $headers, string $body = 'Hello', string $params = '', array $env = []): array
    {
        @unlink($this->root . '/envelope');
        $ini = $this->root . '/php.ini';
        file_put_contents($ini, str_replace('/usr/sbin/sendmail', $this->root . '/msmtp', PhpErrorLogConfig::SENDMAIL_PATH_LINE) . "\n");
        $code = 'echo json_encode(mail("to@example.test", "hi", ' . var_export($body, true) . ', ' . var_export($headers, true) . ', ' . var_export($params, true) . '));';

        $process = new Process([PHP_BINARY, '-n', '-c', $ini, '-r', $code], null, ['OUT' => $this->root, ...$env]);
        $process->mustRun();

        return [
            'sent' => json_decode(trim($process->getOutput()), true),
            'envelope' => trim((string) @file_get_contents($this->root . '/envelope')),
        ];
    }

    private function writeMsmtp(): void
    {
        $script = <<<'SH'
            #!/bin/sh
            read_from=0; from=
            for a; do
              case $a in
                --read-envelope-from) read_from=1 ;;
                -f*) from=${a#-f} ;;
              esac
            done
            if [ $read_from = 1 ] && [ -n "$from" ]; then
              echo 'sendmail: cannot use both --from and --read-envelope-from' >&2; exit 64
            fi
            cat > "$OUT/message"
            if [ $read_from = 1 ]; then
              from=$(sed '/^\r*$/q' "$OUT/message" | sed -n 's/^[Ff][Rr][Oo][Mm]:[[:space:]]*//p' | tr -d '\r' | sed 's/.*<\(.*\)>.*/\1/')
              if [ -z "$from" ]; then
                echo 'sendmail: account default from /etc/msmtprc: envelope-from address is missing' >&2; exit 78
              fi
            fi
            echo "${from:-account}" > "$OUT/envelope"
            SH;
        file_put_contents($this->root . '/msmtp', $script . "\n");
        chmod($this->root . '/msmtp', 0755);
    }

    private function msmtprc(string $contents): string
    {
        $path = $this->root . '/engine/users/alice/msmtp/msmtprc';
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, $contents);

        return $path;
    }

    private function project(User $user): PhpHosting
    {
        $system = new class ($this->root) extends System {
            public function __construct(private string $root)
            {
            }

            public function engineDirPath(): string
            {
                return $this->root . '/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root . '/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return new Process(['true']);
            }
        };

        $this->app->instance(System::class, $system);
        $project = (new ProjectAggregate($system, $user))->runtime();
        $this->assertInstanceOf(PhpHosting::class, $project);

        return $project;
    }
}
