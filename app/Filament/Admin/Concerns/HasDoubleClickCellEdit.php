<?php

namespace App\Filament\Admin\Concerns;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

trait HasDoubleClickCellEdit
{
    /**
     * Field key => config:
     * - label: string
     * - form: Component|Closure(): Component
     * - fill: Closure(Model): mixed
     * - save: Closure(Model, mixed): void
     * - can: ?Closure(Model): bool
     * - description: ?string|Closure(Model): ?string
     *
     * @return array<string, array{
     *     label: string,
     *     form?: Component|\Closure(): Component|mixed,
     *     fill?: \Closure(Model): mixed,
     *     save?: \Closure(Model, mixed): void,
     *     navigate?: \Closure(Model): ?string,
     *     can?: \Closure(Model): bool,
     *     description?: string|\Closure(Model): ?string
     * }>
     */
    abstract protected function doubleClickCellEditFields(): array;

    abstract protected function doubleClickCellEditRecord(string|int $key): ?Model;

    public function openDoubleClickCellEdit(string $recordKey, string $field): void
    {
        $fields = $this->doubleClickCellEditFields();

        if (! isset($fields[$field])) {
            Notification::make()
                ->title('This cell is not editable')
                ->warning()
                ->send();

            return;
        }

        $record = $this->doubleClickCellEditRecord($recordKey);

        if ($record === null) {
            Notification::make()
                ->title('Record not found')
                ->danger()
                ->send();

            return;
        }

        $can = $fields[$field]['can'] ?? null;
        if ($can !== null && ! $can($record)) {
            Notification::make()
                ->title('Cannot edit this field')
                ->body('This record does not support editing '.$fields[$field]['label'].'.')
                ->warning()
                ->send();

            return;
        }

        $navigate = $fields[$field]['navigate'] ?? null;
        if ($navigate !== null) {
            $url = $navigate($record);

            if (! filled($url)) {
                Notification::make()
                    ->title('Cannot open '.$fields[$field]['label'])
                    ->warning()
                    ->send();

                return;
            }

            $this->redirect((string) $url, navigate: true);

            return;
        }

        $this->mountAction('doubleClickCellEdit', [
            'recordKey' => (string) $recordKey,
            'field' => $field,
        ]);
    }

    public function doubleClickCellEditAction(): Action
    {
        return Action::make('doubleClickCellEdit')
            ->modalWidth('md')
            ->modalHeading(function (array $arguments): string {
                $field = (string) ($arguments['field'] ?? '');
                $label = $this->doubleClickCellEditFields()[$field]['label'] ?? 'Value';

                return 'Edit '.$label;
            })
            ->modalDescription(function (array $arguments): ?string {
                $field = (string) ($arguments['field'] ?? '');
                $config = $this->doubleClickCellEditFields()[$field] ?? null;
                if ($config === null) {
                    return null;
                }

                $record = $this->doubleClickCellEditRecord((string) ($arguments['recordKey'] ?? ''));
                if ($record === null) {
                    return null;
                }

                $description = $config['description'] ?? null;
                if ($description instanceof \Closure) {
                    return $description($record);
                }

                return is_string($description) ? $description : null;
            })
            ->fillForm(function (array $arguments): array {
                $field = (string) ($arguments['field'] ?? '');
                $config = $this->doubleClickCellEditFields()[$field] ?? null;
                $record = $this->doubleClickCellEditRecord((string) ($arguments['recordKey'] ?? ''));

                if ($config === null || $record === null || ! isset($config['fill'])) {
                    return ['value' => null];
                }

                return ['value' => ($config['fill'])($record)];
            })
            ->form(function (array $arguments): array {
                $field = (string) ($arguments['field'] ?? '');
                $config = $this->doubleClickCellEditFields()[$field] ?? null;

                if ($config === null || ! isset($config['form'])) {
                    return [];
                }

                $form = $config['form'];
                $component = $form instanceof \Closure ? $form() : $form;

                return [$this->enableEnterToSubmitOnDoubleClickField($component)];
            })
            ->action(function (array $data, array $arguments): void {
                $field = (string) ($arguments['field'] ?? '');
                $config = $this->doubleClickCellEditFields()[$field] ?? null;
                $record = $this->doubleClickCellEditRecord((string) ($arguments['recordKey'] ?? ''));

                if ($config === null || $record === null || ! isset($config['save'])) {
                    Notification::make()
                        ->title('Could not save')
                        ->danger()
                        ->send();

                    return;
                }

                $can = $config['can'] ?? null;
                if ($can !== null && ! $can($record)) {
                    Notification::make()
                        ->title('Cannot edit this field')
                        ->warning()
                        ->send();

                    return;
                }

                try {
                    ($config['save'])($record->fresh() ?? $record, $data['value'] ?? null);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Validation failed')
                        ->body(collect($exception->errors())->flatten()->first() ?: $exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                } catch (Throwable $exception) {
                    report($exception);

                    Notification::make()
                        ->title('Could not save')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                if (method_exists($this, 'resetTable')) {
                    $this->resetTable();
                }

                Notification::make()
                    ->title(($config['label'] ?? 'Value').' updated')
                    ->success()
                    ->send();
            });
    }

    /**
     * Filament modal submit buttons can miss native Enter-to-submit; wire text inputs explicitly.
     */
    protected function enableEnterToSubmitOnDoubleClickField(mixed $component): mixed
    {
        if (! $component instanceof TextInput) {
            return $component;
        }

        return $component->extraInputAttributes([
            // Prefer clicking the modal Submit so validation + Livewire loading match a mouse click.
            'x-on:keydown.enter.prevent.stop' => <<<'JS'
                const root = $el.closest('.fi-modal-window') || $el.closest('form');
                const submit = root?.querySelector('.fi-modal-footer button[type=submit], button[type=submit]');
                if (submit && ! submit.disabled) {
                    submit.click();
                    return;
                }
                if (typeof $wire?.callMountedAction === 'function') {
                    $wire.callMountedAction();
                }
            JS,
        ], merge: true);
    }

    /**
     * @param  array<int|string, mixed>  $rules
     * @param  array<string, string>  $attributes
     */
    protected function doubleClickValidate(mixed $value, array $rules, array $attributes = []): mixed
    {
        $validator = Validator::make(
            ['value' => $value],
            ['value' => $rules],
            [],
            $attributes === [] ? [] : ['value' => $attributes['value'] ?? 'value'],
        );

        return $validator->validate()['value'] ?? $value;
    }
}
