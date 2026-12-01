<?php

namespace Taurus\Workflow\Consumer\Nova\GraphQL\SchemaFieldAvailableToFetch;

class AbstractSchema
{
    protected $headers = [];

    protected int $page = 0;

    protected $appendedPlaceHolders = [];

    protected array $queryArgsContext = [];

    public function setAppendedPlaceHolders(array $appendedPlaceHolders)
    {
        $this->appendedPlaceHolders = $appendedPlaceHolders;
    }

    public function getAppendedPlaceHolders(): array
    {
        return $this->appendedPlaceHolders;
    }

    public function setQueryArgsContext(array $queryArgsContext): void
    {
        $this->queryArgsContext = $queryArgsContext;
    }

    public function getQueryArgsContext(): array
    {
        return $this->queryArgsContext;
    }

    public function setHeaders(array $headers)
    {
        $this->headers = $headers;
    }

    public function setPage(int $page): void
    {
        $this->page = $page;
    }

    public function getHeaders()
    {
        return $this->headers;
    }

    public function getQueryArgs(): array
    {
        return [];
    }

    /**
     * Maps condition relation names (HAS) to the GraphQL fields they filter.
     * See the Taurus AbstractSchema for details.
     */
    public function getRelationFieldMap(): array
    {
        return [];
    }

    /**
     * Nova modules query a single record directly under the query root
     * (no `{data: [...], paginatorInfo: {...}}` wrapper), so pagination
     * doesn't apply by default. Override to return true for a module whose
     * query does return a page of records.
     */
    public function supportsPagination(): bool
    {
        return false;
    }

    /**
     * Nova modules don't support pagination by default (see
     * supportsPagination()), so their queries never request paginatorInfo —
     * there's nothing to check it against. Override alongside
     * supportsPagination() for a module that does paginate.
     */
    public function getNextPageArgs(array $response, array $currentArgs): ?array
    {
        return null;
    }

    public function hasCustomRecordExtraction(): bool
    {
        return false;
    }

    /**
     * Placeholders always fetched for CREATE_RECORD actions, on top of the ones the
     * action's field mapping uses, so the create-record handler can link the created
     * record back to the source row (e.g. the source row's Id).
     */
    public function getRequiredPlaceholdersForCreateRecord(): array
    {
        return [];
    }

    /**
     * Placeholders always fetched when a Workflow Output action has the given post
     * action, so the post action knows which record each row is (e.g. the adjuster
     * a document is saved against).
     */
    public function getRequiredPlaceholdersForPostAction(string $postAction): array
    {
        return [];
    }

    public function getRecordsFromResponse(array $response): array
    {
        return [];
    }

    protected function buildLoopRows(array|string $items, callable $rowMapper): array
    {
        if (\is_string($items)) {
            $items = json_decode($items, true);
        }

        if (! \is_array($items)) {
            return [];
        }

        return array_values(array_map($rowMapper, array_filter($items, 'is_array')));
    }

    protected function wrapFieldMappingSchemaUnderData(array $fieldMapping): array
    {
        foreach ($fieldMapping as &$mapping) {
            if (! empty($mapping['GraphQLschemaToReplace'])) {
                $mapping['GraphQLschemaToReplace'] = ['data' => $mapping['GraphQLschemaToReplace']];
            }
        }
        unset($mapping);

        return $fieldMapping;
    }

    public function fetchAllData($client, $builder, array $schemaData, array $graphQLQuery): array
    {
        return [];
    }
}
