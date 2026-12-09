<?php

namespace App\Services;

use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class ReportGeneratedDocuments
{
    /**
     * Existing Documents of a report type, newest first.
     * When $periodDate is set, matching period files are listed first and flagged.
     *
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
    public static function list(string $typeName, Carbon|string|null $periodDate = null, int $limit = 15): Collection
    {
        $typeName = trim($typeName);
        if ($typeName === '' || $limit < 1) {
            return collect();
        }

        $typeId = DocumentType::query()->where('name', $typeName)->value('id');
        if ($typeId === null) {
            return collect();
        }

        $periodKey = null;
        if ($periodDate !== null) {
            $periodKey = Carbon::parse($periodDate)->toDateString();
        }

        $documents = Document::query()
            ->with('uploadedBy')
            ->where('document_type_id', $typeId)
            ->orderByDesc('document_date')
            ->orderByDesc('id')
            ->limit(max($limit * 2, 30))
            ->get();

        if ($periodKey !== null) {
            $documents = $documents
                ->sortByDesc(function (Document $document) use ($periodKey): array {
                    $date = self::documentDateString($document);

                    return [
                        $date === $periodKey ? 1 : 0,
                        self::documentTimestamp($document),
                        (int) $document->getKey(),
                    ];
                })
                ->values();
        }

        $rows = [];
        foreach ($documents->take($limit) as $document) {
            if (! $document instanceof Document) {
                continue;
            }

            $date = self::documentDateString($document);
            $uploader = $document->uploadedBy;
            $createdAt = $document->created_at;

            $rows[] = [
                'id' => (int) $document->getKey(),
                'name' => filled($document->name) ? (string) $document->name : ('Document #'.$document->getKey()),
                'document_date' => $date,
                'created_at' => $createdAt !== null ? Carbon::parse($createdAt)->format('Y-m-d H:i') : null,
                'uploader' => $uploader instanceof User
                    ? (filled($uploader->name) ? (string) $uploader->name : '—')
                    : '—',
                'is_period' => $periodKey !== null && $date === $periodKey,
                'edit_url' => DocumentResource::getUrl('edit', ['record' => $document]),
                'file_url' => $document->displayFileUrl(),
            ];
        }

        return collect($rows);
    }

    public static function documentsIndexUrl(?string $typeName = null): string
    {
        $url = DocumentResource::getUrl('index');
        $typeName = trim((string) $typeName);

        if ($typeName === '') {
            return $url;
        }

        $typeId = DocumentType::query()->where('name', $typeName)->value('id');
        if ($typeId === null) {
            return $url;
        }

        return $url.'?'.http_build_query([
            'filters' => [
                'document_type_id' => [
                    'value' => (string) $typeId,
                ],
            ],
        ]);
    }

    private static function documentDateString(Document $document): ?string
    {
        if ($document->document_date === null) {
            return null;
        }

        return Carbon::parse($document->document_date)->toDateString();
    }

    private static function documentTimestamp(Document $document): int
    {
        if ($document->document_date === null) {
            return 0;
        }

        return Carbon::parse($document->document_date)->getTimestamp();
    }
}
