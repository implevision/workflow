<?php

namespace Taurus\Workflow\Tests\Consumer\Taurus\GraphQL\SchemaFieldAvailableToFetch;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Taurus\Workflow\Consumer\Taurus\GraphQL\SchemaFieldAvailableToFetch\TbQuotepolicy;
use Taurus\Workflow\Tests\Consumer\Taurus\TestCase;

class TbQuotepolicySchemaFieldAvailableToFetchTest extends TestCase
{
    private $coreConnection = null;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('workflow.db_connection', 'core_system');
    }

    public function test_query_name()
    {
        $this->assertEquals('quotesQuery', (new TbQuotepolicy)->getQueryName());
    }

    public function test_field_mapping()
    {
        $expectedArray = $this->wrapFieldMappingSchemaUnderData([
            'QuoteNo' => [
                'GraphQLschemaToReplace' => [
                    'quoteNo' => null,
                ],
                'jqFilter' => '.quotesQuery.quoteNo',
            ],
            'ApplicantEmail' => [
                'GraphQLschemaToReplace' => [
                    'transaction' => [
                        'ownerEmail' => [
                            'email' => null,
                        ],
                    ],
                ],
                'jqFilter' => '.quotesQuery.transaction?.ownerEmail?.email?',
            ],
            'AgencyEmail' => [
                'GraphQLschemaToReplace' => [
                    'agencyPersonId' => null,
                ],
                'jqFilter' => '.quotesQuery.agencyPersonId',
                'parseResultCallback' => 'getAgencyEmail',
            ],
            'AgencyPhoneNumber' => [
                'GraphQLschemaToReplace' => [
                    'agencyPersonId' => null,
                ],
                'jqFilter' => '.quotesQuery.agencyPersonId',
                'parseResultCallback' => 'getAgencyPhoneNumber',
            ],
            'WYOCompanyName' => [
                'GraphQLschemaToReplace' => [
                    'agencyPersonId' => null,
                    'productId' => null,
                ],
                'jqFilter' => '.quotesQuery',
                'parseResultCallback' => 'getWYOCompanyName',
            ],
            'CompanyLogo' => [
                'GraphQLschemaToReplace' => [
                    'agencyPersonId' => null,
                    'productId' => null,
                ],
                'jqFilter' => '.quotesQuery',
                'parseResultCallback' => 'getCompanyLogo',
            ],
            'CurrentYear' => [
                'GraphQLschemaToReplace' => [],
                'jqFilter' => '',
                'parseResultCallback' => 'getCurrentYear',
            ],
        ]);

        $this->assertEquals($expectedArray, (new TbQuotepolicy)->getFieldMapping());
    }

    public function test_get_agency_email_reads_email_of_agency_person()
    {
        $this->mockValue('tb_emailinfos', 55, 's_EmailAddress', 'agency@example.com');

        $this->assertSame('agency@example.com', (new TbQuotepolicy)->getAgencyEmail(55));
    }

    public function test_get_agency_phone_number_reads_and_formats_phone_of_agency_person()
    {
        $this->mockValue('tb_phoneinfos', 55, 's_PhoneNumber', '5551234567');

        $this->assertSame('(555) 123-4567', (new TbQuotepolicy)->getAgencyPhoneNumber(55));
    }

    public function test_returns_empty_without_db_lookup_when_quote_has_no_agency()
    {
        DB::shouldReceive('connection')->never();

        $schema = new TbQuotepolicy;

        $this->assertSame('', $schema->getAgencyEmail(null));
        $this->assertSame('', $schema->getAgencyPhoneNumber(''));
        $this->assertSame('', $schema->getAgencyEmail(0));
    }

    public function test_returns_empty_when_agency_has_no_email_or_phone()
    {
        $this->mockValue('tb_emailinfos', 55, 's_EmailAddress', null);
        $this->mockValue('tb_phoneinfos', 55, 's_PhoneNumber', null);

        $schema = new TbQuotepolicy;

        $this->assertSame('', $schema->getAgencyEmail(55));
        $this->assertSame('', $schema->getAgencyPhoneNumber(55));
    }

    public function test_get_current_year()
    {
        $this->assertSame(date('Y'), (new TbQuotepolicy)->getCurrentYear());
    }

    public function test_wyo_company_name_prefers_agency_branded_company()
    {
        $this->mockCompany('tb_personrelations as r', ['name' => 'Branded Co']);
        $this->mockCompany('tb_products as p', null, false);
        $this->mockCompany('tb_holdingcompanies', null, false);

        $this->assertSame('Branded Co', (new TbQuotepolicy)->getWYOCompanyName(['agencyPersonId' => 55, 'productId' => 7]));
    }

    public function test_wyo_company_name_falls_back_to_product_then_default_holding_company()
    {
        $this->mockCompany('tb_personrelations as r', null);
        $this->mockCompany('tb_products as p', ['name' => 'Product Holding Co']);
        $this->mockCompany('tb_holdingcompanies', null, false);

        $this->assertSame('Product Holding Co', (new TbQuotepolicy)->getWYOCompanyName(['agencyPersonId' => 55, 'productId' => 7]));
    }

    public function test_wyo_company_name_uses_default_holding_company_without_agency_or_product()
    {
        $this->mockCompany('tb_personrelations as r', null, false);
        $this->mockCompany('tb_products as p', null, false);
        $this->mockCompany('tb_holdingcompanies', ['name' => 'Default Co']);

        $this->assertSame('Default Co', (new TbQuotepolicy)->getWYOCompanyName(['agencyPersonId' => null, 'productId' => null]));
    }

    public function test_company_logo_returns_public_logo_as_is()
    {
        $this->mockCompany('tb_personrelations as r', ['logo' => 'private/logo.png', 'public_logo' => 'https://cdn.example.com/logo.png']);

        $this->assertSame('https://cdn.example.com/logo.png', (new TbQuotepolicy)->getCompanyLogo(['agencyPersonId' => 55]));
    }

    public function test_company_logo_falls_back_past_company_without_logo()
    {
        $this->mockCompany('tb_personrelations as r', ['name' => 'Branded Co']);
        $this->mockCompany('tb_products as p', ['public_logo' => 'https://cdn.example.com/holding.png']);

        $this->assertSame('https://cdn.example.com/holding.png', (new TbQuotepolicy)->getCompanyLogo(['agencyPersonId' => 55, 'productId' => 7]));
    }

    public function test_company_name_and_logo_share_core_db_reads()
    {
        $this->mockCompany('tb_personrelations as r', ['name' => 'Branded Co', 'public_logo' => 'https://cdn.example.com/logo.png'], true, 1);

        $schema = new TbQuotepolicy;
        $quote = ['agencyPersonId' => 55, 'productId' => 7];

        $this->assertSame('Branded Co', $schema->getWYOCompanyName($quote));
        $this->assertSame('https://cdn.example.com/logo.png', $schema->getCompanyLogo($quote));
    }

    /**
     * Mocks one company lookup on the core connection; $row null means no company found.
     */
    private function mockCompany(string $table, ?array $row, bool $expected = true, ?int $times = null): void
    {
        $this->ensureCoreConnection();

        if (! $expected) {
            $this->coreConnection->shouldReceive('table')->with($table)->never();

            return;
        }

        $queryBuilder = \Mockery::mock('Illuminate\Database\Query\Builder');
        $queryBuilder->shouldReceive('join')->andReturnSelf();
        $queryBuilder->shouldReceive('where')->andReturnSelf();
        $queryBuilder->shouldReceive('first')->andReturn($row === null ? null : (object) $row);

        $table = $this->coreConnection->shouldReceive('table')->with($table)->andReturn($queryBuilder);
        if ($times !== null) {
            $table->times($times);
        }
    }

    private function ensureCoreConnection(): void
    {
        if (! $this->coreConnection) {
            $this->coreConnection = \Mockery::mock(ConnectionInterface::class);
            DB::shouldReceive('connection')->with('core_system')->andReturn($this->coreConnection);
        }
    }

    private function mockValue(string $table, int $agencyPersonId, string $column, mixed $result): void
    {
        $queryBuilder = \Mockery::mock('Illuminate\Database\Query\Builder');
        $queryBuilder->shouldReceive('where')->with('n_PersonInfoId_FK', $agencyPersonId)->once()->andReturnSelf();
        $queryBuilder->shouldReceive('where')->with('s_PhoneTypeCode', 'Phone')->andReturnSelf();
        $queryBuilder->shouldReceive('value')->with($column)->once()->andReturn($result);
        $this->ensureCoreConnection();
        $this->coreConnection->shouldReceive('table')->with($table)->andReturn($queryBuilder);
    }
}
