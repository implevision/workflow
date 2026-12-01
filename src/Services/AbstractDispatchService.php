<?php

namespace Taurus\Workflow\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Taurus\Workflow\Models\WorkflowLog;
use Taurus\Workflow\Repositories\Contracts\WorkflowLogRepositoryInterface;
use Taurus\Workflow\Repositories\Eloquent\JobWorkflowRepository;
use Taurus\Workflow\Services\AWS\S3;
use Taurus\Workflow\Services\GraphQL\Client as GraphQLClient;
use Taurus\Workflow\Services\GraphQL\GraphQLSchemaBuilderService;
use Taurus\Workflow\Services\WorkflowActions\AbstractWorkflowAction;
use Taurus\Workflow\Services\WorkflowActions\AnalyzeWithAiAction;
use Taurus\Workflow\Services\WorkflowActions\CreateRecordAction;
use Taurus\Workflow\Services\WorkflowActions\EmailAction;
use Taurus\Workflow\Services\WorkflowActions\Helpers\Email\EmailAddressValidator;
use Taurus\Workflow\Services\WorkflowActions\WebhookAction;
use Taurus\Workflow\Services\WorkflowActions\WorkflowOutputAction;

/**
 * Class AbstractDispatchService
 *
 * Shared execution pipeline for the workflow dispatch engines
 * (DispatchWorkflowService and DispatchManualWorkflowService).
 *
 * Holds the parts of the dispatch pipeline that are identical in both engines:
 * job-workflow and workflow-log row creation, action instantiation, placeholder
 * requirement resolution, GraphQL query building/execution/parsing, mandate-data
 * validation and email-recipient resolution.
 *
 * Anything that is specific to one engine - the workflow configuration loading,
 * condition looping, pagination and custom record extraction (DispatchWorkflowService),
 * or the caller-supplied action configs (DispatchManualWorkflowService) - stays in
 * the concrete class.
 *
 * @property JobWorkflowRepository $jobWorkflowRepo Repository used to create the job-workflow tracking rows.
 * @property WorkflowLogRepositoryInterface $workflowLogRepo Repository used to create and complete the workflow-log rows.
 * @property WorkflowService $workflowService Provides the module GraphQL mappings, template info, query builders and error logging.
 * @property int $workflowId The saved workflow being run; 0 for a manual run.
 * @property int $jobWorkflowId The job-workflow row tracking this run, set once creation succeeds.
 * @property string $module Module the run operates on, used to resolve its GraphQL mapping and template info.
 * @property mixed $moduleSchema The module's GraphQL schema object for this run, created on first use.
 * @property int|string $recordIdentifier Identifier of the record the run targets; 0 when not scoped to one record.
 * @property int|string|null $userId The user who triggered the run, or null when triggered by the system.
 * @property string $logPrefix Prefix on every log line, so the two engines stay distinguishable.
 */
abstract class AbstractDispatchService
{
    /**
     * Every action type the dispatch engines can run, and what each one needs:
     * the class to build, the label used in log lines, and whether the module's
     * extended template info applies to it.
     *
     * This is the single source of truth for action types - supported types, class
     * resolution and log labels are all derived from it.
     */
    protected const ACTIONS = [
        'EMAIL' => [
            'class' => EmailAction::class,
            'label' => 'email',
            'usesTemplateInfo' => true,
        ],
        'WEB_HOOK' => [
            'class' => WebhookAction::class,
            'label' => 'webhook',
            'usesTemplateInfo' => false,
        ],
        'WORKFLOW_OUTPUT' => [
            'class' => WorkflowOutputAction::class,
            'label' => 'workflow output',
            'usesTemplateInfo' => true,
        ],
        'CREATE_RECORD' => [
            'class' => CreateRecordAction::class,
            'label' => 'create record',
            'usesTemplateInfo' => false,
        ],
        'ANALYZE_WITH_AI' => [
            'class' => AnalyzeWithAiAction::class,
            'label' => 'analyze with ai',
            'usesTemplateInfo' => false,
        ],
    ];

