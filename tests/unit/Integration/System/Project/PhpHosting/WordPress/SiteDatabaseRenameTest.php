<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\Models\MysqlDatabase;
use App\Models\User;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Project\PhpHosting\WordPress\SiteDatabaseRename;
use App\System\Services\Mysql\DatabaseRenamer;
use ArrayObject;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A database rename takes the WordPress site that runs on the database along. */
class SiteDatabaseRenameTest extends TestCase
{
    use InMemoryDatabase;

    /** @var ArrayObject<int, list<string>> */
    private ArrayObject $steps;

    private User $user;

    private MysqlDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->steps = new ArrayObject();
        $this->user = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $this->database = MysqlDatabase::create(['user_id' => $this->user->id, 'database' => 'shop_old']);
    }

    public function test_the_site_is_pointed_at_the_new_name_of_its_database(): void
    {
        $this->renameOf($this->site('shop_old'));

        $this->assertSame([['rename', 'shop_old', 'shop_new'], ['pointAt', 'shop_new']], $this->steps->getArrayCopy());
        $this->assertSame('shop_new', $this->database->refresh()->database);
    }

    public function test_the_site_is_left_alone_when_it_runs_on_another_database(): void
    {
        $this->renameOf($this->site('shop_other'));

        $this->assertSame([['rename', 'shop_old', 'shop_new']], $this->steps->getArrayCopy());
    }

    public function test_a_project_without_wordpress_is_only_renamed(): void
    {
        $this->renameOf($this->site(null));

        $this->assertSame([['rename', 'shop_old', 'shop_new']], $this->steps->getArrayCopy());
    }

    public function test_a_site_that_cannot_be_pointed_at_the_new_name_gets_the_old_one_back(): void
    {
        try {
            $this->renameOf($this->site('shop_old', new RuntimeException('wp-config.php is not writable')));
            $this->fail('the rename should have failed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("keeps the name 'shop_old'", $e->getMessage());
            $this->assertStringContainsString('wp-config.php is not writable', $e->getMessage());
        }

        $this->assertSame([
            ['rename', 'shop_old', 'shop_new'],
            ['pointAt', 'shop_new'],
            ['rename', 'shop_new', 'shop_old'],
        ], $this->steps->getArrayCopy());
        $this->assertSame('shop_old', $this->database->refresh()->database);
    }

    private function renameOf(SiteDatabase $site): void
    {
        $steps = $this->steps;
        $renamer = new class($steps) extends DatabaseRenamer
        {
            /** @param ArrayObject<int, list<string>> $steps */
            public function __construct(private readonly ArrayObject $steps) {}

            public function rename(User $user, MysqlDatabase $row, string $newName): void
            {
                $this->steps[] = ['rename', $row->database, $newName];
                $row->update(['database' => $newName]);
            }
        };

        (new SiteDatabaseRename($renamer, $site))->rename($this->user, $this->database, 'shop_new');
    }

    private function site(?string $database, ?RuntimeException $failure = null): SiteDatabase
    {
        return new class($this->steps, $database, $failure) extends SiteDatabase
        {
            /** @param ArrayObject<int, list<string>> $steps */
            public function __construct(
                private readonly ArrayObject $steps,
                private readonly ?string $database,
                private readonly ?RuntimeException $failure,
            ) {}

            public function nameOf(User $user): ?string
            {
                return $this->database;
            }

            public function pointAt(User $user, string $database): void
            {
                $this->steps[] = ['pointAt', $database];
                if ($this->failure !== null) {
                    throw $this->failure;
                }
            }
        };
    }
}
