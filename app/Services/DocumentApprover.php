<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Models\User;
use App\Services\Impersonation;
use Barryvdh\DomPDF\Facade\Pdf;
use setasign\Fpdi\Fpdi;

class DocumentApprover
{
    public static function approve(Document $document, User $approver, string $ip, string $userAgent): Document
    {
        if ($document->flag_approved) {
            throw new \RuntimeException('Document is already approved and locked.');
        }

        if (! DocumentBinaryStore::hasFile($document)) {
            throw new \RuntimeException('Document file is missing.');
        }

        $document = DocumentPdfEnsure::ensure($document->fresh(['documentType']));

        $binary = DocumentBinaryStore::getBinary($document);
        $contentHash = hash('sha256', $binary);
        $isPdf = DocumentBinaryStore::isPdf($document, $binary);

        $approvedBinary = null;
        $approvedFileName = null;

        if ($isPdf) {
            try {
                $approvedBinary = self::stampPdfBinary($binary, $approver);
                $approvedFileName = self::approvedFileName($document, 'pdf');
            } catch (\Throwable) {
                $approvedBinary = self::approvalCertificateBinary($document, $approver, $ip, $userAgent, $contentHash);
                $approvedFileName = self::approvedFileName($document, 'approval.pdf');
            }
        } else {
            $approvedBinary = self::approvalCertificateBinary($document, $approver, $ip, $userAgent, $contentHash);
            $approvedFileName = self::approvedFileName($document, 'approval.pdf');
        }

        $pdfHash = hash('sha256', $approvedBinary);
        DocumentTypeRequiredPeopleApplier::withoutApplying(function () use ($document, $approvedBinary, $approvedFileName): void {
            DocumentBinaryStore::storeWorkflowPdf($document->fresh(['documentType']), $approvedBinary, $approvedFileName);
        });

        $approval = [
            'flag_approved' => true,
            'user_approved_id' => $approver->id,
            'approval_date' => now(),
            'confirmed_ip' => $ip,
            'confirmed_user_agent' => $userAgent,
            'content_hash' => $contentHash,
            'pdf_hash' => $pdfHash,
            'approved_file_path' => null,
            'file_path' => null,
        ];

        $ownerId = (int) ($document->user_uploaded_id ?? 0);
        $impersonatorId = Impersonation::impersonatorId();
        if ($ownerId <= 0 || ($impersonatorId !== null && $ownerId === $impersonatorId)) {
            $approval['user_uploaded_id'] = $approver->id;
        }

        $document->update($approval);

        DocumentStatusService::syncApproved($document->fresh(['approvedBy']) ?? $document);

        return $document->fresh(['uploadedBy', 'approvedBy', 'documentType']);
    }

    private static function approvedFileName(Document $document, string $suffix): string
    {
        $base = filled($document->name) ? (string) $document->name : 'document';
        $base = SharepointGraphClient::make()->sanitizeFileName($base);
        $base = pathinfo($base, PATHINFO_FILENAME) ?: 'document';

        if ($suffix === 'pdf') {
            return $base.'-approved.pdf';
        }

        return $base.'-'.$suffix;
    }

    /**
     * Stamp an approval box onto the first page of a PDF binary.
     */
    public static function stampPdf(string $binary, User $approver): string
    {
        return self::stampPdfBinary($binary, $approver);
    }

