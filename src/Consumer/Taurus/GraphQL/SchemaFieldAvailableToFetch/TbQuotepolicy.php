<?php

namespace Taurus\Workflow\Consumer\Taurus\GraphQL\SchemaFieldAvailableToFetch;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

    /**
     * Company candidates already read from the core DB, keyed by level and id, so
     * WYOCompanyName and CompanyLogo (and records sharing an agency/product) reuse them.
     */
    protected array $companyCache = [];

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
            // Quotes live in the agent DB, the company is resolved from the core DB in the callback
            'WYOCompanyName' => [
                'GraphQLschemaToReplace' => [
                    'agencyPersonId' => null,
                    'productId' => null,
                ],
                'jqFilter' => "{$this->queryPath}",
                'parseResultCallback' => 'getWYOCompanyName',
            ],
            'CompanyLogo' => [
                'GraphQLschemaToReplace' => [
                    'agencyPersonId' => null,
                    'productId' => null,
                ],
                'jqFilter' => "{$this->queryPath}",
                'parseResultCallback' => 'getCompanyLogo',
            ],
            'CurrentYear' => [
                'GraphQLschemaToReplace' => [],
                'jqFilter' => '',
                'parseResultCallback' => 'getCurrentYear',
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

    public function getCurrentYear(): string
    {
        return date('Y');
    }

    /**
     * WYO company name of the quote: the agency's branded company name, else the
     * product's holding company name, else the default holding company name.
     */
    public function getWYOCompanyName($quote): string
    {
        foreach ($this->getCompanySources($quote) as $company) {
            if (! empty($company['name'])) {
                return (string) $company['name'];
            }
        }

        return '';
    }

    /**
     * Company logo of the quote, picked in the same order as getWYOCompanyName(). A
     * public logo URL wins over a private one at each level, and a private one is
     * signed as a temporary S3 URL (see Helper::resolveLogoUrl()).
     */
    public function getCompanyLogo($quote): string
    {
        foreach ($this->getCompanySources($quote) as $company) {
            if (! empty($company['public_logo'])) {
                return (string) Helper::resolveLogoUrl($company['public_logo'], true);
            }

            if (! empty($company['logo'])) {
                return (string) Helper::resolveLogoUrl($company['logo']);
            }
        }

        Log::info('WORKFLOW - failed to fetch logo for quote', (array) $quote);

        return '';
    }

    /**
     * Company candidates for the quote, most specific first, each as
     * ['name' => ..., 'logo' => ..., 'public_logo' => ...]. Read from the core DB.
     * Yielded lazily, so later levels are only queried when an earlier one lacks the field.
     */
    protected function getCompanySources($quote): \Generator
    {
        $quote = is_array($quote) ? $quote : [];
        $agencyPersonId = (int) ($quote['agencyPersonId'] ?? 0);
        $productId = (int) ($quote['productId'] ?? 0);

        if ($agencyPersonId > 0) {
            yield $this->companyCache['branded'][$agencyPersonId] ??= $this->toCompany(
                $this->coreDB()->table('tb_personrelations as r')
                    ->join('tb_companies as c', 'c.n_Personinfo_FK', '=', 'r.n_ParentPersonId_FK')
                    ->where('r.n_ChildPersonId_FK', $agencyPersonId)
                    ->where('r.s_RelationTypeCode', 'BRANDEDCMP')
                    ->where('r.s_InverseRelationTypeCode', 'AGENCY')
                    ->first(['c.s_CompanyName as name', 'c.logo_url as logo', 'c.public_logo_url as public_logo'])
            );
        }

        if ($productId > 0) {
            yield $this->companyCache['product'][$productId] ??= $this->toCompany(
                $this->coreDB()->table('tb_products as p')
                    ->join('tb_holdingcompanies as h', 'h.n_HoldingCompanyId_PK', '=', 'p.holding_company_id')
                    ->where('p.n_ProductId_PK', $productId)
                    ->first(['h.s_HoldingCompanyName as name', 'h.logo_url as logo', 'h.public_logo_url as public_logo'])
            );
        }

        yield $this->companyCache['default'] ??= $this->toCompany(
            $this->coreDB()->table('tb_holdingcompanies')
                ->first(['s_HoldingCompanyName as name', 'logo_url as logo', 'public_logo_url as public_logo'])
        );
    }

    private function toCompany(?object $row): array
    {
        return [
            'name' => $row->name ?? null,
            'logo' => $row->logo ?? null,
            'public_logo' => $row->public_logo ?? null,
        ];
    }
}
