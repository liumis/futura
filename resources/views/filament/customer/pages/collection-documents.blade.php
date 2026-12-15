<div class="space-y-6">
    @forelse ($this->documentGroups() as $group)
        <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5">
            <h2 class="text-base font-semibold text-gray-950">{{ $group['name'] }}</h2>
            <ul class="mt-3 space-y-1">
                @foreach ($group['files'] as $file)
                    <li>
                        <a
                            href="{{ $file['url'] }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="text-sm font-medium text-primary-600 hover:underline"
                        >{{ $file['name'] }}</a>
                    </li>
                @endforeach
            </ul>
        </section>
    @empty
        <p class="text-sm text-gray-500">No product documents for your collections yet.</p>
    @endforelse
</div>
