<?php

namespace Taurus\Workflow\Consumer\Nova\GraphQL\SchemaFieldAvailableToFetch;

use Taurus\Workflow\Consumer\Nova\Helper;

/**
 * Placeholders for the User (Adjuster) module.
 *
 * Keys must match the User module `fields` in nova's config/workflowBaseData.php.
 * Adjuster values come from the `user` GraphQL query; Company values come from
 * the tenant's Company Profile (tb_holdingcompanies) via callbacks, since they
 * do not depend on the record.
 */
class User extends AbstractSchema
{
    protected $fieldMapping = [];

    protected $queryName = 'user';

    protected $queryPath;

    public function __construct()
    {
        $this->queryPath = '.'.$this->queryName;
        $this->fieldMapping = $this->initializeFieldMapping();

        // The `user` query is guarded (sanctum / service_api_key); the workflow
        // authenticates with Nova's service API key (WORKFLOW_GRAPHQL_BEARER_TOKEN).
        $token = config('workflow.graphql_bearer_token');
        if ($token) {
            $this->headers['Authorization'] = 'Bearer '.$token;
        }
    }

    public function getFieldMapping(): array
    {
        return $this->fieldMapping;
    }

    public function getQueryName(): string
    {
        return $this->queryName;
    }

    /**
     * Upload As Document saves the letter against the adjuster of each row, so
     * the adjuster's id is fetched even when the template does not use it.
     */
    public function getRequiredPlaceholdersForPostAction(string $postAction): array
    {
        return $postAction === 'uploadAsDocument' ? ['AdjusterId'] : [];
    }

    private function initializeFieldMapping(): array
    {
        return array_merge(
            $this->basicFields(),
            $this->adjusterFields(),
            $this->addressFields('Primary', 'primaryAddress'),
            $this->addressFields('Secondary', 'secondaryAddress'),
            $this->companyFields(),
        );
    }

    /**
     * jq filter for a value, emitted as JSON (`| tojson`).
     *
     * The dispatcher json_decodes what jq prints, so a raw "02134" (ZIP) or
     * "0012345" (licence number) would come back as an int and lose its leading
     * zeros. As JSON it decodes to the exact string; null stays null.
     */
    private function jq(string $path): string
    {
        return "{$this->queryPath}.{$path} | tojson";
    }

    /** A plain `user.<field>` value. */
    private function field(string $graphQLField, ?string $callback = null): array
    {
        $mapping = [
            'GraphQLschemaToReplace' => [$graphQLField => null],
            'jqFilter' => $this->jq($graphQLField),
        ];

        if ($callback) {
            $mapping['parseResultCallback'] = $callback;
        }

        return $mapping;
    }

    /** A `user.<relation>.<field>` value. */
    private function nested(string $relation, string $graphQLField): array
    {
        return [
            'GraphQLschemaToReplace' => [$relation => [$graphQLField => null]],
            'jqFilter' => $this->jq("{$relation}.{$graphQLField}"),
        ];
    }

    /** A value that does not come from GraphQL. */
    private function callback(string $callback): array
    {
        return [
            'GraphQLschemaToReplace' => [],
            'jqFilter' => '',
            'parseResultCallback' => $callback,
        ];
    }

    /**
     * Original keys. Existing workflow conditions and templates use them, so
     * their output is unchanged (Status / UserLevel return raw codes).
     */
    private function basicFields(): array
    {
        return [
            'Email' => $this->field('email'),
            'FirstName' => $this->field('firstName'),
            'LastName' => $this->field('lastName'),
            'FullName' => $this->field('fullName'),
            'UserLevel' => $this->field('level'),
            'Status' => $this->field('status'),
            'Username' => $this->field('username'),
        ];
    }

    private function adjusterFields(): array
    {
        return [
            // Adjuster Information
            'AdjusterId' => $this->field('id'),
            'AdjusterFirstName' => $this->field('firstName'),
            'AdjusterMiddleName' => $this->field('middleName'),
            'AdjusterLastName' => $this->field('lastName'),
            'AdjusterFullName' => $this->field('fullName'),
            'AdjusterLegalName' => $this->field('legalName'),
            'AdjusterScreenName' => $this->field('screenName'),
            'AdjusterUsername' => $this->field('username'),
            'AdjusterUserCode' => $this->field('userCode'),
            'AdjusterStatus' => $this->field('statusLabel'),
            'AdjusterStartDate' => $this->field('startDate', 'formatDateUS'),
            'AdjusterEnrolledDate' => $this->field('createdAt', 'formatDateUS'),
            'AdjusterWYOCode' => $this->field('wyoCode'),

            // Role & Access
            'AdjusterRole' => $this->field('roleName'),
            'AdjusterUserLevelCode' => $this->field('userLevelCode'),
            'AdjusterGroup' => $this->field('groupName'),

            // Contact Information
            'AdjusterEmail' => $this->field('email'),
            'AdjusterPhone' => $this->nested('phoneInfo', 'sPhoneNumber'),
            'AdjusterPhoneCountryCode' => $this->nested('phoneInfo', 'countryCode'),
            'AdjusterWebsite' => $this->field('website'),

            // FCN / License
            'AdjusterFCNNumber' => $this->nested('fcnDocument', 'sDocumentNumber'),
            'AdjusterPnCLicenseNumber' => $this->nested('licenseDocument', 'sDocumentNumber'),
        ];
    }

