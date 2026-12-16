<?php

namespace App\Filament\Admin\Resources\Employees\Concerns;

use App\Models\Employee;
use App\Models\EmployeeChild;
use App\Services\EmployeeChildBirthCertificateService;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

trait SavesEmployeeChildBirthCertificates
{
    /**
     * @var list<array{child_id: ?int, birthdate: ?string, path: string}>
     */
    protected array $pendingBirthCertificateUploads = [];

    /**
     * Capture repeater upload paths before relationship state is cleaned.
     */
    protected function captureBirthCertificateUploads(): void
    {
        $this->pendingBirthCertificateUploads = [];

        $raw = method_exists($this->form, 'getRawState')
            ? ($this->form->getRawState()['children'] ?? [])
            : (data_get($this->data, 'children') ?? []);

        if (! is_array($raw)) {
            return;
        }

        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }

            $upload = $row['birth_certificate_upload'] ?? null;
            $path = is_array($upload) ? ($upload[0] ?? null) : $upload;
            if (! is_string($path) || $path === '') {
                continue;
            }

            $this->pendingBirthCertificateUploads[] = [
                'child_id' => filled($row['id'] ?? null) ? (int) $row['id'] : null,
                'birthdate' => filled($row['birthdate'] ?? null) ? (string) $row['birthdate'] : null,
                'path' => $path,
            ];
        }
    }

    protected function persistBirthCertificateUploads(): void
    {
        $uploads = $this->pendingBirthCertificateUploads;
        $this->pendingBirthCertificateUploads = [];

        if ($uploads === []) {
            return;
        }

        /** @var Employee $employee */
        $employee = $this->record;
        $employee->load('children.birthCertificateDocument');

        $attached = 0;
        $errors = [];

        foreach ($uploads as $upload) {
            $child = $this->resolveChildForUpload($employee, $upload['child_id'], $upload['birthdate']);
            if ($child === null) {
                $errors[] = 'Could not match child for birth certificate upload.';

                continue;
            }

            $absolute = Storage::disk('local')->path($upload['path']);
            if (! is_file($absolute)) {
                $errors[] = 'Birth certificate file missing on disk.';

                continue;
            }

            try {
                EmployeeChildBirthCertificateService::attachFromLocalPath(
                    $child,
                    $absolute,
                    auth()->user(),
                );
                $attached++;
            } catch (\Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        if ($attached > 0) {
            Notification::make()
                ->title($attached === 1 ? 'Birth certificate uploaded' : $attached.' birth certificates uploaded')
                ->body('Scan stored on SharePoint.')
                ->success()
                ->send();
        }

        foreach (array_unique($errors) as $message) {
            Notification::make()
                ->title('Could not upload birth certificate')
                ->body($message)
                ->danger()
                ->send();
        }
    }

    protected function resolveChildForUpload(Employee $employee, ?int $childId, ?string $birthdate): ?EmployeeChild
    {
        if ($childId !== null) {
            $byId = $employee->children->firstWhere('id', $childId);
            if ($byId instanceof EmployeeChild) {
                return $byId;
            }
        }

        if ($birthdate === null || $birthdate === '') {
            return null;
        }

        $matches = $employee->children
            ->filter(function (EmployeeChild $child) use ($birthdate): bool {
                $value = $child->birthdate;

                if ($value instanceof Carbon) {
                    return $value->toDateString() === $birthdate;
                }

                return filled($value) && (string) $value === $birthdate;
            })
            ->values();

        if ($matches->count() === 1) {
            $only = $matches->first();

            return $only instanceof EmployeeChild ? $only : null;
        }

        $withoutCertificate = $matches->first(
            fn (EmployeeChild $child): bool => $child->birth_certificate_document_id === null
        );
        if ($withoutCertificate instanceof EmployeeChild) {
            return $withoutCertificate;
        }

        $latest = $matches->sortByDesc('id')->first();

        return $latest instanceof EmployeeChild ? $latest : null;
    }
}