    protected $jobWorkflowRepo;

    protected $workflowLogRepo;

    protected $workflowService;

    protected int $workflowId = 0;

    protected int $jobWorkflowId = 0;

    protected string $module = '';

    protected $moduleSchema = null;

    protected int|string $recordIdentifier = 0;

    protected int|string|null $userId = null;

    protected string $logPrefix = 'WORKFLOW';

    /**
     * Runs the engine. Return type differs per engine, so it is left unconstrained here.
     */
    abstract public function dispatch();

    /**
     * Resolves the container services shared by both engines.
     */
    protected function initializeServices(): void
    {
        $this->jobWorkflowRepo = app(JobWorkflowRepository::class);
        $this->workflowLogRepo = app(WorkflowLogRepositoryInterface::class);
        $this->workflowService = app(WorkflowService::class);
    }

    /**
     * The module's GraphQL schema object for this run, created on first use.
     *
     * Everything the object is built from - the module, the appended placeholders and
     * whatever configureModuleSchema() seeds - is fixed for the whole run, so a single
     * instance serves every action.
     */
    protected function moduleSchema()
    {
        if ($this->moduleSchema === null) {
            $this->moduleSchema = $this->workflowService->getGraphQLQueryMappingService(
                $this->module,
                $this->appendedPlaceHolders()
            );
            $this->configureModuleSchema($this->moduleSchema);
        }

        return $this->moduleSchema;
    }

    /**
     * The module's field mapping plus its consumer's common placeholders, if any
     * (only Taurus has them, see Taurus CommonPlaceholders). A module mapping the
     * same placeholder wins.
     */
    protected function fieldMapping(): array
    {
        return $this->moduleSchema()->getFieldMapping() + $this->commonFieldMapping();
    }

    /**
     * Common placeholder mapping of this run's schema; empty for consumers whose
     * schemas do not use CommonPlaceholders (currently Nova, which is out of scope).
     */
    protected function commonFieldMapping(): array
    {
        $moduleSchema = $this->moduleSchema();

        return method_exists($moduleSchema, 'getCommonFieldMapping') ? $moduleSchema->getCommonFieldMapping() : [];
    }

    /**
     * Resolves the common placeholders among $listOfRequiredData, for rows that do
     * not go through parseGraphQLResponse(). Common placeholders come from callbacks
     * only, so no GraphQL response is needed.
     */
    protected function resolveCommonPlaceholders(array $listOfRequiredData): array
    {
        $moduleSchema = $this->moduleSchema();
        $resolved = [];

        foreach (array_intersect_key($this->commonFieldMapping(), array_flip($listOfRequiredData)) as $placeHolder => $mapping) {
            $callback = $mapping['parseResultCallback'] ?? null;
            $resolved[$placeHolder] = $callback && method_exists($moduleSchema, $callback) ? $moduleSchema->$callback() : '';
        }

        return $resolved;
    }

    /**
     * Placeholders seeded into the schema object when it is created. Only the
     * configured-workflow engine has them.
     */
    protected function appendedPlaceHolders(): array
    {
        return [];
    }

    /**
     * Hook to seed engine-specific state on the freshly created schema object, before
     * anything reads from it. No-op by default.
     *
     * @param  mixed  $moduleSchema  The newly created schema object.
     */
    protected function configureModuleSchema($moduleSchema): void
    {
        // Nothing to seed by default.
    }

    /**
     * Page of records this run requests, for modules that paginate.
     */
    protected function currentPage(): int
    {
        return 0;
    }