    /** Adjuster{Primary|Secondary}* keys for one address relation. */
    private function addressFields(string $prefix, string $relation): array
    {
        $fields = [
            'AddressFull' => 'addressFull',
            'Street' => 'street',
            'City' => 'city',
            'State' => 'state',
            'StateCode' => 'stateCode',
            'County' => 'countyName',
            'Zip' => 'zip',
            'ZipSuffix' => 'zipSuffix',
            'Country' => 'country',
        ];

        $mapping = [];
        foreach ($fields as $suffix => $graphQLField) {
            $mapping["Adjuster{$prefix}{$suffix}"] = $this->nested($relation, $graphQLField);
        }

        return $mapping;
    }

    /** Company Profile (tb_holdingcompanies) values. */
    private function companyFields(): array
    {
        return [
            'CompanyName' => $this->callback('resolveCompanyName'),
            'CompanyCode' => $this->callback('resolveCompanyCode'),
            'CompanyAddress' => $this->callback('resolveCompanyAddress'),
            'CompanyPhone' => $this->callback('resolveCompanyPhone'),
            'CompanyEmail' => $this->callback('resolveCompanyEmail'),
            'CompanyWebsite' => $this->callback('resolveCompanyWebsite'),
            'CompanyNAIC' => $this->callback('resolveCompanyNaic'),
            'CompanyMailingAddress' => $this->callback('resolveCompanyMailingAddress'),
            'CompanyMailingCity' => $this->callback('resolveCompanyMailingCity'),
            'CompanyMailingState' => $this->callback('resolveCompanyMailingState'),
            'CompanyMailingZip' => $this->callback('resolveCompanyMailingZip'),
            'CompanyMailingCountry' => $this->callback('resolveCompanyMailingCountry'),
            // Public Company Profile logo URL (was the user's own avatar).
            'CompanyLogo' => $this->callback('resolveCompanyLogo'),
        ];
    }

    public function formatDateUS($date): string
    {
        return Helper::formatDate($date) ?? '';
    }

    public function resolveCompanyName(): string
    {
        return $this->companyValue('s_HoldingCompanyName');
    }

    public function resolveCompanyCode(): string
    {
        return $this->companyValue('s_HoldingCompanyCode');
    }

    public function resolveCompanyAddress(): string
    {
        return $this->companyValue('company_address');
    }

    public function resolveCompanyPhone(): string
    {
        return $this->companyValue('phone_no');
    }

    public function resolveCompanyEmail(): string
    {
        return $this->companyValue('email');
    }

    public function resolveCompanyWebsite(): string
    {
        return $this->companyValue('website_url');
    }

    public function resolveCompanyNaic(): string
    {
        return $this->companyValue('naic_number');
    }

    public function resolveCompanyMailingAddress(): string
    {
        return $this->companyMailingValue('address');
    }

    public function resolveCompanyMailingCity(): string
    {
        return $this->companyMailingValue('city');
    }

    public function resolveCompanyMailingState(): string
    {
        return $this->companyMailingValue('state');
    }

    public function resolveCompanyMailingZip(): string
    {
        return $this->companyMailingValue('zip');
    }

    public function resolveCompanyMailingCountry(): string
    {
        return $this->companyMailingValue('country');
    }

    public function resolveCompanyLogo(): string
    {
        return Helper::parseCompanyLogo();
    }

    private function companyValue(string $column): string
    {
        return (string) (Helper::getHoldingCompanyDetail()?->{$column} ?? '');
    }

    /** Company Profile keeps the mailing address in metadata.payment_mailling_address. */
    private function companyMailingValue(string $key): string
    {
        $meta = json_decode((string) (Helper::getHoldingCompanyDetail()?->metadata ?? ''), true);

        return (string) ($meta['payment_mailling_address'][$key] ?? '');
    }
}
