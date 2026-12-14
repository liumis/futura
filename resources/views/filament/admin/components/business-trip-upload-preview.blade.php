@if (($files ?? []) !== [])
    <div class="space-y-3">
        @foreach ($files as $file)
            <div class="overflow-hidden rounded-lg border border-gray-200 bg-white">
                <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-3 py-2 text-sm">
                    <span class="min-w-0 truncate font-medium text-gray-900">{{ $file['name'] }}</span>
                    <a
                        href="{{ $file['url'] }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="shrink-0 font-medium text-primary-600 hover:underline"
                    >
                        Open
                    </a>
                </div>
                @if (($file['kind'] ?? '') === 'pdf')
                    <iframe
                        src="{{ $file['url'] }}"
                        title="{{ $file['name'] }}"
                        class="h-[70vh] w-full bg-white"
                    ></iframe>
                @elseif (($file['kind'] ?? '') === 'image')
                    <img
                        src="{{ $file['url'] }}"
                        alt="{{ $file['name'] }}"
                        class="max-h-[70vh] w-full bg-gray-50 object-contain"
                    >
                @endif
            </div>
        @endforeach
    </div>
@endif
