@php
    /** @var \Illuminate\Support\Collection<int, \App\Models\Document> $documents */
@endphp

@if ($documents->isEmpty())
    <p class="fi-document-related-modal__empty">No related documents.</p>
@else
    <ul class="fi-document-related-modal">
        @foreach ($documents as $document)
            @php
                $fileUrl = $document->displayFileUrl();
                $editUrl = \App\Filament\Admin\Resources\Documents\DocumentResource::getUrl('edit', ['record' => $document]);
            @endphp
            <li class="fi-document-related-modal__item">
                <div class="fi-document-related-modal__text">
                    <a href="{{ $editUrl }}" class="fi-document-related-modal__name">
                        {{ $document->relatedDocumentsLabel() }}
                    </a>
                    <span class="fi-document-related-modal__status">{{ $document->registryStatus()->label() }}</span>
                </div>
                <div class="fi-document-related-modal__actions">
                    @if (filled($fileUrl))
                        <a href="{{ $fileUrl }}" target="_blank" rel="noopener" class="fi-document-related-modal__link">
                            Open file
                        </a>
                    @endif
                    <a href="{{ $editUrl }}" class="fi-document-related-modal__link">
                        Edit
                    </a>
                </div>
            </li>
        @endforeach
    </ul>
@endif
