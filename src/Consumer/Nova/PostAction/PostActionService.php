<?php

namespace Taurus\Workflow\Consumer\Nova\PostAction;

use Taurus\Workflow\Consumer\Nova\PostAction\Handlers\UploadAsDocumentHandler;

/**
 * Runs the post action a workflow action asked for (currently only the
 * Workflow Output action sets one). Called by HandlePostActionEvent.
 *
 * Nova offers the post actions listed under workflowBaseData.baseData.postAction.
 */
class PostActionService
{
    /** @var array<string, class-string> postAction key => handler */
    private array $handlers = [
        'uploadAsDocument' => UploadAsDocumentHandler::class,
    ];

    /**
     * @param  string  $module  Model class the workflow runs on
     * @param  array  $payload  PostActionEvent payload; 'payload' holds one placeholder map per record
     * @param  string  $messageId  Job workflow id (or the email message id)
     * @return array One result per record
     */
    public function execute($module, $payload, $messageId): array
    {
        $postAction = $payload['postAction'] ?? null;

        if (! $postAction) {
            throw new \InvalidArgumentException('Post action is required.');
        }

        $handlerClass = $this->handlers[$postAction] ?? null;

        if (! $handlerClass) {
            throw new \InvalidArgumentException("Unknown post action: {$postAction}");
        }

        $handler = app($handlerClass);
        $records = $payload['payload'] ?? [];
        unset($payload['payload']);

        $results = [];
        foreach ($records as $index => $placeholders) {
            // One failing record (e.g. an adjuster without a person record) must not
            // stop the documents of the others.
            try {
                $results[] = $handler->execute((string) $module, $payload, (array) $placeholders, (string) $messageId);
            } catch (\Throwable $e) {
                \Log::error("WORKFLOW - Post action {$postAction} failed for record #{$index}: ".$e->getMessage());
                $results[] = ['status' => false, 'message' => $e->getMessage()];
            }
        }

        return $results;
    }
}