    private static function stampPdfBinary(string $binary, User $approver): string
    {
        $tempOriginal = tempnam(sys_get_temp_dir(), 'doc_src_');
        $tempOutput = tempnam(sys_get_temp_dir(), 'doc_out_');

        if ($tempOriginal === false || $tempOutput === false) {
            throw new \RuntimeException('Could not create temporary files for PDF approval.');
        }

        $sourcePath = $tempOriginal.'.pdf';
        $outputPath = $tempOutput.'.pdf';
        @unlink($tempOriginal);
        @unlink($tempOutput);

        file_put_contents($sourcePath, $binary);

        try {
            $pdf = new Fpdi();
            $pageCount = $pdf->setSourceFile($sourcePath);

            for ($page = 1; $page <= $pageCount; $page++) {
                $template = $pdf->importPage($page);
                $size = $pdf->getTemplateSize($template);
                $orientation = ($size['width'] > $size['height']) ? 'L' : 'P';
                $pdf->AddPage($orientation, [$size['width'], $size['height']]);
                $pdf->useTemplate($template);

                if ($page === 1) {
                    self::drawSignatureStamp($pdf, $approver, $sourcePath);
                }
            }

            $pdf->Output('F', $outputPath);
            $stamped = file_get_contents($outputPath);

            if ($stamped === false) {
                throw new \RuntimeException('Failed to read stamped PDF.');
            }

            return $stamped;
        } finally {
            @unlink($sourcePath);
            @unlink($outputPath);
        }
    }

    private static function drawSignatureStamp(Fpdi $pdf, User $approver, string $sourcePath): void
    {
        $stampPath = tempnam(sys_get_temp_dir(), 'doc_stamp_');
        if ($stampPath === false) {
            throw new \RuntimeException('Could not create a temporary approval stamp.');
        }

        $stampPdf = $stampPath.'.pdf';
        @unlink($stampPath);
        file_put_contents($stampPdf, self::approvalStampBinary($approver));

        try {
            $pdf->setSourceFile($stampPdf);
            $stamp = $pdf->importPage(1);
            $size = $pdf->getTemplateSize($stamp);
            $pdf->useTemplate($stamp, 7, 7, $size['width'], $size['height']);
            $pdf->setSourceFile($sourcePath);
        } finally {
            @unlink($stampPdf);
        }
    }

    private static function approvalStampBinary(User $approver): string
    {
        $labels = DocumentTemplate::bilingualLabels(DocumentTemplate::KEY_DOCUMENT_APPROVAL_CERTIFICATE, [
            'stamp_title' => 'Patvirtinta',
            'purpose' => 'Paskirtis: Patvirtinimas',
        ], [
            'stamp_title' => 'Approved',
            'purpose' => 'Purpose: Approval',
        ]);

        $html = view('pdf.document-approval-stamp', [
            'stampTitle' => $labels['stamp_title'],
            'approverName' => mb_strtoupper(self::personName($approver), 'UTF-8'),
            'timestampLabel' => self::approvalTimestamp(),
            'purposeLabel' => $labels['purpose'],
        ])->render();

        return Pdf::loadHTML($html)
            ->setPaper([0, 0, 230, 68], 'portrait')
            ->output();
    }

    private static function approvalTimestamp(): string
    {
        $hours = intdiv((int) now()->format('Z'), 3600);
        $gmt = 'GMT'.($hours >= 0 ? '+'.$hours : (string) $hours);

        return now()->format('Y-m-d H:i:s').' '.$gmt;
    }

    private static function approvalCertificateBinary(
        Document $document,
        User $approver,
        string $ip,
        string $userAgent,
        string $contentHash,
    ): string {
        $labels = DocumentTemplate::bilingualLabels(DocumentTemplate::KEY_DOCUMENT_APPROVAL_CERTIFICATE, [
            'stamp_title' => 'Patvirtinta',
            'purpose' => 'Paskirtis: Patvirtinimas',
        ], [
            'stamp_title' => 'Approved',
            'purpose' => 'Purpose: Approval',
        ]);

        $html = view('pdf.document-approval', [
            'document' => $document->loadMissing(['documentType', 'uploadedBy']),
            'approver' => $approver,
            'ip' => $ip,
            'userAgent' => $userAgent,
            'contentHash' => $contentHash,
            'approvedAt' => now(),
            'timestampLabel' => self::approvalTimestamp(),
            'approverName' => mb_strtoupper(self::personName($approver), 'UTF-8'),
            'stampTitle' => $labels['stamp_title'],
            'purposeLabel' => $labels['purpose'],
        ])->render();

        return Pdf::loadHTML($html)->setPaper('a4', 'portrait')->output();
    }

    private static function personName(User $user): string
    {
        $fullName = $user->fullName();

        return $fullName !== '' ? $fullName : '—';
    }
}