    /**
     * Creates a job-workflow tracking record in the database, stores its ID on the
     * engine and registers it globally, so the rest of the run can attribute its
     * work to this job.
     *
     * Returns 0 (falsy) on failure so the caller can short-circuit; the error is logged.
     *
     * @param  int|null  $workflowId  The saved workflow id, or null for a manual run.
     * @param  string|null  $referenceId  Optional external reference for the job.
     */
    protected function createJobWorkflowEntry(?int $workflowId, ?string $referenceId = null): int
    {
        try {
            $jobWorkflow = [
                'workflow_id' => $workflowId,
                'status' => 'CREATED',
                'total_no_of_records_to_execute' => 0,
                'total_no_of_records_executed' => 0,
                'response' => [],
                'reference_id' => $referenceId,
            ];

            $this->jobWorkflowId = $this->jobWorkflowRepo->createSingle($jobWorkflow);
            setRunningJobWorkflowId($this->jobWorkflowId);

            return $this->jobWorkflowId;
        } catch (\Exception $e) {
            Log::error("{$this->logPrefix} - Error while creating entry in JOB WORKFLOW table. ".$e->getMessage());

            return 0;
        }
    }

    /**
     * Creates the IN_PROGRESS workflow-log row for an action that is about to run.
     *
     * The record identifier and the triggering user are read from the engine, since
     * both are set up front and are the same for every action in the run. user_id is
     * nullable, so a system-triggered run simply stores null.
     *
     * $actionConfigPayload is only supplied by the manual engine, which records the
     * exact action config it was handed.
     */
    protected function createInProgressLog(
        string $actionType,
        ?array $actionConfigPayload = null
    ): WorkflowLog {
        $attributes = [
            'job_workflow_id' => $this->jobWorkflowId ?: null,
            'workflow_id' => $this->workflowId,
            'record_identifier' => $this->recordIdentifier ?? null,
            'module' => $this->module,
            'status' => WorkflowLog::STATUS_IN_PROGRESS,
            'action_type' => $actionType,
            'user_id' => $this->userId,
        ];

        if ($actionConfigPayload !== null) {
            $attributes['action_config_payload'] = $actionConfigPayload;
        }

        return $this->workflowLogRepo->create($attributes);
    }

    /**
     * Records an error against this run's workflow-log row.
     *
     * Wraps WorkflowService::addWorkflowLog so callers do not repeat the workflow and
     * job-workflow ids, which are fixed for the whole run.
     *
     * @param  string  $errorType  Machine-readable error category, e.g. GRAPHQL_ERROR.
     * @param  mixed  $exception  Message or context recorded alongside the error type.
     */
    protected function addWorkflowLog(string $errorType, $exception = null): void
    {
        $this->workflowService->addWorkflowLog(
            $this->workflowId,
            $this->jobWorkflowId,
            $errorType,
            $exception
        );
    }

