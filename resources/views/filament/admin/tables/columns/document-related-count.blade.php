@php
    /** @var \App\Models\Document $record */
    $count = $record->linkedDocumentsCount();
@endphp

@if ($count > 0)
    <button
        type="button"
        class="fi-document-related-count"
        title="{{ $count }} related {{ $count === 1 ? 'document' : 'documents' }}"
        aria-label="Related documents: {{ $count }}"
        wire:click.stop="openRelatedDocuments({{ (int) $record->getKey() }})"
    >
        <x-heroicon-o-link class="fi-document-related-count__icon" aria-hidden="true" />
        <span>{{ $count }}</span>
    </button>
@endif
