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

    private function mockValue(string $table, int $agencyPersonId, string $column, mixed $result): void
    {
        $queryBuilder = \Mockery::mock('Illuminate\Database\Query\Builder');
        $queryBuilder->shouldReceive('where')->with('n_PersonInfoId_FK', $agencyPersonId)->once()->andReturnSelf();
        $queryBuilder->shouldReceive('where')->with('s_PhoneTypeCode', 'Phone')->andReturnSelf();
        $queryBuilder->shouldReceive('value')->with($column)->once()->andReturn($result);
        if (! $this->coreConnection) {
            $this->coreConnection = \Mockery::mock(ConnectionInterface::class);
            DB::shouldReceive('connection')->with('core_system')->andReturn($this->coreConnection);
        }
        $this->coreConnection->shouldReceive('table')->with($table)->andReturn($queryBuilder);
    }
}
