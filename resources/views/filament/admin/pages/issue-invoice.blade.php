<x-filament-panels::page>
    <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
        <p class="mb-4 text-sm text-gray-600 dark:text-gray-300">
            Issue an outgoing invoice (services or other income) with the next number from the default series (e.g. FTE). A bilingual PDF is generated and stored on SharePoint.
        </p>

        <form wire:submit="create" class="space-y-4">
            {{ $this->form }}

            <div class="flex justify-end gap-2">
                <x-filament::button type="submit" size="lg" color="primary">
                    Issue invoice
                </x-filament::button>
            </div>
        </form>
    </div>
</x-filament-panels::page>
