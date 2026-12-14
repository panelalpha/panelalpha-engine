<?php

namespace Tests\Integration\WordpressMigration;

use App\Models\Setting;
use App\System\Project\PhpHosting\WordPress\Migration\TransferAddress;
use Tests\Support\TestNetwork;

/**
 * The source's PanelAlpha Migrator reads its setup file once, deletes it, and drops the list with the plugin the
 * import removes, so an allowed_destinations written for one import is gone at the next: the refusals say so.
 */
class WordpressMigrationSetupFileNoteTest extends WordpressMigrationTestCase
{
    public function test_the_refusal_of_the_source_says_to_write_the_list_before_every_import(): void
    {
        $message = TransferAddress::refusedBySource();

        $this->assertStringContainsString('allowed_destinations in wp-content/panelalpha-migrator-setup.php on the source site', $message);
        $this->assertStringContainsString('write the file again before every import or resume from that source', $message);
        $this->assertStringContainsString("<?php return ['allowed_destinations' => ['".self::engineIpv4()."']];", $message);
    }

    public function test_the_refusal_of_a_private_engine_address_says_to_write_the_list_before_every_import(): void
    {
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::private(25)]);

        $message = (string) TransferAddress::refusal();

        $this->assertStringContainsString('write the file again before every import or resume from that source', $message);
        $this->assertStringContainsString("<?php return ['allowed_destinations' => ['".TestNetwork::private(25)."']];", $message);
    }
}
