<?php

namespace Tests\Integration\OpenApi;

use App\Http\Resources\DomainResource;
use App\Models\Domain;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A client generated from the document reads a domain by the `Domain` schema, so the schema names what the resource
 * answers and nothing else.
 */
class DomainSchemaTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = 'storage/framework/testing/openapi-'.bin2hex(random_bytes(4));
        File::makeDirectory(base_path($this->dir.'/spec'), 0755, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path($this->dir));
        parent::tearDown();
    }

    public function test_the_domain_schema_documents_the_fields_the_resource_answers(): void
    {
        config(['l5-swagger.defaults.paths.docs' => base_path($this->dir.'/spec')]);
        $this->assertSame(0, Artisan::call('l5-swagger:generate'));
        $document = json_decode(File::get(base_path($this->dir.'/spec/api-docs.json')), true);
        $schema = $document['components']['schemas']['Domain'];

        $domain = new Domain;
        $domain->forceFill(['id' => 1, 'user_id' => 1, 'domain' => 'shop.example.test', 'type' => 'addon', 'details' => []]);
        $answer = (new DomainResource($domain))->toArray(new Request);

        $this->assertEqualsCanonicalizing(array_keys($answer), array_keys($schema['properties']));
        $this->assertEqualsCanonicalizing(array_keys($answer['details']), array_keys($schema['properties']['details']['properties']));
        $this->assertStringStartsNotWith('/home/', (string) $schema['properties']['details']['properties']['document_root']['example']);
    }
}
