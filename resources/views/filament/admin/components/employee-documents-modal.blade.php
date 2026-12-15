@php
    /** @var list<array{type_label: string, date: string, name: string, url: ?string}> $rows */
@endphp

<div class="text-sm text-gray-700 dark:text-gray-200">
    @if ($rows === [])
        <p class="text-gray-500 dark:text-gray-400">No documents found for this employee.</p>
    @else
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-800/60">
                    <tr>
                        <th class="px-3 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Type</th>
                        <th class="px-3 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Date</th>
                        <th class="px-3 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Document</th>
                        <th class="px-3 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-900">
                    @foreach ($rows as $row)
                        <tr>
                            <td class="px-3 py-2 whitespace-nowrap font-medium">{{ $row['type_label'] }}</td>
                            <td class="px-3 py-2 whitespace-nowrap">{{ $row['date'] }}</td>
                            <td class="px-3 py-2">{{ $row['name'] }}</td>
                            <td class="px-3 py-2 whitespace-nowrap text-right">
                                @if (filled($row['url']))
                                    <a
                                        href="{{ $row['url'] }}"
                                        class="text-primary-600 hover:underline dark:text-primary-400"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                    >
                                        Open
                                    </a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
