<?php

namespace Tests\Unit\Deploy;

use Tests\Support\TestNetwork;
use App\Lib\Deploy\Compose\ComposePlaceholders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class ComposePlaceholdersTest extends TestCase
{
    private const SEED = 'test-seed-not-a-real-app-key';

    /** The compose file docmost ships in its repository, verbatim. */
    private function docmostCompose(): array
    {
        return Yaml::parse(<<<'YAML'
services:
  docmost:
    image: docmost/docmost:latest
    depends_on:
      - db
      - redis
    environment:
      APP_URL: 'http://localhost:3000'
      APP_SECRET: 'REPLACE_WITH_LONG_SECRET'
      DATABASE_URL: 'postgresql://docmost:STRONG_DB_PASSWORD@db:5432/docmost?schema=public'
      REDIS_URL: 'redis://redis:6379'
    ports:
      - "3000:3000"
  db:
    image: postgres:18
    environment:
      POSTGRES_DB: docmost
      POSTGRES_USER: docmost
      POSTGRES_PASSWORD: STRONG_DB_PASSWORD
  redis:
    image: redis:8
YAML);
    }

    public function test_it_fills_the_placeholder_secret_the_app_validates(): void
    {
        $result = ComposePlaceholders::fill($this->docmostCompose(), self::SEED);
        $secret = $result['compose']['services']['docmost']['environment']['APP_SECRET'];

        $this->assertNotSame('REPLACE_WITH_LONG_SECRET', $secret);
        $this->assertGreaterThanOrEqual(32, strlen($secret));
        $this->assertMatchesRegularExpression('/^[0-9a-f]+$/', $secret);
        $this->assertContains('APP_SECRET', $result['secrets']);
    }

    public function test_the_database_password_stays_the_same_on_both_sides(): void
    {
        $services = ComposePlaceholders::fill($this->docmostCompose(), self::SEED)['compose']['services'];
        $password = $services['db']['environment']['POSTGRES_PASSWORD'];
        $url = $services['docmost']['environment']['DATABASE_URL'];

        $this->assertNotSame('STRONG_DB_PASSWORD', $password);
        $this->assertStringNotContainsString('STRONG_DB_PASSWORD', $url);
        $this->assertSame(
            'postgresql://docmost:' . $password . '@db:5432/docmost?schema=public',
            $url
        );
    }

    public function test_the_app_secret_and_the_database_password_are_different(): void
    {
        $services = ComposePlaceholders::fill($this->docmostCompose(), self::SEED)['compose']['services'];

        $this->assertNotSame(
            $services['docmost']['environment']['APP_SECRET'],
            $services['db']['environment']['POSTGRES_PASSWORD']
        );
    }

    public function test_generated_values_are_stable_across_rebuilds(): void
    {
        $first = ComposePlaceholders::fill($this->docmostCompose(), self::SEED)['compose'];
        $second = ComposePlaceholders::fill($this->docmostCompose(), self::SEED)['compose'];

        $this->assertSame($first, $second);
    }

    public function test_generated_values_differ_between_accounts(): void
    {
        $a = ComposePlaceholders::fill($this->docmostCompose(), 'account-a')['compose'];
        $b = ComposePlaceholders::fill($this->docmostCompose(), 'account-b')['compose'];

        $this->assertNotSame(
            $a['services']['docmost']['environment']['APP_SECRET'],
            $b['services']['docmost']['environment']['APP_SECRET']
        );
    }

    public function test_it_points_the_app_url_at_the_public_address(): void
    {
        $result = ComposePlaceholders::fill(
            $this->docmostCompose(),
            self::SEED,
            'https://notes.apps.example.test/'
        );

        $this->assertSame(
            'https://notes.apps.example.test',
            $result['compose']['services']['docmost']['environment']['APP_URL']
        );
        $this->assertContains('APP_URL', $result['urls']);
    }

    public function test_it_leaves_service_to_service_urls_alone(): void
    {
        $result = ComposePlaceholders::fill(
            $this->docmostCompose(),
            self::SEED,
            'https://docmost.example.test'
        );

        $this->assertSame(
            'redis://redis:6379',
            $result['compose']['services']['docmost']['environment']['REDIS_URL']
        );
    }

    public function test_it_does_not_rewrite_upstash_style_localhost_rest_urls(): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'APP_URL' => 'http://localhost:3000',
            'UPSTASH_REDIS_REST_URL' => 'http://localhost:8079',
        ]]]];

        $result = ComposePlaceholders::fill($compose, self::SEED, 'https://app.example.test');
        $env = $result['compose']['services']['app']['environment'];

        $this->assertSame('https://app.example.test', $env['APP_URL']);
        $this->assertSame('http://localhost:8079', $env['UPSTASH_REDIS_REST_URL']);
    }

    /** A localhost placeholder is rewritten on any port, not just an allowlist. */
    public function test_it_rewrites_a_localhost_url_on_a_non_allowlisted_port(): void
    {
        $compose = ['services' => ['fittrackee' => ['environment' => [
            'UI_URL' => 'http://localhost:5000',
        ]]]];

        $result = ComposePlaceholders::fill($compose, self::SEED, 'https://fittrackee.example.test');
        $env = $result['compose']['services']['fittrackee']['environment'];

        $this->assertSame('https://fittrackee.example.test', $env['UI_URL']);
        $this->assertContains('UI_URL', $result['urls']);
    }

    /**
     * Dropping the port allowlist took away the only thing catching a sidecar
     * whose key the datastore pattern did not name. These are the keys that
     * fell through: each one's localhost address is the sidecar's, and
     * rewriting it points the app at its own website.
     *
     */
    #[DataProvider('sidecarKeys')]
    public function test_a_sidecar_address_is_never_rewritten(string $key, string $value): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'APP_URL' => 'http://localhost:8080',
            $key => $value,
        ]]]];

        $result = ComposePlaceholders::fill($compose, self::SEED, 'https://app.example.test');
        $env = $result['compose']['services']['app']['environment'];

        $this->assertSame($value, $env[$key]);
        $this->assertNotContains($key, $result['urls']);
        // The app's own URL is still rewritten alongside it.
        $this->assertSame('https://app.example.test', $env['APP_URL']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function sidecarKeys(): array
    {
        return [
            // The key Meilisearch ships. A trailing-underscore pattern caught
            // MEILI_URL and missed this one; :7700 covered for it.
            'meilisearch' => ['MEILISEARCH_URL', 'http://localhost:7700'],
            'meili' => ['MEILI_URL', 'http://localhost:7700'],
            'elasticsearch' => ['ELASTICSEARCH_URL', 'http://localhost:9200'],
            'opensearch' => ['OPENSEARCH_URL', 'http://localhost:9200'],
            'solr' => ['SOLR_URL', 'http://localhost:8983'],
            'clickhouse' => ['CLICKHOUSE_URL', 'http://localhost:8123'],
            's3' => ['S3_ENDPOINT', 'http://localhost:9000'],
            'minio' => ['MINIO_ENDPOINT', 'http://localhost:9000'],
            'prefixed s3' => ['AWS_S3_ENDPOINT', 'http://localhost:9000'],
            'qdrant' => ['QDRANT_URL', 'http://localhost:6333'],
            'ollama' => ['OLLAMA_URL', 'http://localhost:11434'],
            'mail catcher' => ['MAIL_URL', 'http://localhost:8025'],
            'smtp' => ['SMTP_ENDPOINT', 'http://localhost:1025'],
            'typesense' => ['TYPESENSE_URL', 'http://localhost:8108'],
            'database' => ['DATABASE_URL', 'http://localhost:5432'],
        ];
    }

    /**
     * The other half of the pattern, and the one that would catch it growing
     * too greedy: an app's own address is still rewritten, whatever the port.
     * WEBMAIL_URL is the near miss -- it contains MAIL, but a webmail app's
     * own URL is the site, not a mail server.
     *
     */
    #[DataProvider('siteKeys')]
    public function test_the_app_s_own_url_is_still_rewritten(string $key): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            $key => 'http://localhost:7700',
        ]]]];

        $result = ComposePlaceholders::fill($compose, self::SEED, 'https://app.example.test');

        $this->assertSame('https://app.example.test', $result['compose']['services']['app']['environment'][$key]);
        $this->assertContains($key, $result['urls']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function siteKeys(): array
    {
        return [
            'app' => ['APP_URL'],
            'ui' => ['UI_URL'],
            'public' => ['PUBLIC_URL'],
            'site' => ['SITE_URL'],
            'frontend' => ['FRONTEND_URL'],
            'nextauth' => ['NEXTAUTH_URL'],
            'vite api' => ['VITE_API_URL'],
            'webhook' => ['WEBHOOK_URL'],
            'base' => ['BASE_URL'],
            'api endpoint' => ['API_ENDPOINT'],
            'cors origin' => ['CORS_ORIGIN'],
            'cookie domain' => ['COOKIE_DOMAIN'],
            'webmail' => ['WEBMAIL_URL'],
        ];
    }

    public function test_a_real_secret_is_never_replaced(): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'APP_SECRET' => 'f3a91c0b7d2e4856aa10bd93cf7e2210',
            'STRIPE_API_KEY' => 'sk_live_51Hxyz09ABCdefGHI',
            'TEST_KEY' => 'testKey_9f3b2a11',
        ]]]];

        $result = ComposePlaceholders::fill($compose, self::SEED);

        $this->assertSame($compose, $result['compose']);
        $this->assertSame([], $result['secrets']);
    }

    public function test_a_placeholder_outside_a_credential_is_left_alone(): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'APP_NAME' => 'CHANGE_ME',
            'DEFAULT_ADMIN_EMAIL' => 'your@example.test',
        ]]]];

        $this->assertSame($compose, ComposePlaceholders::fill($compose, self::SEED)['compose']);
    }

    public function test_it_handles_the_list_form_of_environment(): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'SECRET_KEY=CHANGEME',
            'DEBUG=false',
            'HOME',
        ]]]];

        $env = ComposePlaceholders::fill($compose, self::SEED)['compose']['services']['app']['environment'];

        $this->assertStringStartsWith('SECRET_KEY=', $env[0]);
        $this->assertStringNotContainsString('CHANGEME', $env[0]);
        $this->assertSame('DEBUG=false', $env[1]);
        $this->assertSame('HOME', $env[2]);
    }

    public function test_a_short_placeholder_word_is_not_substituted_inside_other_values(): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'DB_PASSWORD' => 'secret',
            'APP_TAGLINE' => 'keep it secret, keep it safe',
        ]]]];

        $result = ComposePlaceholders::fill($compose, self::SEED)['compose']['services']['app']['environment'];

        $this->assertNotSame('secret', $result['DB_PASSWORD']);
        $this->assertSame('keep it secret, keep it safe', $result['APP_TAGLINE']);
    }

    public function test_it_fills_a_password_that_only_exists_inside_a_connection_string(): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'DATABASE_URL' => 'mysql://app:CHANGE_THIS_PASSWORD@db:3306/app',
        ]]]];

        $url = ComposePlaceholders::fill($compose, self::SEED)['compose']['services']['app']['environment']['DATABASE_URL'];

        $this->assertStringNotContainsString('CHANGE_THIS_PASSWORD', $url);
        $this->assertMatchesRegularExpression('#^mysql://app:[0-9a-f]{48}@db:3306/app$#', $url);
    }

    public function test_a_compose_without_services_is_returned_untouched(): void
    {
        $this->assertSame(['version' => '3'], ComposePlaceholders::fill(['version' => '3'], self::SEED)['compose']);
    }

    public function test_placeholder_recognition(): void
    {
        foreach ([
            'REPLACE_WITH_LONG_SECRET', 'STRONG_DB_PASSWORD', 'changeme', 'CHANGE_ME',
            'your-secret-here', '<your-api-key>', '{{ secret }}', 'xxxxxxxx',
            'generate-a-random-string', 'PUT_YOUR_TOKEN_HERE', 'password',
        ] as $value) {
            $this->assertTrue(ComposePlaceholders::isPlaceholder($value), $value);
        }

        foreach ([
            'f3a91c0b7d2e4856aa10bd93cf7e2210', 'sk_live_51Hxyz09ABCdefGHI',
            'testKey_9f3b2a11', 'passwordless-auth', '', 'p4ssw0rd!x9Q',
        ] as $value) {
            $this->assertFalse(ComposePlaceholders::isPlaceholder($value), $value);
        }
    }

    /**
     * Compose's fail-closed form. RSS Monster and Etherpad both
     * died before a container existed, because nothing supplies a value and
     * `docker compose up` refuses to interpolate.
     */
    public function test_a_required_secret_variable_is_filled(): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'JWT_SECRET' => '${JWT_SECRET:?JWT_SECRET must be set}',
            'FEVER_CREDENTIAL_SECRET' => '${FEVER_CREDENTIAL_SECRET:?FEVER_CREDENTIAL_SECRET must be set}',
        ]]]];

        $filled = ComposePlaceholders::fill($compose, 'seed')['compose'];
        $env = $filled['services']['app']['environment'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $env['JWT_SECRET']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $env['FEVER_CREDENTIAL_SECRET']);
        $this->assertNotSame($env['JWT_SECRET'], $env['FEVER_CREDENTIAL_SECRET']);
    }

    /**
     * Rustrak's session key refuses 48 characters ("at least 64 are required");
     * its message says how long a key it wants, and every reference agrees.
     */
    public function test_a_required_secret_is_as_long_as_its_message_asks(): void
    {
        $compose = ['services' => [
            'server' => ['environment' => [
                'SESSION_SECRET_KEY=${SESSION_SECRET_KEY:?generate one with openssl rand -hex 32}',
                'OTHER_KEY=${SESSION_SECRET_KEY:?set it}',
                'JWT_SECRET=${JWT_SECRET:?must be 32 characters}',
            ]],
        ]];

        $env = ComposePlaceholders::fill($compose, 'seed')['compose']['services']['server']['environment'];
        $key = substr($env[0], strlen('SESSION_SECRET_KEY='));

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
        $this->assertSame('OTHER_KEY=' . $key, $env[1]);
        // Shorter hints never shorten the value an existing deploy already uses.
        $this->assertSame('JWT_SECRET=' . ComposePlaceholders::generatedSecret('JWT_SECRET', 'seed'), $env[2]);
        $this->assertSame(
            $key,
            ComposePlaceholders::requiredSecret('SESSION_SECRET_KEY', '${SESSION_SECRET_KEY:?openssl rand -hex 32}', 'seed')
        );
    }

    /** EcomGen decodes its key as base64 and refuses anything but 32 bytes. */
    public function test_a_required_secret_asked_for_as_base64_bytes_decodes_to_that_many(): void
    {
        $expr = '${ECOMGEN_MASTER_KEY:?Set a base64-encoded 32-byte key in .env}';
        $compose = ['services' => [
            'api' => ['environment' => ['ECOMGEN_MASTER_KEY' => $expr]],
            'worker' => ['environment' => ['ECOMGEN_MASTER_KEY' => $expr]],
        ]];

        $filled = ComposePlaceholders::fill($compose, 'seed')['compose']['services'];
        $key = $filled['api']['environment']['ECOMGEN_MASTER_KEY'];

        $this->assertSame(32, strlen((string) base64_decode($key, true)));
        $this->assertSame($key, $filled['worker']['environment']['ECOMGEN_MASTER_KEY']);
        $this->assertSame($key, ComposePlaceholders::requiredSecret('ECOMGEN_MASTER_KEY', $expr, 'seed'));
        $this->assertNotSame($key, ComposePlaceholders::fill($compose, 'other-seed')['compose']['services']['api']['environment']['ECOMGEN_MASTER_KEY']);
    }

    public function test_base64_hints(): void
    {
        $this->assertSame(32, ComposePlaceholders::hintedBase64Bytes('Set a base64-encoded 32-byte key'));
        $this->assertSame(64, ComposePlaceholders::hintedBase64Bytes('generate with openssl rand -base64 64'));
        $this->assertSame(16, ComposePlaceholders::hintedBase64Bytes('16 bytes, base64'));
        $this->assertSame(32, ComposePlaceholders::hintedBase64Bytes('must be base64'));
        $this->assertSame(0, ComposePlaceholders::hintedBase64Bytes('generate one with openssl rand -hex 32'));
        $this->assertSame(0, ComposePlaceholders::hintedBase64Bytes('a 32-byte key'));
    }

    /** egma requires its own address and stops interpolation without it. */
    public function test_a_required_own_url_gets_the_public_url(): void
    {
        $compose = ['services' => ['api' => ['environment' => [
            'EGMA_BASE_URL' => '${EGMA_BASE_URL:?no default — the whole address a browser reaches egma at}',
            'DATABASE_URL' => '${DATABASE_URL:?set it}',
            'CALLBACK' => '${EGMA_BASE_URL:?x}/auth/callback',
        ]]]];

        $result = ComposePlaceholders::fill($compose, 'seed', 'https://egma.example.test/');
        $env = $result['compose']['services']['api']['environment'];

        $this->assertSame('https://egma.example.test', $env['EGMA_BASE_URL']);
        $this->assertSame('https://egma.example.test/auth/callback', $env['CALLBACK']);
        $this->assertSame('${DATABASE_URL:?set it}', $env['DATABASE_URL']);
        $this->assertContains('EGMA_BASE_URL', $result['urls']);
        $this->assertNotContains('EGMA_BASE_URL', $result['secrets']);

        // The account's own value wins; without a public URL nothing is invented.
        $own = ComposePlaceholders::fill($compose, 'seed', 'https://egma.example.test', ['EGMA_BASE_URL' => 'https://mine.test']);
        $this->assertSame('https://mine.test', $own['compose']['services']['api']['environment']['EGMA_BASE_URL']);
        $this->assertSame(
            $compose['services']['api']['environment']['EGMA_BASE_URL'],
            ComposePlaceholders::fill($compose, 'seed')['compose']['services']['api']['environment']['EGMA_BASE_URL']
        );
    }

    /**
     * Temps seeds its first administrator from `${TEMPS_ADMIN_EMAIL:?}` and its `.env.example` leaves the
     * address blank, so Compose aborts before a container exists. An address is ours to invent: it names a
     * login, not a backing service.
     */
    public function test_a_required_email_gets_a_generated_address_at_the_accounts_host(): void
    {
        $compose = ['services' => ['temps' => ['environment' => [
            'TEMPS_ADMIN_EMAIL' => '${TEMPS_ADMIN_EMAIL:?TEMPS_ADMIN_EMAIL must be set to the initial administrator email}',
            'CONTACT' => '${SUPPORT_EMAIL:?set a support address}',
            'MAIL_FROM' => '${MAIL_FROM:?set the sender}',
        ]]]];

        $result = ComposePlaceholders::fill($compose, 'seed', 'https://temps.example.test/');
        $env = $result['compose']['services']['temps']['environment'];

        $this->assertMatchesRegularExpression('/^admin-[0-9a-f]{8}@temps\.example\.test$/', $env['TEMPS_ADMIN_EMAIL']);
        $this->assertStringEndsWith('@temps.example.test', $env['CONTACT']);
        $this->assertNotSame($env['TEMPS_ADMIN_EMAIL'], $env['CONTACT']);
        // A sender address is the project's own choice, not ours.
        $this->assertSame('${MAIL_FROM:?set the sender}', $env['MAIL_FROM']);
        $this->assertSame(['TEMPS_ADMIN_EMAIL', 'SUPPORT_EMAIL'], $result['emails']);
        $this->assertNotContains('TEMPS_ADMIN_EMAIL', $result['secrets']);
        $this->assertSame([], $result['urls']);
    }

    public function test_a_generated_email_is_stable_and_the_accounts_own_wins(): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'ADMIN_EMAIL' => '${ADMIN_EMAIL:?set the admin address}',
        ]]]];

        $first = ComposePlaceholders::fill($compose, 'seed', 'https://app.example.test')['compose'];
        $again = ComposePlaceholders::fill($compose, 'seed', 'https://app.example.test')['compose'];
        $other = ComposePlaceholders::fill($compose, 'another-account', 'https://app.example.test')['compose'];

        $this->assertSame(
            $first['services']['app']['environment']['ADMIN_EMAIL'],
            $again['services']['app']['environment']['ADMIN_EMAIL']
        );
        $this->assertNotSame(
            $first['services']['app']['environment']['ADMIN_EMAIL'],
            $other['services']['app']['environment']['ADMIN_EMAIL']
        );

        $own = ComposePlaceholders::fill($compose, 'seed', 'https://app.example.test', ['ADMIN_EMAIL' => 'ops@mine.test']);
        $this->assertSame('ops@mine.test', $own['compose']['services']['app']['environment']['ADMIN_EMAIL']);
        $this->assertSame([], $own['emails']);

        // An IP-only host cannot be a mail domain: the address falls back, as a recipe's does.
        foreach (['http://'.TestNetwork::DOCUMENTATION_1, 'http://localhost', ''] as $url) {
            $fallback = ComposePlaceholders::fill($compose, 'seed', $url);
            $address = $fallback['compose']['services']['app']['environment']['ADMIN_EMAIL'];
            $this->assertMatchesRegularExpression('/^admin-[0-9a-f]{8}@example\.com$/', $address, $url);
        }
    }

    public function test_which_required_names_count_as_an_email(): void
    {
        foreach (['ADMIN_EMAIL', 'TEMPS_ADMIN_EMAIL', 'PEERTUBE_ADMIN_EMAIL', 'IN_USER_EMAIL', 'SUPPORT_EMAIL', 'ROOT_EMAIL_ADDRESS', 'EMAIL'] as $name) {
            $this->assertTrue(ComposePlaceholders::isRequiredEmailKey($name), $name);
        }

        foreach (['MAIL_FROM', 'SMTP_HOST', 'EMAIL_VERIFIED', 'DB_USER', 'ADMIN_PASSWORD'] as $name) {
            $this->assertFalse(ComposePlaceholders::isRequiredEmailKey($name), $name);
        }
    }

    /**
     * Etherpad reads one postgres password from both the app and the database.
     * Deriving from the variable rather than the key is what keeps them equal.
     */
    public function test_one_variable_read_by_two_services_gets_one_value(): void
    {
        $expr = '${DOCKER_COMPOSE_POSTGRES_PASSWORD:?Set it to a strong value}';
        $compose = ['services' => [
            'app' => ['environment' => ['DB_PASS' => $expr]],
            'postgres' => ['environment' => ['POSTGRES_PASSWORD' => $expr]],
        ]];

        $filled = ComposePlaceholders::fill($compose, 'seed')['compose'];

        $this->assertSame(
            $filled['services']['app']['environment']['DB_PASS'],
            $filled['services']['postgres']['environment']['POSTGRES_PASSWORD']
        );
    }

    /** Stable across rebuilds, or a redeploy locks the app out of its own data. */
    public function test_a_required_secret_is_stable_for_a_seed(): void
    {
        $compose = ['services' => ['app' => ['environment' => ['JWT_SECRET' => '${JWT_SECRET:?set me}']]]];

        $first = ComposePlaceholders::fill($compose, 'seed')['compose'];
        $second = ComposePlaceholders::fill($compose, 'seed')['compose'];
        $other = ComposePlaceholders::fill($compose, 'different-account')['compose'];

        $this->assertSame(
            $first['services']['app']['environment']['JWT_SECRET'],
            $second['services']['app']['environment']['JWT_SECRET']
        );
        $this->assertNotSame(
            $first['services']['app']['environment']['JWT_SECRET'],
            $other['services']['app']['environment']['JWT_SECRET']
        );
    }

    /**
     * A required variable naming a host or a port is not something to invent.
     * Letting the app say what it needs beats starting it pointed at nowhere.
     */
    public function test_a_required_variable_that_is_not_a_credential_is_left_alone(): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'DB_HOST' => '${DB_HOST:?set the database host}',
            'PORT' => '${PORT:?set the port}',
        ]]]];

        $filled = ComposePlaceholders::fill($compose, 'seed')['compose'];

        $this->assertSame('${DB_HOST:?set the database host}', $filled['services']['app']['environment']['DB_HOST']);
        $this->assertSame('${PORT:?set the port}', $filled['services']['app']['environment']['PORT']);
    }

    /** A default is the project answering for itself; only `:?` has no answer. */
    public function test_a_variable_with_a_default_is_left_alone(): void
    {
        $compose = ['services' => ['app' => ['environment' => [
            'JWT_SECRET' => '${JWT_SECRET:-devsecret}',
            'API_KEY' => '${API_KEY}',
        ]]]];

        $filled = ComposePlaceholders::fill($compose, 'seed')['compose'];

        $this->assertSame('${JWT_SECRET:-devsecret}', $filled['services']['app']['environment']['JWT_SECRET']);
        $this->assertSame('${API_KEY}', $filled['services']['app']['environment']['API_KEY']);
    }

    /**
     * Pad: the password is required as the database's whole value and
     * again inside the app's DSN. Filling only the first left Compose to abort
     * on the second, behind a log saying it had been generated.
     */
    private function padCompose(): array
    {
        return Yaml::parse(<<<'YAML'
services:
  pad:
    image: ghcr.io/perpetualsoftware/pad:latest
    environment:
      PAD_DB_DRIVER: "postgres"
      PAD_DATABASE_URL: "host=postgres port=5432 user=pad password=${POSTGRES_PASSWORD:?POSTGRES_PASSWORD is required — see .env.example} dbname=pad sslmode=disable"
      PAD_ENCRYPTION_KEY: "${PAD_ENCRYPTION_KEY:?PAD_ENCRYPTION_KEY is required — see .env.example}"
  postgres:
    image: postgres:16-alpine
    environment:
      POSTGRES_USER: pad
      POSTGRES_PASSWORD: "${POSTGRES_PASSWORD:?POSTGRES_PASSWORD is required — see .env.example}"
      POSTGRES_DB: pad
YAML);
    }

    public function test_a_required_secret_embedded_in_a_larger_value_is_filled_with_the_same_value(): void
    {
        $result = ComposePlaceholders::fill($this->padCompose(), 'seed');
        $services = $result['compose']['services'];
        $password = $services['postgres']['environment']['POSTGRES_PASSWORD'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $password);
        $this->assertSame(
            'host=postgres port=5432 user=pad password=' . $password . ' dbname=pad sslmode=disable',
            $services['pad']['environment']['PAD_DATABASE_URL']
        );
        $this->assertStringNotContainsString('${', Yaml::dump($result['compose'], 6, 2));
        $this->assertEqualsCanonicalizing(['POSTGRES_PASSWORD', 'PAD_ENCRYPTION_KEY'], $result['secrets']);
    }

    public function test_every_reference_to_a_required_secret_resolves_to_one_value(): void
    {
        $compose = ['services' => [
            'app' => ['environment' => [
                'DATABASE_URL=postgresql://app:${DB_PASSWORD:?set it}@db/app',
                'DB_PASSWORD_AGAIN=${DB_PASSWORD}',
                'DB_PASSWORD_DEFAULTED=${DB_PASSWORD:-devpass}',
                'HAS_PASSWORD=${DB_PASSWORD:+yes}',
                'LITERAL=$${DB_PASSWORD}',
            ]],
            'db' => [
                'environment' => ['MARIADB_PASSWORD' => '${DB_PASSWORD?set it}'],
                'healthcheck' => ['test' => ['CMD', 'mysqladmin', 'ping', '-p${DB_PASSWORD:?set it}']],
            ],
        ]];

        $services = ComposePlaceholders::fill($compose, 'seed')['compose']['services'];
        $password = ComposePlaceholders::generatedSecret('DB_PASSWORD', 'seed');

        $this->assertSame([
            'DATABASE_URL=postgresql://app:' . $password . '@db/app',
            'DB_PASSWORD_AGAIN=' . $password,
            'DB_PASSWORD_DEFAULTED=' . $password,
            'HAS_PASSWORD=yes',
            'LITERAL=$${DB_PASSWORD}',
        ], $services['app']['environment']);
        $this->assertSame($password, $services['db']['environment']['MARIADB_PASSWORD']);
        $this->assertSame('-p' . $password, $services['db']['healthcheck']['test'][3]);
    }

    /**
     * oc8 keeps its required secrets in an `x-` fragment merged into
     * each service. Compose interpolates the fragment too, so filling only the
     * merged copies still aborted on the original.
     */
    public function test_a_required_secret_in_an_extension_fragment_is_filled(): void
    {
        $compose = Yaml::parse(<<<'YAML'
x-backend-env: &backend-env
  OC8_JWT_SECRET: ${OC8_JWT_SECRET:?set OC8_JWT_SECRET in .env}
  OC8_DB_HOST: postgres
services:
  api:
    image: oc8/backend
    environment: *backend-env
  worker:
    image: oc8/backend
    environment:
      <<: *backend-env
      ROLE: worker
YAML);

        $filled = ComposePlaceholders::fill($compose, 'seed')['compose'];
        $secret = ComposePlaceholders::generatedSecret('OC8_JWT_SECRET', 'seed');

        $this->assertSame($secret, $filled['x-backend-env']['OC8_JWT_SECRET']);
        $this->assertSame($secret, $filled['services']['api']['environment']['OC8_JWT_SECRET']);
        $this->assertSame($secret, $filled['services']['worker']['environment']['OC8_JWT_SECRET']);
    }

    public function test_an_embedded_required_variable_that_is_not_a_credential_is_left_alone(): void
    {
        $url = 'https://${PUBLIC_HOST:?set the host}/api';
        $compose = ['services' => ['app' => ['environment' => ['API_URL' => $url]]]];

        $this->assertSame($url, ComposePlaceholders::fill($compose, 'seed')['compose']['services']['app']['environment']['API_URL']);
    }

    /**
     * EcomGen: the account set ECOMGEN_MASTER_KEY and the generated
     * value was baked over it. The account's own value is used everywhere
     * the variable appears, written so Compose does not interpolate its `$`.
     */
    public function test_the_accounts_value_for_a_required_secret_wins_everywhere(): void
    {
        $expr = '${ECOMGEN_MASTER_KEY:?Set a base64-encoded 32-byte key in .env}';
        $compose = ['services' => [
            'api' => ['environment' => ['ECOMGEN_MASTER_KEY' => $expr]],
            'worker' => ['environment' => ['ECOMGEN_MASTER_KEY' => $expr, 'KEY_COPY' => 'k=' . $expr]],
        ]];

        $result = ComposePlaceholders::fill($compose, 'seed', null, ['ECOMGEN_MASTER_KEY' => 'a$b+c/d=']);
        $services = $result['compose']['services'];

        $this->assertSame('a$$b+c/d=', $services['api']['environment']['ECOMGEN_MASTER_KEY']);
        $this->assertSame('a$$b+c/d=', $services['worker']['environment']['ECOMGEN_MASTER_KEY']);
        $this->assertSame('k=a$$b+c/d=', $services['worker']['environment']['KEY_COPY']);
        $this->assertSame([], $result['secrets']);
    }

    /**
     * Scrob ships `changeme` as the database password and again in
     * the app's DATABASE_URL. Too common a word to search for, but the
     * password slot of a URL is exact, so both sides get the same value.
     */
    private function scrobCompose(): array
    {
        return ['services' => [
            'scrob-db' => ['image' => 'postgres:16-alpine', 'environment' => [
                'POSTGRES_USER' => 'scrob',
                'POSTGRES_PASSWORD' => 'changeme',
                'POSTGRES_DB' => 'scrob',
            ]],
            'scrob' => ['image' => 'bellamy/scrob:latest', 'environment' => [
                'DATABASE_URL' => 'postgresql+asyncpg://scrob:changeme@scrob-db:5432/scrob',
                'TZ' => 'UTC',
            ]],
        ]];
    }

    public function test_a_short_placeholder_in_a_connection_string_password_matches_the_database(): void
    {
        $services = ComposePlaceholders::fill($this->scrobCompose(), self::SEED)['compose']['services'];
        $password = $services['scrob-db']['environment']['POSTGRES_PASSWORD'];

        $this->assertNotSame('changeme', $password);
        $this->assertSame(
            'postgresql+asyncpg://scrob:' . $password . '@scrob-db:5432/scrob',
            $services['scrob']['environment']['DATABASE_URL']
        );
    }

    public function test_the_accounts_values_win_over_generated_placeholder_fills(): void
    {
        $url = 'postgresql+asyncpg://scrob:mine@scrob-db:5432/scrob';
        $services = ComposePlaceholders::fill(
            $this->scrobCompose(),
            self::SEED,
            null,
            ['POSTGRES_PASSWORD' => 'mine', 'DATABASE_URL' => $url]
        )['compose']['services'];

        $this->assertSame('mine', $services['scrob-db']['environment']['POSTGRES_PASSWORD']);
        $this->assertSame($url, $services['scrob']['environment']['DATABASE_URL']);
    }

    public function test_a_filled_required_secret_is_reported(): void
    {
        $compose = ['services' => ['app' => ['environment' => ['JWT_SECRET' => '${JWT_SECRET:?set me}']]]];

        $this->assertSame(['JWT_SECRET'], ComposePlaceholders::fill($compose, 'seed')['secrets']);
    }

    /** Planka ships `SECRET_KEY: notsecretkey`; every copy would sign with it. */
    private function plankaCompose(array $env = []): array
    {
        return ['services' => ['planka' => ['image' => 'ghcr.io/plankanban/planka', 'environment' => $env + [
            'BASE_URL' => 'https://planka.test',
            'SECRET_KEY' => 'notsecretkey',
        ]]]];
    }

    public function test_a_published_placeholder_secret_is_replaced_and_stable_per_seed(): void
    {
        $first = ComposePlaceholders::fill($this->plankaCompose(), self::SEED);
        $second = ComposePlaceholders::fill($this->plankaCompose(), self::SEED);
        $other = ComposePlaceholders::fill($this->plankaCompose(), 'another-account');
        $key = $first['compose']['services']['planka']['environment']['SECRET_KEY'];

        $this->assertNotSame('notsecretkey', $key);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $key);
        $this->assertSame($key, $second['compose']['services']['planka']['environment']['SECRET_KEY']);
        $this->assertNotSame($key, $other['compose']['services']['planka']['environment']['SECRET_KEY']);
        $this->assertSame(['SECRET_KEY'], $first['published']);
    }

    public function test_the_accounts_own_value_wins_over_a_generated_one(): void
    {
        $result = ComposePlaceholders::fill($this->plankaCompose(), self::SEED, null, ['SECRET_KEY' => 'mine']);

        $this->assertSame('mine', $result['compose']['services']['planka']['environment']['SECRET_KEY']);
        $this->assertSame([], $result['published']);
    }

    public function test_third_party_credentials_and_real_secrets_stay_as_written(): void
    {
        $real = '8f3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e1b3d5f7a';
        $env = ComposePlaceholders::fill(
            $this->plankaCompose(['STRIPE_API_KEY' => 'notsecretkey', 'JWT_SECRET' => $real]),
            self::SEED
        )['compose']['services']['planka']['environment'];

        $this->assertSame('notsecretkey', $env['STRIPE_API_KEY']);
        $this->assertSame($real, $env['JWT_SECRET']);
        $this->assertFalse(ComposePlaceholders::isPublishedSecret('STRIPE_API_KEY', 'changeme'));
        $this->assertFalse(ComposePlaceholders::isPublishedSecret('AWS_SECRET_ACCESS_KEY', 'changeme'));
        $this->assertFalse(ComposePlaceholders::isPublishedSecret('SECRET_KEY', $real));
    }

    public function test_an_apps_own_token_at_a_published_value_is_published(): void
    {
        foreach (['RESIN_PROXY_TOKEN' => 'change-me-proxy-token', 'API_TOKEN' => 'notsecretkey', 'ADMIN_TOKEN' => 'xxxxxx'] as $key => $value) {
            $this->assertTrue(ComposePlaceholders::isPublishedToken($key, $value), $key);
        }
        foreach ([
            ['GITHUB_TOKEN', 'changeme'],
            ['SLACK_BOT_TOKEN', 'change-me-token'],
            ['INIT_BACKEND_API_TOKENS', 'changeme'],
            ['RESIN_PROXY_TOKEN', 'YOUR_TOKEN_HERE'],
            ['RESIN_PROXY_TOKEN', 'k8Jd2mQx9Lw4Rt6Yp1Zs'],
            ['TOKEN_TTL', 'changeme'],
        ] as [$key, $value]) {
            $this->assertFalse(ComposePlaceholders::isPublishedToken($key, $value), $key.'='.$value);
        }
    }

    public function test_a_published_token_in_compose_is_generated_per_account(): void
    {
        $compose = ['services' => ['app' => ['environment' => ['PROXY_TOKEN' => 'notsecretkey']]]];

        $first = ComposePlaceholders::fill($compose, self::SEED);
        $other = ComposePlaceholders::fill($compose, 'another-account');
        $token = $first['compose']['services']['app']['environment']['PROXY_TOKEN'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $token);
        $this->assertNotSame($token, $other['compose']['services']['app']['environment']['PROXY_TOKEN']);
        $this->assertSame(['PROXY_TOKEN'], $first['published']);
    }

    public function test_the_value_list_is_exact(): void
    {
        foreach (['"changeme"', ' CHANGE-ME ', 'xxxxxx', 'django-insecure-abc123', 'Your_Secret_Key'] as $value) {
            $this->assertTrue(ComposePlaceholders::isPublishedSecret('SECRET_KEY', $value), $value);
        }
        foreach (['', 'changemeplease', 'secretive', 'x'] as $value) {
            $this->assertFalse(ComposePlaceholders::isPublishedSecret('SECRET_KEY', $value), $value);
        }
        $this->assertTrue(ComposePlaceholders::isPublishedSecret('SESSION_KEY', 'todo'));
        $this->assertFalse(ComposePlaceholders::isPublishedSecret('LICENSE_KEY', 'changeme'));
    }

    public function test_an_own_secret_key_is_never_a_third_partys_credential(): void
    {
        foreach (['JWT_SECRET', 'JWT_REFRESH_SECRET', 'SESSION_SECRET', 'APP_KEY', 'COOKIE_KEY', 'ENCRYPTION_KEY', 'PASSWORD_SALT', 'SECRET_KEY', 'SECRET_KEY_BASE', 'NEXTAUTH_SECRET', 'ACCESS_TOKEN_SECRET'] as $key) {
            $this->assertTrue(ComposePlaceholders::isOwnSecretKey($key), $key);
        }
        foreach (['STRIPE_SECRET_KEY', 'GITHUB_SECRET', 'OPENAI_API_KEY', 'AWS_SECRET_ACCESS_KEY', 'GOOGLE_CLIENT_SECRET', 'DATABASE_URL', 'PORT', 'SESSION_DRIVER', 'SESSION_LIFETIME', 'COOKIE_DOMAIN', 'JWT_EXPIRES_IN', 'AUTH_TOKEN'] as $key) {
            $this->assertFalse(ComposePlaceholders::isOwnSecretKey($key), $key);
        }
    }

    public function test_an_instruction_in_place_of_the_secret_is_a_placeholder(): void
    {
        foreach ([
            'change-this-to-a-secure-random-string', 'CHANGE_THIS_IN_PRODUCTION', 'change me please',
            'replace-with-a-long-random-string', 'your-jwt-secret-here', 'your_super_secret_key',
            'generate-a-random-secret',
        ] as $value) {
            $this->assertTrue(ComposePlaceholders::isPublishedSecret('JWT_SECRET', $value), $value);
        }
        foreach (['changemeplease', 'yourcompanysecret', 'b3f1c9e2-change-this', 'your'] as $value) {
            $this->assertFalse(ComposePlaceholders::isPublishedSecret('JWT_SECRET', $value), $value);
        }
    }

    /** A long one-character placeholder is a fixed length; shorter ones keep the 48 default. */
    public function test_a_published_secret_keeps_a_fixed_length_placeholders_length(): void
    {
        $env = ComposePlaceholders::fill(['services' => ['app' => ['environment' => [
            'SECRET_ENCRYPTION_KEY' => str_repeat('0', 64),
            'JWT_SECRET' => str_repeat('0', 100),
            'SESSION_SECRET' => str_repeat('x', 8),
        ]]]], self::SEED)['compose']['services']['app']['environment'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $env['SECRET_ENCRYPTION_KEY']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{100}$/', $env['JWT_SECRET']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $env['SESSION_SECRET']);
        $this->assertStringStartsWith(
            ComposePlaceholders::generatedSecret('SECRET_ENCRYPTION_KEY', self::SEED),
            $env['SECRET_ENCRYPTION_KEY']
        );
    }

    /** Laravel only boots on base64:<32 bytes>, so a published APP_KEY gets that shape. */
    public function test_a_published_app_key_gets_a_valid_laravel_key(): void
    {
        $key = ComposePlaceholders::fill(
            ['services' => ['app' => ['environment' => ['APP_KEY' => 'changeme']]]],
            self::SEED
        )['compose']['services']['app']['environment']['APP_KEY'];

        $this->assertStringStartsWith('base64:', $key);
        $this->assertSame(32, strlen((string) base64_decode(substr($key, 7), true)));
    }
}
