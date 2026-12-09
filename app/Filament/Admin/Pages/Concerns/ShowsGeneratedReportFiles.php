<?php

namespace App\Filament\Admin\Pages\Concerns;

use App\Services\ReportGeneratedDocuments;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

trait ShowsGeneratedReportFiles
{
    /**
     * Document type name used when generating this report's PDF.
     */
    abstract protected function generatedReportDocumentTypeName(): string;

    /**
     * Period document_date to highlight (e.g. month-end). Null = no period badge.
     */
    protected function generatedReportPeriodDate(): ?Carbon
    {
        return null;
    }

    /**
     * @return Collection<int, array{
     *     id: int,
     *     name: string,
     *     document_date: ?string,
     *     created_at: ?string,
     *     uploader: string,
     *     is_period: bool,
     *     edit_url: string,
     *     file_url: ?string
     * }>
     */
    public function generatedReportFiles(): Collection
    {
        return ReportGeneratedDocuments::list(
            $this->generatedReportDocumentTypeName(),
            $this->generatedReportPeriodDate(),
        );
    }

    public function generatedReportFilesIndexUrl(): string
    {
        return ReportGeneratedDocuments::documentsIndexUrl($this->generatedReportDocumentTypeName());
    }
}
