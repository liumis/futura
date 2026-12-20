<div class="mb-4 rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <div>
            <label for="documents-filter-author" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">
                Author
            </label>
            <select
                id="documents-filter-author"
                wire:model.live="authorId"
                class="fi-select-input block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
            >
                <option value="">All</option>
                @foreach ($authors as $id => $name)
                    <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </select>
        </div>

        <div>
            <label for="documents-filter-type" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">
                Type
            </label>
            <select
                id="documents-filter-type"
                wire:model.live="documentTypeId"
                class="fi-select-input block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
            >
                <option value="">All</option>
                @foreach ($types as $id => $name)
                    <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </select>
        </div>

        <div>
            <label for="documents-filter-from" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">
                From
            </label>
            <x-iso-date-input
                id="documents-filter-from"
                wire:model.live="dateFrom"
                class="fi-input block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
            />
        </div>

        <div>
            <label for="documents-filter-until" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">
                Until
            </label>
            <x-iso-date-input
                id="documents-filter-until"
                wire:model.live="dateUntil"
                class="fi-input block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
            />
        </div>

        <div>
            <label for="documents-filter-status" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">
                Status
            </label>
            <select
                id="documents-filter-status"
                wire:model.live="status"
                class="fi-select-input block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
            >
                <option value="">All</option>
                @foreach ($statuses as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <div>
            <label for="documents-filter-file" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">
                File
            </label>
            <select
                id="documents-filter-file"
                wire:model.live="file"
                class="fi-select-input block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
            >
                <option value="">All</option>
                <option value="yes">Yes</option>
                <option value="no">No</option>
            </select>
        </div>
    </div>
</div>
