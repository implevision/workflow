<?php

namespace Taurus\Workflow\Consumer\Taurus\GraphQL\SchemaFieldAvailableToFetch;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Taurus\Workflow\Consumer\Taurus\Helper;

class TbQuotepolicy extends AbstractSchema
{
    /**
     * @var array
     *
     * This property holds the mapping of fields that are available to fetch.
     * It is an associative array where keys represent PLACEHOLDER and values
     * represent the corresponding data or configuration for those fields.
     */
    protected $fieldMapping = [];

    /**
     * @var string|null The name of the query associated with this class.
     */
    protected $queryName;

    /**
     * @var string|null The path of the query associated with this class.
     */
    protected $queryPath;

    public function __construct()
    {
        $this->queryName = 'quotesQuery';
        $this->queryPath = '.'.$this->queryName;
        $this->fieldMapping = $this->initializeFieldMapping();
        $this->setHeaders([
            'X-Request-Agent-Portal' => true,
        ]);
    }

    /**
     * Retrieves the field mapping with GraphQL schema for the TbQuotepolicy.
     *
     * This method returns an associative array that maps the fields
     * of the TbQuotepolicy to their corresponding values or attributes.
     *
     * @return array An associative array representing the field mapping.
     */
    public function getFieldMapping()
    {
        return $this->fieldMapping;
    }

    /**
     * Retrieves the query name for the TbQuotepolicy.
     *
     * This method returns the name of the GraphQL query that can be used
     * to fetch data related to the TbQuotepolicy.
     *
     * @return string The name of the GraphQL query for TbQuotepolicy.
     */
    public function getQueryName()
    {
        return $this->queryName;
    }

    /**
     * Initializes the field mapping with GraphQL schema for the TbQuotepolicy class.
     *
     * This method sets up the mapping of fields that can be fetched
     * from the GraphQL schema. It is called during the initialization
     * phase of the class to ensure that all fields are properly mapped
     * before any operations are performed.
     *
     * KEYS are PLACEHOLDER for the GraphQL schema to be replaced.
     *
     * @return array
     */
    private function initializeFieldMapping()
    {
        $fieldMapping = [
            'QuoteNo' => [
                'GraphQLschemaToReplace' => [
                    'quoteNo' => null,
                ],
                'jqFilter' => "{$this->queryPath}.quoteNo",
            ],
            'ApplicantEmail' => [
                'GraphQLschemaToReplace' => [
                    'transaction' => [
                        'ownerEmail' => [
                            'email' => null,
                        ],
                    ],
                ],
                'jqFilter' => "{$this->queryPath}.transaction?.ownerEmail?.email?",
            ],
            // Agency email/phone live in the core tables (tb_emailinfos / tb_phoneinfos),
            // which routeQL does not expose on TbQuotepolicy. Only the agency person id
            // (n_AgencyPeson_FK) is fetched through GraphQL; the callback reads the rest from the DB.
            'AgencyEmail' => [
                'GraphQLschemaToReplace' => [
                    'agencyPersonId' => null,
                ],
                'jqFilter' => "{$this->queryPath}.agencyPersonId",
                'parseResultCallback' => 'getAgencyEmail',
            ],
            'AgencyPhoneNumber' => [
                'GraphQLschemaToReplace' => [
                    'agencyPersonId' => null,
                ],
                'jqFilter' => "{$this->queryPath}.agencyPersonId",
                'parseResultCallback' => 'getAgencyPhoneNumber',
            ],
        ];

        return $this->wrapFieldMappingSchemaUnderData($fieldMapping);
    }

    /**
     * Agency email of the quote's agency person, as instant quote reads it
     * (TbEmailInfo::getEmail()).
     */
    public function getAgencyEmail($agencyPersonId): string
    {
        $agencyPersonId = (int) $agencyPersonId;

        if ($agencyPersonId <= 0) {
            return '';
        }

        return (string) $this->coreDB()->table('tb_emailinfos')
            ->where('n_PersonInfoId_FK', $agencyPersonId)
            ->value('s_EmailAddress');
    }

    /**
     * Agency phone number of the quote's agency person, as instant quote reads it
     * (TbPhoneInfo::getPhone()), formatted as (XXX) XXX-XXXX.
     */
    public function getAgencyPhoneNumber($agencyPersonId): string
    {
        $agencyPersonId = (int) $agencyPersonId;

        if ($agencyPersonId <= 0) {
            return '';
        }

        $phone = $this->coreDB()->table('tb_phoneinfos')
            ->where('n_PersonInfoId_FK', $agencyPersonId)
            ->where('s_PhoneTypeCode', 'Phone')
            ->value('s_PhoneNumber');

        return $phone ? Helper::formatPhone($phone) : '';
    }

    /**
     * Core DB connection (tb_emailinfos / tb_phoneinfos live there). Named explicitly
     * rather than relying on the default connection: the scheduled path switches the
     * default to it (setWorkflowDBConnection()), but the manual path runs through
     * tenants:run, where the default is the tenant's agent-portal DB.
     */
    protected function coreDB(): ConnectionInterface
    {
        return DB::connection(getWorkflowDBConnection());
    }
}
