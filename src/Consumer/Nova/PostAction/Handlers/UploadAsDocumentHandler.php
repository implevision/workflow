<?php

namespace Taurus\Workflow\Consumer\Nova\PostAction\Handlers;

use App\Models\User;
use App\Services\AdjusterDocumentService;
use Taurus\Workflow\Consumer\Nova\PostAction\LetterPdfRenderer;

/**
 * "Upload As Document": renders the letter for one record and saves the PDF to
 * that adjuster's documents (tb_documents) with the document type chosen in the
 * workflow builder. Storage is Nova's AdjusterDocumentService.
 *
 * Only User (adjuster) workflows are supported; the builder offers the action
 * on that module only (workflowBaseData postAction.uploadAsDocument.modules).
 */
class UploadAsDocumentHandler
{
    public function __construct(private LetterPdfRenderer $renderer) {}

    public function execute(string $module, array $payload, array $placeholders, string $messageId): array
    {
        if (! is_a($module, User::class, true)) {
            throw new \InvalidArgumentException("Upload As Document is only available on User workflows, not {$module}.");
        }

        $userId = $this->resolveUserId($payload, $placeholders);
        $actionPayload = $payload['actionPayload'] ?? [];

        $docTypeId = filter_var($actionPayload['documentId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($docTypeId === false) {
            throw new \InvalidArgumentException('A document type is required to upload the document.');
        }

        $pdf = $this->renderer->render([
            'html' => $payload['emailTemplate'] ?? '',
            'letterEditorMode' => $payload['letterEditorMode'] ?? null,
            'pdfS3Key' => $payload['pdfS3Key'] ?? null,
            'pdfPlaceholders' => $payload['pdfPlaceholders'] ?? [],
        ], $placeholders);

        $documentName = trim((string) ($actionPayload['documentName'] ?? ''))
            ?: trim((string) ($actionPayload['templateName'] ?? ''))
            ?: 'Workflow Letter';

        $document = app(AdjusterDocumentService::class)
            ->storeGeneratedPdf($userId, $pdf, $docTypeId, $documentName);

        \Log::info('WORKFLOW - Upload As Document: saved', [
            'userId' => $userId,
            'documentId' => $document->n_DocumentId_PK,
            'messageId' => $messageId,
        ]);

        return ['status' => true, 'userId' => $userId, 'documentId' => $document->n_DocumentId_PK];
    }

    /**
     * The adjuster the row belongs to. AdjusterId is always fetched for this post
     * action (User schema getRequiredPlaceholdersForPostAction), which also covers
     * scheduled runs over many adjusters; a record-triggered run falls back to the
     * triggering record.
     */
    private function resolveUserId(array $payload, array $placeholders): int
    {
        foreach ([$placeholders['AdjusterId'] ?? null, $payload['recordIdentifier'] ?? null] as $candidate) {
            $id = filter_var($candidate, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                return $id;
            }
        }

        throw new \InvalidArgumentException('Could not tell which adjuster the document belongs to.');
    }
}