    /**
     * Instantiates and initialises the concrete action class for the given type,
     * wiring in the module's extended template info before handle() is called.
     *
     * Returns null for action types outside $supportedActionTypes. Throws
     * RuntimeException when initialisation fails, so the caller can map it to the
     * appropriate loop signal (DispatchWorkflowService skips the rest of the
     * condition; DispatchManualWorkflowService skips to the next selected action).
     *
     * @param  array|null  $supportedActionTypes  Action types this engine accepts;
     *                                            null means every type in ACTIONS.
     *
     * @throws \RuntimeException When the action class fails to initialise.
     */
    protected function instantiateAction(
        string $actionType,
        array $actionPayload,
        ?array $supportedActionTypes = null
    ): ?AbstractWorkflowAction {
        $supportedActionTypes ??= array_keys(self::ACTIONS);

        if (! in_array($actionType, $supportedActionTypes, true) || ! isset(self::ACTIONS[$actionType])) {
            Log::error("{$this->logPrefix} - Error while initiating action. ".$actionType);

            return null;
        }

        $actionConfig = self::ACTIONS[$actionType];

        try {
            $actionClass = $actionConfig['class'];
            $action = app($actionClass, ['action' => $actionType, 'payload' => $actionPayload]);

            if ($actionConfig['usesTemplateInfo']) {
                $action->setExtendedTemplateInfo(
                    $this->workflowService->getExtendedTemplateInfoForModule(
                        $this->module,
                        $actionPayload
                    )
                );
            }

            $action->handle();

            return $action;
        } catch (\Exception $e) {
            $this->addWorkflowLog('ERROR_INITIATING_ACTION', $e->getMessage());
            Log::error("{$this->logPrefix} - Error while initiating ".$this->actionLabel($actionType).' action. '.$e->getMessage());

            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Human readable label for an action type
     */
    private function actionLabel(string $actionType): string
    {
        return self::ACTIONS[$actionType]['label'] ?? $actionType;
    }

    /**
     * Splits appendPlaceHolders into the placeholders that already carry a value and
     * the placeholder keys whose values still need to be fetched from GraphQL.
     *
     * @return array{0: array, 1: array} [$placeHolderWithValues, $placeHolderToExtract]
     */
    protected function partitionPlaceholders(array $appendPlaceHolders): array
    {
        $placeHolderWithValues = [];
        $placeHolderToExtract = [];

        foreach ($appendPlaceHolders as $placeHolderKey => $placeHolderValue) {
            if ($placeHolderValue) { // NO NEED TO EXTRACT IF VALUE IS ALREADY AVAILABLE
                $placeHolderWithValues[$placeHolderKey] = $placeHolderValue;

                continue;
            }

            $placeHolderToExtract[] = $placeHolderKey;
        }

        return [$placeHolderWithValues, $placeHolderToExtract];
    }

    /**
     * The event (record / odyssey action) that triggered this run, or null when the
     * run was not triggered by an event (manual runs, date/time schedules).
     */
    protected function triggerEvent(): ?string
    {
        return null;
    }

    /**
     * Determines which placeholder fields an action needs and which are mandatory.
     *
     * The consumer's placeholders for the triggering event (see triggerEvent()) are
     * added to both lists. For EMAIL actions the recipient placeholder is also
     * required (and mandated) unless the recipient is CUSTOM. $extraPlaceholders is
     * merged into the required list only - it carries DispatchWorkflowService's
     * placeHolderToExtract, which the manual engine has no equivalent of.
     *
     * The event-only placeholders are the event's placeholders the action did not ask
     * for itself (e.g. the uploaded documents for a webhook that never references
     * them). They are fetched and validated, but must not drive WEB_HOOK row expansion.
     * The event's mandate list is also returned on its own, for paths that cannot run
     * the normal validation (the CUSTOM_FEED email send).
     *
     * @return array{0: array, 1: array, 2: array, 3: array} [$listOfRequiredData, $listOfMandateData, $eventOnlyPlaceholders, $eventMandateData]
     */
    protected function resolveActionDataRequirements(
        AbstractWorkflowAction $action,
        string $actionType,
        array $actionPayload,
        array $extraPlaceholders = []
    ): array {
        $actionRequiredData = $action->getListOfRequiredData();
        $listOfMandateData = $action->getListOfMandateData();

        $listOfRequiredData = array_merge($actionRequiredData, $extraPlaceholders);

        // Consumer wise placeholders the triggering event brings along
        $eventOnlyPlaceholders = [];
        $eventMandateData = [];
        $triggerEvent = $this->triggerEvent();
        if ($triggerEvent) {
            $eventPlaceholderService = $this->workflowService->getEventPlaceholderService();
            $eventRequiredData = $eventPlaceholderService->getListOfRequiredData($triggerEvent);
            // Compared with the action's own requirements only: an appended lookup field
            // (e.g. AttachUploadedDocument => '') is not something the action asked for.
            $eventOnlyPlaceholders = array_values(array_diff($eventRequiredData, $actionRequiredData));
            $listOfRequiredData = array_values(array_unique(array_merge(
                $listOfRequiredData,
                $eventRequiredData
            )));
            $eventMandateData = $eventPlaceholderService->getListOfMandateData($triggerEvent);
            $listOfMandateData = array_values(array_unique(array_merge(
                $listOfMandateData,
                $eventMandateData
            )));
        }

        if ($actionType == 'CREATE_RECORD') {
            $listOfRequiredData = array_values(array_unique(array_merge(
                $listOfRequiredData,
                $this->moduleSchema()->getRequiredPlaceholdersForCreateRecord()
            )));
        }

        // A post action may need to know which record each row is (e.g. the adjuster a
        // document is saved against). Only schemas that define the hook take part.
        if ($actionType == 'WORKFLOW_OUTPUT' && ! empty($actionPayload['postAction'])
            && method_exists($this->moduleSchema(), 'getRequiredPlaceholdersForPostAction')) {
            $listOfRequiredData = array_values(array_unique(array_merge(
                $listOfRequiredData,
                $this->moduleSchema()->getRequiredPlaceholdersForPostAction((string) $actionPayload['postAction'])
            )));
        }

        if ($actionType == 'EMAIL' && strtoupper($actionPayload['emailRecipient']) != 'CUSTOM') {
            $listOfRequiredData[] = $listOfMandateData[] = ucfirst($actionPayload['emailRecipient']);
        }

        return [$listOfRequiredData, $listOfMandateData, $eventOnlyPlaceholders, $eventMandateData];
    }

    /**
     * Builds the GraphQL request payload from this run's module schema and executes it.
     *
     * Returns null on failure (the query-build and query-execute steps are logged
     * separately with GRAPHQL_ERROR), or an array with graphQLSchemaBuilder and response.
     */
    protected function buildAndExecuteGraphQLQuery(
        array $listOfRequiredData,
        array $graphQLQuery,
        bool $useHeaders,
        bool $useQueryArgs = false
    ): ?array {
        try {
            $moduleClassForGraphQL = $this->moduleSchema();
            $fieldMapping = $this->fieldMapping();
            $queryName = $moduleClassForGraphQL->getQueryName();
            $graphQLHeaders = $useHeaders ? $moduleClassForGraphQL->getHeaders() : [];

            // The builder accumulates fields, so it stays per-call even though the
            // schema object above is shared for the whole run.
            $graphQLSchemaBuilder = app(GraphQLSchemaBuilderService::class, ['fieldMapping' => $fieldMapping]);
            foreach ($listOfRequiredData as $placeHolder) {
                $graphQLSchemaBuilder->addField($placeHolder);
            }
            $schemaData = $graphQLSchemaBuilder->applyRelationFilters(
                $graphQLSchemaBuilder->getSchema(),
                $graphQLQuery,
                $moduleClassForGraphQL->getRelationFieldMap()
            );

            $queryArgs = $useQueryArgs ? $moduleClassForGraphQL->getQueryArgs() : [];
            $page = $useQueryArgs ? $this->currentPage() : 0;

            $graphQLRequestPayload = $graphQLSchemaBuilder->generateGraphQLQuery(
                $schemaData,
                $queryName,
                $graphQLQuery,
                $queryArgs,
                $page,
                $moduleClassForGraphQL->supportsPagination()
            );
        } catch (\Exception $e) {
            $this->addWorkflowLog('GRAPHQL_ERROR', $e->getMessage());
            Log::error("{$this->logPrefix} - Error while preparing GraphQL query payload - ".$e->getMessage());

            return null;
        }

        try {
            Log::info("{$this->logPrefix} - GraphQL Request Payload: ".$graphQLRequestPayload);

            $graphQLClient = new GraphQLClient($graphQLHeaders);
            $response = $graphQLClient->query($graphQLRequestPayload);

            if (config('app.env') != 'production') {
                Log::info("{$this->logPrefix} - GraphQL Response: ".json_encode($response));
            }
        } catch (\Exception $e) {
            $this->addWorkflowLog('GRAPHQL_ERROR', $e->getMessage());
            Log::error("{$this->logPrefix} - Error while executing GraphQL query - ".$e->getMessage());

            return null;
        }

        return [
            'graphQLSchemaBuilder' => $graphQLSchemaBuilder,
            'response' => $response,
        ];
    }

    /**
     * Iterates the required placeholder keys, extracts each value from the GraphQL
     * response using the configured jqFilter or parseResultCallback, and returns a
     * key-value map of resolved placeholder data.
     *
     * Placeholders with no field mapping resolve to an empty string and are reported
     * via a FIELD_MAPPING_ISSUE workflow log.
     */
    protected function parseGraphQLResponse(
        array $response,
        array $listOfRequiredData,
        GraphQLSchemaBuilderService $graphQLSchemaBuilder,
    ): array {
        $moduleClassForGraphQL = $this->moduleSchema();
        $fieldMapping = $this->fieldMapping();
        $parsedData = [];

        foreach ($listOfRequiredData as $placeHolder) {
            if (! array_key_exists($placeHolder, $fieldMapping)) {
                $this->addWorkflowLog(
                    'FIELD_MAPPING_ISSUE',
                    'Field mapping not found for placeholder: '.$placeHolder
                );
                Log::error("{$this->logPrefix} - Field mapping not found for placeholder: ".$placeHolder);
                $parsedData[$placeHolder] = '';

                continue;
            }

            $jqFilter = $fieldMapping[$placeHolder]['jqFilter'];
            $parseResultCallback = ! empty($fieldMapping[$placeHolder]['parseResultCallback'])
                ? $fieldMapping[$placeHolder]['parseResultCallback']
                : null;

            $placeHolderValue = '';
            if (! $jqFilter && $parseResultCallback) {
                if (method_exists($moduleClassForGraphQL, $parseResultCallback)) {
                    $placeHolderValue = $moduleClassForGraphQL->$parseResultCallback();
                }
            } else {
                $placeHolderValue = $graphQLSchemaBuilder->extractValue($response, $jqFilter);

                if ($placeHolderValue) {
                    $parsedValue = json_decode($placeHolderValue, true);
                    $placeHolderValue = json_last_error() === JSON_ERROR_NONE ? $parsedValue : $placeHolderValue;

                    if ($parseResultCallback) {
                        if (method_exists($moduleClassForGraphQL, $parseResultCallback)) {
                            $placeHolderValue = $moduleClassForGraphQL->$parseResultCallback($placeHolderValue);
                        }
                    }
                }
            }

            $parsedData[$placeHolder] = $placeHolderValue;
        }

        return $parsedData;
    }

    /**
     * Validates each data row against the mandatory-field list and, for EMAIL actions,
     * resolves and validates the recipient address. Rows that fail validation are
     * removed and reported via a workflow log.
     *
     * Returns the filtered rows, or false when no valid row remains so the caller can
     * skip executing the action.
     */
    protected function validateAndFilterData(
        array $data,
        array $listOfMandateData,
        array $actionPayload,
        string $actionType,
        array $placeHolderToExtract = [],
        bool $isPromotionalEmail = false
    ): array|false {
        $hasPriorDataForWorkflow = false;

        foreach ($data as $index => $dataItem) {
            $data[$index]['hasPriorDataForWorkflow'] = true;
            $missingMandateDataRecords = [];

            foreach ($listOfMandateData as $mandateData) {
                if (! isset($dataItem[$mandateData]) || empty($dataItem[$mandateData])) {
                    $data[$index]['hasPriorDataForWorkflow'] = false;
                    $missingMandateDataRecords[] = $mandateData;
                }
            }

            // FROM BUNCH OF RECORDS THERE MUST BE RECORD WHICH HAS MANDATE DATA
            if ($data[$index]['hasPriorDataForWorkflow']) {
                $hasPriorDataForWorkflow = true;
            } else {
                $logContext = [
                    'missingMandateDataRecords' => $missingMandateDataRecords,
                    'data' => $data[$index],
                    'listOfMandateData' => $listOfMandateData,
                ];
                $this->addWorkflowLog('MISSING_MANDATE_DATA', $logContext);
                Log::warning("{$this->logPrefix} - Missing mandate data", $logContext);
                unset($data[$index]);

                continue;
            }

            if ($actionType == 'EMAIL') {
                $emailAddresses = $this->resolveEmailForAction(
                    $actionPayload,
                    $data,
                    $index,
                    $placeHolderToExtract
                );

                if ($emailAddresses === false) {
                    $hasPriorDataForWorkflow = false;
                    unset($data[$index]);

                    continue;
                }

                $emailAddresses = $this->workflowService->applyEmailSupressedByConsumerFilter(
                    $emailAddresses,
                    $isPromotionalEmail
                );

                // Every recipient of the row has unsubscribed, so there is no one to send to
                if (empty($emailAddresses)) {
                    $this->addWorkflowLog(
                        'EMAIL_UNSUBSCRIBED',
                        'All recipients of the record have unsubscribed from emails'
                    );
                    Log::info("{$this->logPrefix} - All recipients have unsubscribed, skipping the record");
                    $hasPriorDataForWorkflow = false;
                    unset($data[$index]);

                    continue;
                }

                $data[$index]['email'] = $emailAddresses;

                // e.g. UnsubscribeURL needs the recipient, which is only known now. A row may
                // come back split into one row per recipient; the extra rows are appended
                // after the loop's copy of $data, so they are not validated again.
                if ($this->commonFieldMapping()) {
                    $recipientRows = $this->moduleSchema()->applyRecipientToCommonPlaceholders($data[$index]);
                    $data[$index] = array_shift($recipientRows);
                    array_push($data, ...$recipientRows);
                }
            }
        }

        if ($hasPriorDataForWorkflow === false && count($data) == 0) {
            return false;
        }

        return $data;
    }

    /**
     * Whether the action's email template is promotional, so its recipients are
     * checked for unsubscribes (see EmailAction::isPromotionalEmail()).
     */
    protected function isPromotionalEmail(AbstractWorkflowAction $action): bool
    {
        return method_exists($action, 'isPromotionalEmail') && $action->isPromotionalEmail();
    }

    /**
     * Determines the recipient email address(es) for an EMAIL action row.
     *
     * In non-production environments the result is passed through the allowlist filter.
     * Malformed addresses are dropped and reported via INVALID_EMAIL_ADDRESS.
     * Returns an array of valid email addresses, or false when the address is missing,
     * blocked or invalid.
     */
    protected function resolveEmailForAction(
        array $actionPayload,
        array $data,
        int $index,
        array $placeHolderToExtract,
    ): array|false {
        if (! empty($actionPayload['emailRecipient']) && strtoupper($actionPayload['emailRecipient']) == 'CUSTOM') {
            $emailPlaceHolderValue = $actionPayload['customEmailRecipients'];
        } else {
            $emailPlaceHolder = ucfirst($actionPayload['emailRecipient']);
            $emailPlaceHolderValue = ! empty($data[$index][$emailPlaceHolder]) ? $data[$index][$emailPlaceHolder] : '';
        }

        if (! empty($placeHolderToExtract['emailRecipient'])) {
            $emailPlaceHolder = ucfirst($placeHolderToExtract['emailRecipient']);
            $emailPlaceHolderValue = ! empty($data[$index][$emailPlaceHolder]) ? $data[$index][$emailPlaceHolder] : '';
        }

        Log::info("{$this->logPrefix} - Actual email address: ".$emailPlaceHolderValue);

        if (! EmailAddressValidator::split($emailPlaceHolderValue)) {
            $this->addWorkflowLog(
                'MISSING_EMAIL_ADDRESS',
                'System was not able to find email address for the record'
            );
            Log::warning("{$this->logPrefix} - Missing email address, skipping the record");

            return false;
        }

        if (config('app.env') != 'production') {
            $emailAddresses = $this->filterEmailForNonProduction($emailPlaceHolderValue, $actionPayload);

            if ($emailAddresses === false) {
                return false;
            }
        } else {
            $emailAddresses = EmailAddressValidator::split($emailPlaceHolderValue);
        }

        return $this->filterInvalidEmailAddresses($emailAddresses);
    }

    /**
     * Drops malformed addresses, logging them as INVALID_EMAIL_ADDRESS.
     *
     * Returns the valid addresses, or false when none is left so the caller drops the row.
     */
    protected function filterInvalidEmailAddresses(array $emailAddresses): array|false
    {
        [$validEmails, $invalidEmails] = EmailAddressValidator::partition($emailAddresses);

        if ($invalidEmails) {
            $implodedEmailList = implode(',', $invalidEmails);
            $this->addWorkflowLog(
                'INVALID_EMAIL_ADDRESS',
                'Invalid email address: '.$implodedEmailList
            );
            Log::error("{$this->logPrefix} - Invalid email address: ".$implodedEmailList);
        }

        return $validEmails ?: false;
    }

    /**
     * Applies the non-production email allowlist. Replaces the resolved address with the
     * configured override (unless the recipient is CUSTOM), then checks the result against
     * the allowed-address and allowed-domain lists.
     *
     * Returns the filtered address array, or false when no address passes - in which case
     * UNAUTHORIZED_EMAIL_ADDRESS is logged and the caller drops the row.
     */
    protected function filterEmailForNonProduction(
        string $emailPlaceHolderValue,
        array $actionPayload,
    ): array|false {
        $sendAllEmailsTo = config('workflow.send_all_workflow_email_to');

        if (
            $sendAllEmailsTo &&
            ! (! empty($actionPayload['emailRecipient']) &&
                strtoupper($actionPayload['emailRecipient']) == 'CUSTOM')
        ) {
            $emailPlaceHolderValue = $sendAllEmailsTo;
        }

        $emailPlaceHolderValue = EmailAddressValidator::split($emailPlaceHolderValue);

        $executeEmailAction = false;
        $allowedEmailAddressList1 = array_intersect($emailPlaceHolderValue, config('workflow.allowed_receiver.email'));
        if (count($allowedEmailAddressList1) > 0) {
            $executeEmailAction = true;
        }

        $allowedEmailAddressList2 = [];
        $allowedEmailShouldEndsWithInNonProduction = array_merge(['@thinktaurus.com'], config('workflow.allowed_receiver.ends_with'));
        foreach ($allowedEmailShouldEndsWithInNonProduction as $endsWith) {
            foreach ((array) $emailPlaceHolderValue as $singleEmail) {
                if (str_ends_with($singleEmail, $endsWith)) {
                    $executeEmailAction = true;
                    $allowedEmailAddressList2[] = $singleEmail;
                }
            }
        }

        $finalList = array_values(array_unique([...$allowedEmailAddressList1, ...$allowedEmailAddressList2]));

        if ($executeEmailAction && count($finalList) > 0) {
            return $finalList;
        }

        $implodedEmailList = implode(',', $emailPlaceHolderValue);
        $this->addWorkflowLog(
            'UNAUTHORIZED_EMAIL_ADDRESS',
            'Email address not allowed in non-production env: '.$implodedEmailList
        );
        Log::error("{$this->logPrefix} - Email address not allowed in non-production env: ".$implodedEmailList);

        return false;
    }

    /**
     * Downloads a feed file from S3 into local storage and returns its local path.
     *
     * @param  string  $s3FilePath  The S3 file path to download.
     *
     * @throws \Exception When the download fails.
     */
    protected function getFileOnLocal(string $s3FilePath): string
    {
        $bucketName = config('workflow.aws_bucket');
        $feedFile = storage_path('app'.$s3FilePath);

        try {
            Storage::makeDirectory(dirname($s3FilePath));
            S3::downloadFile($bucketName, $s3FilePath, $feedFile);
        } catch (\Exception $e) {
            throw new \Exception($e->getMessage());
        }

        return $feedFile;
    }
}
