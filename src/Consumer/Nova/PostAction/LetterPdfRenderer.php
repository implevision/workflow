<?php

namespace Taurus\Workflow\Consumer\Nova\PostAction;

use Taurus\Workflow\Consumer\Nova\Helper;
use Taurus\Workflow\Services\WorkflowActions\Helpers\WorkflowOutput\PrintAsPdf;

/**
 * Renders a letter template to PDF bytes for one record, using the same
 * generation as Print As PDF: PdfStamper for PDF letters, Dompdf for HTML ones.
 */
class LetterPdfRenderer extends PrintAsPdf
{
    /**
     * @param  array  $templateInformation  html, letterEditorMode, pdfS3Key, pdfPlaceholders
     * @param  array  $placeholders  Placeholder values of one record
     */
    public function render(array $templateInformation, array $placeholders): string
    {
        if (($templateInformation['letterEditorMode'] ?? '') === 'PDF') {
            return $this->generateFromPdfTemplate($templateInformation, $placeholders);
        }

        // Dompdf does not fetch remote images, so the logo is inlined.
        if (! empty($placeholders['CompanyLogo'])) {
            $placeholders['CompanyLogo'] = Helper::generateDataImage((string) $placeholders['CompanyLogo']);
        }

        $html = $templateInformation['html'] ?? '';

        if (trim($html) === '') {
            throw new \Exception('Letter template has no content.');
        }

        return $this->htmlToPdf($this->replacePlaceholders($html, $placeholders));
    }
}
