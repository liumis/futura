<?php

namespace App\Filament\Admin\Pages;

use App\Enums\AdminModule;
use App\Enums\CargoStatus;
use App\Enums\NoteStatus;
use App\Enums\OrderStatus;
use App\Enums\TodoStatus;
use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Filament\Admin\Resources\Colors\ColorResource;
use App\Filament\Admin\Resources\DirectoryContacts\DirectoryContactResource;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Filament\Admin\Resources\Notes\NoteResource;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Resources\Reservations\ReservationResource;
use App\Filament\Admin\Resources\Payments\PaymentResource;
use App\Filament\Admin\Resources\RegularPayments\RegularPaymentResource;
use App\Filament\Admin\Resources\Tasks\TaskResource;
use App\Models\Cargo;
use App\Models\Document;
use App\Models\Color;
use App\Models\DirectoryContact;
use App\Models\Invoice;
use App\Models\Note;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\Payment;
use App\Models\RegularPayment;
use App\Models\RegularPaymentPeriod;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\Todo;
use App\Models\User;
use App\Filament\Admin\Concerns\SendsStaffDirectMessages;
use App\Services\DashboardLayout;
use App\Services\TodoStatusWorkflow;
use App\Services\UnbalancedFinanceMonths;
use App\Support\Money;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set as SchemaSet;
use Filament\Support\Enums\IconPosition;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;
use UnitEnum;

class Dashboard extends Page
{
    use SendsStaffDirectMessages;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-home';

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?string $title = 'Dashboard';

    protected static ?string $slug = 'dashboard';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.admin.pages.dashboard';

    private bool $applyingTaskStatus = false;

    public bool $customizingDashboard = false;

    /**
     * @var list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string, limit: int}>}>
     */
    public array $dashboardColumns = [];

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public function mount(): void
    {
        $this->reloadDashboardLayout();
    }

    public function reloadDashboardLayout(): void
    {
        /** @var User|null $user */
        $user = auth()->user();
        $this->dashboardColumns = $user instanceof User
            ? DashboardLayout::forUser($user)
            : DashboardLayout::defaults();
    }

    /**
     * @return array<string, bool>
     */
    public function collapsedBlocksMap(): array
    {
        $map = [];
        foreach ($this->dashboardColumns as $column) {
            foreach ($column['blocks'] as $block) {
                $map[$block['id']] = (bool) $block['collapsed'];
            }
        }

        return $map;
    }

    /**
     * @return array<string, ?string>
     */
    public function backgroundBlocksMap(): array
    {
        $map = [];
        foreach ($this->dashboardColumns as $column) {
            foreach ($column['blocks'] as $block) {
                $map[$block['id']] = DashboardLayout::normalizeBackground($block['background'] ?? null);
            }
        }

        return $map;
    }

    /**
     * @return array<string, int>
     */
    public function limitBlocksMap(): array
    {
        $map = [];
        foreach ($this->dashboardColumns as $column) {
            foreach ($column['blocks'] as $block) {
                $map[$block['id']] = DashboardLayout::normalizeLimit($block['limit'] ?? null, $block['id']);
            }
        }

        return $map;
    }

    public function blockLimit(string $blockId): int
    {
        return $this->limitBlocksMap()[$blockId] ?? DashboardLayout::defaultLimitFor($blockId);
    }

    public function toggleCustomizingDashboard(): void
    {
        if ($this->customizingDashboard) {
            $this->reloadDashboardLayout();
            $this->customizingDashboard = false;

            return;
        }

        $this->reloadDashboardLayout();
        $this->customizingDashboard = true;
    }

    public function toggleDashboardBlock(string $blockId): void
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }

        if (! in_array($blockId, DashboardLayout::blockIds(), true)) {
            return;
        }

        $this->dashboardColumns = DashboardLayout::toggleCollapsed($user, $blockId);
    }

    public function setDashboardBlockCollapsed(string $blockId, bool $collapsed): void
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }

        if (! in_array($blockId, DashboardLayout::blockIds(), true)) {
            return;
        }

        $this->dashboardColumns = DashboardLayout::toggleCollapsed($user, $blockId, $collapsed);
    }

    public function setDashboardBlockBackground(string $blockId, ?string $background): void
    {
        if (! in_array($blockId, DashboardLayout::blockIds(), true)) {
            return;
        }

        $normalized = DashboardLayout::normalizeBackground($background);

        foreach ($this->dashboardColumns as &$column) {
            foreach ($column['blocks'] as &$block) {
                if ($block['id'] !== $blockId) {
                    continue;
                }

                $block['background'] = $normalized;
                break 2;
            }
        }
        unset($column, $block);
    }

    /**
     * @param  list<array{id?: string, blocks?: list<string|array{id?: string}>}>  $payload
     */
    public function reorderDashboardFromClient(array $payload): void
    {
        $collapsed = $this->collapsedBlocksMap();
        $backgrounds = $this->backgroundBlocksMap();
        $limits = $this->limitBlocksMap();
        $known = array_flip(DashboardLayout::blockIds());
        $seen = [];
        $columns = [];

        foreach ($payload as $index => $column) {
            if (! is_array($column)) {
                continue;
            }

            $columnId = trim((string) ($column['id'] ?? ''));
            if ($columnId === '') {
                $columnId = 'col-'.$index;
            }

            $blocks = [];
            foreach ((array) ($column['blocks'] ?? []) as $blockId) {
                $id = is_string($blockId) ? $blockId : (string) ($blockId['id'] ?? '');
                if ($id === '' || ! isset($known[$id]) || isset($seen[$id])) {
                    continue;
                }

                $blocks[] = DashboardLayout::defaultBlock(
                    $id,
                    (bool) ($collapsed[$id] ?? false),
                    $backgrounds[$id] ?? null,
                    $limits[$id] ?? null,
                );
                $seen[$id] = true;
            }

            $columns[] = [
                'id' => $columnId,
                'blocks' => $blocks,
            ];
        }

        $missing = [];
        foreach (DashboardLayout::blockIds() as $blockId) {
            if (isset($seen[$blockId])) {
                continue;
            }

            $missing[] = DashboardLayout::defaultBlock(
                $blockId,
                (bool) ($collapsed[$blockId] ?? false),
                $backgrounds[$blockId] ?? null,
                $limits[$blockId] ?? null,
            );
        }

        if ($missing !== []) {
            if ($columns === []) {
                $columns[] = [
                    'id' => 'ops',
                    'blocks' => $missing,
                ];
            } else {
                $last = array_key_last($columns);
                $columns[$last]['blocks'] = array_merge($columns[$last]['blocks'], $missing);
            }
        }

        $this->dashboardColumns = DashboardLayout::capColumns(array_values($columns));
    }

    public function saveDashboardLayout(): void
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }

        $this->dashboardColumns = DashboardLayout::save($user, $this->dashboardColumns);
        $this->customizingDashboard = false;

        Notification::make()
            ->title('Dashboard layout saved')
            ->success()
            ->send();
    }

    public function resetDashboardLayout(): void
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }

        $this->dashboardColumns = DashboardLayout::reset($user);

        Notification::make()
            ->title('Dashboard layout reset')
            ->success()
            ->send();
    }

    public function addDashboardColumn(): void
    {
        if (count($this->dashboardColumns) >= DashboardLayout::MAX_COLUMNS) {
            Notification::make()
                ->title('Maximum '.DashboardLayout::MAX_COLUMNS.' columns')
                ->body('Keep the layout to three columns — move blocks between them instead.')
                ->warning()
                ->send();

            return;
        }

        $this->dashboardColumns[] = [
            'id' => 'col-'.Str::uuid()->toString(),
            'blocks' => [],
        ];
    }

    public static function shouldRegisterNavigation(): bool
    {
        // Reachable via the brand logo / panel home URL — no sidebar duplicate.
        return false;
    }

    /**
     * @return Collection<int, array{todo: Todo, late: bool, approaching: bool, badge: ?string, url: string}>
     */
    public function getTasks(): Collection
    {
        if (! $this->canSeeModule(AdminModule::Tasks)) {
            return collect();
        }

        return Todo::query()
            ->notArchived()
            ->where('status', '!=', TodoStatus::Done)
            ->whereNotNull('deadline')
            ->with(['responsible', 'project'])
            ->orderBy('deadline')
            ->limit($this->blockLimit(DashboardLayout::BLOCK_TASKS))
            ->get()
            ->map(function (Todo $todo): array {
                $deadline = $todo->deadline;
                $late = $deadline !== null && $deadline->lt(now());
                $approaching = ! $late && $deadline !== null && $deadline->lte(now()->addDays(2));

                return [
                    'todo' => $todo,
                    'late' => $late,
                    'approaching' => $approaching,
                    'badge' => $late ? 'Late' : ($approaching ? 'Soon' : null),
                    'url' => TaskResource::getUrl('edit', ['record' => $todo]),
                ];
            });
    }

    /**
     * Documents waiting for the current user's approval or Dokobit signature.
     *
     * @return Collection<int, array{
     *     document: Document,
     *     url: string,
     *     badge: string,
     *     note: string,
     *     meta: ?string,
     *     pending: bool
     * }>
     */
    public function getMissingApprovals(): Collection
    {
        if (! $this->canSeeModule(AdminModule::Documents)) {
            return collect();
        }

        $user = auth()->user();
        if ($user === null) {
            return collect();
        }

        $userId = (int) $user->getKey();

        return Document::query()
            ->where('flag_approved', false)
            ->with([
                'documentType',
                'approvers',
                'paymentReport.pendingApprovers',
                'dividendPaymentReport.pendingApprovers',
                'documentSigning.signers',
                'contractSigning.signers',
            ])
            ->orderByDesc('document_date')
            ->orderByDesc('id')
            ->limit(max(80, $this->blockLimit(DashboardLayout::BLOCK_MISSING_APPROVALS) * 4))
            ->get()
            ->filter(function (Document $document) use ($user, $userId): bool {
                return $document->currentUserHasPendingApproval($userId)
                    || $document->currentUserCanSign($user);
            })
            ->take($this->blockLimit(DashboardLayout::BLOCK_MISSING_APPROVALS))
            ->map(function (Document $document) use ($user, $userId): array {
                $needsApproval = $document->currentUserHasPendingApproval($userId);
                $needsSignature = $document->currentUserCanSign($user);

                $badge = match (true) {
                    $needsApproval && $needsSignature => 'Approve & sign',
                    $needsSignature => 'Signature',
                    default => 'Approval',
                };

                return [
                    'document' => $document,
                    'url' => DocumentResource::getUrl('edit', ['record' => $document]),
                    'badge' => $badge,
                    'note' => $document->documentType?->name ?? '—',
                    'meta' => $document->documentDateString(),
                    'pending' => true,
                ];
            })
            ->values();
    }

    /**
     * Newest documents in the system (by upload / create time).
     *
     * @return Collection<int, array{document: Document, url: string, note: string, meta: string, pending: bool}>
     */
    public function getNewDocuments(): Collection
    {
        if (! $this->canSeeModule(AdminModule::Documents)) {
            return collect();
        }

        return Document::query()
            ->with(['documentType', 'uploadedBy'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($this->blockLimit(DashboardLayout::BLOCK_NEW_DOCUMENTS))
            ->get()
            ->map(function (Document $document): array {
                $uploader = $document->uploadedBy;
                $uploaderName = null;
                if ($uploader instanceof User) {
                    $name = trim($uploader->fullName());
                    $uploaderName = $name !== ''
                        ? $name
                        : (string) ($uploader->email ?? '—');
                }

                $type = $document->documentType?->name;
                $note = collect([$type, $uploaderName !== null ? 'by '.$uploaderName : null])
                    ->filter(fn (?string $part): bool => filled($part))
                    ->implode(' · ');

                $meta = $document->created_at?->format('Y-m-d H:i')
                    ?? $document->uploaded_on?->format('Y-m-d')
                    ?? '—';

                return [
                    'document' => $document,
                    'url' => DocumentResource::getUrl('edit', ['record' => $document]),
                    'note' => $note !== '' ? $note : '—',
                    'meta' => is_string($meta) ? $meta : '—',
                    'pending' => ! (bool) $document->flag_approved,
                ];
            })
            ->values();
    }

    /**
     * Current user's active sticky notes.
     *
     * @return Collection<int, array{note: Note, preview: string, url: string}>
     */
    public function getNotes(): Collection
    {
        if (! $this->canSeeModule(AdminModule::Tasks)) {
            return collect();
        }

        $userId = auth()->id();
        if ($userId === null) {
            return collect();
        }

        return Note::query()
            ->forUser((int) $userId)
            ->active()
            ->orderByDesc('updated_at')
            ->limit($this->blockLimit(DashboardLayout::BLOCK_NOTES))
            ->get()
            ->map(fn (Note $note): array => [
                'note' => $note,
                'preview' => Str::limit(trim((string) ($note->body ?? '')), 80) ?: '—',
                'url' => NoteResource::getUrl('edit', ['record' => $note]),
            ]);
    }

    public function archiveNote(int $noteId): void
    {
        if (! $this->canSeeModule(AdminModule::Tasks)) {
            Notification::make()
                ->title('No access')
                ->danger()
                ->send();

            return;
        }

        $userId = auth()->id();
        $note = Note::query()
            ->forUser((int) $userId)
            ->find($noteId);

        if ($note === null) {
            Notification::make()
                ->title('Note not found')
                ->danger()
                ->send();

            return;
        }

        if ($note->status === NoteStatus::Archived) {
            return;
        }

        $note->archive();

        Notification::make()
            ->title('Note archived')
            ->success()
            ->send();
    }

    public function createNoteAction(): Action
    {
        return Action::make('createNote')
            ->label('New note')
            ->modalHeading('New note')
            ->modalSubmitActionLabel('Save')
            ->modalWidth('md')
            ->visible(fn (): bool => $this->canSeeModule(AdminModule::Tasks))
            ->form([
                TextInput::make('title')
                    ->label('Title')
                    ->required()
                    ->maxLength(255),
                Textarea::make('body')
                    ->label('Text')
                    ->rows(6),
            ])
            ->action(function (array $data): void {
                if (! $this->canSeeModule(AdminModule::Tasks)) {
                    Notification::make()
                        ->title('No access')
                        ->danger()
                        ->send();

                    return;
                }

                $userId = auth()->id();
                if ($userId === null) {
                    Notification::make()
                        ->title('Not signed in')
                        ->danger()
                        ->send();

                    return;
                }

                Note::query()->create([
                    'title' => trim((string) ($data['title'] ?? '')),
                    'body' => filled($data['body'] ?? null) ? (string) $data['body'] : null,
                    'status' => NoteStatus::Active,
                    'user_id' => $userId,
                ]);

                Notification::make()
                    ->title('Note added')
                    ->success()
                    ->send();
            });
    }

    public function createTaskAction(): Action
    {
        return Action::make('createTask')
            ->label('New task')
            ->modalHeading('New task')
            ->modalSubmitActionLabel('Create')
            ->modalWidth('md')
            ->visible(fn (): bool => $this->canSeeModule(AdminModule::Tasks))
            ->form(fn (): array => $this->taskQuickFormSchema())
            ->action(function (array $data): void {
                if (! $this->canSeeModule(AdminModule::Tasks)) {
                    Notification::make()
                        ->title('No access')
                        ->danger()
                        ->send();

                    return;
                }

                $userId = auth()->id();
                if ($userId === null) {
                    Notification::make()
                        ->title('Not signed in')
                        ->danger()
                        ->send();

                    return;
                }

                $parsed = $this->parseTaskQuickFormData($data);
                if ($parsed === null) {
                    return;
                }

                Todo::query()->create([
                    ...$parsed,
                    'user_id' => $userId,
                    'status' => TodoStatus::New,
                    'archived' => false,
                ]);

                Notification::make()
                    ->title('Task created')
                    ->success()
                    ->send();
            });
    }

    public function editTaskAction(): Action
    {
        return Action::make('editTask')
            ->label('Edit task')
            ->modalHeading('Edit task')
            ->modalSubmitActionLabel('Save')
            ->modalWidth('md')
            ->visible(fn (): bool => $this->canSeeModule(AdminModule::Tasks))
            ->fillForm(function (array $arguments): array {
                $todo = Todo::query()->find((int) ($arguments['todoId'] ?? 0));
                if ($todo === null) {
                    return [];
                }

                $status = $todo->status instanceof TodoStatus ? $todo->status : TodoStatus::New;
                $deadline = $todo->deadline instanceof CarbonInterface
                    ? $todo->deadline->toDateString()
                    : (is_string($todo->deadline) ? $todo->deadline : null);

                $actor = auth()->user() instanceof User ? auth()->user() : null;
                $statusOptions = TodoStatusWorkflow::optionsFor($todo, $actor);

                return [
                    'status' => $status->value,
                    'status_options' => $statusOptions,
                    'title' => $todo->title,
                    'project_id' => $todo->project_id,
                    'deadline' => $deadline,
                    'responsible_id' => $todo->responsible_id,
                    'description' => $todo->description,
                ];
            })
            ->form(fn (): array => [
                Hidden::make('status_options')
                    ->dehydrated(false),
                Hidden::make('status')
                    ->dehydrated(false)
                    ->live(),
                Actions::make([
                    Action::make('quickStatusBack')
                        ->label(function (Get $get): string {
                            $todo = $this->mountedEditTask();
                            if ($todo === null) {
                                return 'Back';
                            }

                            $back = TodoStatusWorkflow::stepBack(
                                $todo,
                                $get('status') ?? $todo->status,
                                auth()->user() instanceof User ? auth()->user() : null,
                            );

                            return $back?->getLabel() ?? 'Back';
                        })
                        ->icon('heroicon-m-arrow-left')
                        ->color('gray')
                        ->disabled(function (Get $get): bool {
                            $todo = $this->mountedEditTask();
                            if ($todo === null) {
                                return true;
                            }

                            return TodoStatusWorkflow::stepBack(
                                $todo,
                                $get('status') ?? $todo->status,
                                auth()->user() instanceof User ? auth()->user() : null,
                            ) === null;
                        })
                        ->action(function (Get $get, SchemaSet $set): void {
                            $this->applyQuickTaskStatusStep($get, $set, back: true);
                        }),
                    ActionGroup::make(
                        collect(TodoStatus::cases())
                            ->map(function (TodoStatus $status): Action {
                                return Action::make('quickJumpStatus_'.$status->value)
                                    ->label($status->getLabel() ?? $status->value)
                                    ->visible(function (Get $get) use ($status): bool {
                                        $current = TodoStatusWorkflow::normalize($get('status')) ?? TodoStatus::New;
                                        if ($current === $status) {
                                            return false;
                                        }

                                        $options = (array) ($get('status_options') ?? []);

                                        return array_key_exists($status->value, $options);
                                    })
                                    ->action(function (Get $get, SchemaSet $set) use ($status): void {
                                        $this->applyQuickTaskStatusSelect($status->value, $get, $set);
                                    });
                            })
                            ->all()
                    )
                        ->label(function (Get $get): string {
                            $status = TodoStatusWorkflow::normalize($get('status')) ?? TodoStatus::New;

                            return (string) ($status->getLabel() ?? $status->value);
                        })
                        ->icon('heroicon-m-chevron-down')
                        ->iconPosition(IconPosition::After)
                        ->color('gray')
                        ->button()
                        ->dropdownPlacement('bottom-start')
                        ->visible(fn (Get $get): bool => count((array) ($get('status_options') ?? [])) > 1),
                    Action::make('quickStatusCurrentReadonly')
                        ->label(function (Get $get): string {
                            $status = TodoStatusWorkflow::normalize($get('status')) ?? TodoStatus::New;

                            return (string) ($status->getLabel() ?? $status->value);
                        })
                        ->color('gray')
                        ->disabled()
                        ->visible(fn (Get $get): bool => count((array) ($get('status_options') ?? [])) <= 1),
                    Action::make('quickStatusForward')
                        ->label(function (Get $get): string {
                            $todo = $this->mountedEditTask();
                            if ($todo === null) {
                                return 'Forward';
                            }

                            $forward = TodoStatusWorkflow::stepForward(
                                $todo,
                                $get('status') ?? $todo->status,
                                auth()->user() instanceof User ? auth()->user() : null,
                            );

                            return $forward?->getLabel() ?? 'Forward';
                        })
                        ->icon('heroicon-m-arrow-right')
                        ->iconPosition(IconPosition::After)
                        ->color('primary')
                        ->disabled(function (Get $get): bool {
                            $todo = $this->mountedEditTask();
                            if ($todo === null) {
                                return true;
                            }

                            return TodoStatusWorkflow::stepForward(
                                $todo,
                                $get('status') ?? $todo->status,
                                auth()->user() instanceof User ? auth()->user() : null,
                            ) === null;
                        })
                        ->action(function (Get $get, SchemaSet $set): void {
                            $this->applyQuickTaskStatusStep($get, $set, back: false);
                        }),
                ])
                    ->label('Status')
                    ->extraAttributes(['class' => 'fi-status-stepper'])
                    ->key('quickStatus'),
                ...$this->taskQuickFormSchema(),
            ])
            ->action(function (array $data, array $arguments): void {
                if (! $this->canSeeModule(AdminModule::Tasks)) {
                    Notification::make()
                        ->title('No access')
                        ->danger()
                        ->send();

                    return;
                }

                $todo = Todo::query()->find((int) ($arguments['todoId'] ?? 0));
                if ($todo === null) {
                    Notification::make()
                        ->title('Task not found')
                        ->danger()
                        ->send();

                    return;
                }

                $parsed = $this->parseTaskQuickFormData($data);
                if ($parsed === null) {
                    return;
                }

                $todo->forceFill($parsed)->save();

                Notification::make()
                    ->title('Task updated')
                    ->success()
                    ->send();
            });
    }

    private function mountedEditTask(): ?Todo
    {
        $todoId = 0;

        foreach ($this->getMountedActions() as $action) {
            $todoId = (int) ($action->getArguments()['todoId'] ?? 0);
            if ($todoId > 0) {
                break;
            }
        }

        if ($todoId <= 0) {
            $todoId = (int) ($this->mountedActions[0]['arguments']['todoId'] ?? 0);
        }

        if ($todoId <= 0) {
            return null;
        }

        return Todo::query()->find($todoId);
    }

    private function applyQuickTaskStatusSelect(mixed $state, Get $get, SchemaSet $set): void
    {
        if ($this->applyingTaskStatus) {
            return;
        }

        if (! $this->canSeeModule(AdminModule::Tasks)) {
            Notification::make()
                ->title('No access')
                ->danger()
                ->send();

            return;
        }

        $todo = $this->mountedEditTask();
        if ($todo === null) {
            Notification::make()
                ->title('Task not found')
                ->danger()
                ->send();

            return;
        }

        $next = TodoStatusWorkflow::normalize($state);
        if ($next === null) {
            return;
        }

        $actor = auth()->user() instanceof User ? auth()->user() : null;
        $from = TodoStatusWorkflow::normalize($todo->status) ?? TodoStatus::New;

        if ($from === $next) {
            return;
        }

        if (! TodoStatusWorkflow::canTransition($todo, $from, $next, $actor)) {
            $this->applyingTaskStatus = true;
            try {
                $set('status', $from->value);
            } finally {
                $this->applyingTaskStatus = false;
            }
            Notification::make()
                ->title('Status change not allowed')
                ->warning()
                ->send();

            return;
        }

        $this->applyingTaskStatus = true;
        try {
            $todo->update(['status' => $next]);
            $todo->refresh();
            $set('status', $next->value);
            $set('status_options', TodoStatusWorkflow::optionsFor($todo, $actor));
        } catch (Throwable $exception) {
            $set('status', $from->value);
            Notification::make()
                ->title('Could not change status')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        } finally {
            $this->applyingTaskStatus = false;
        }

        Notification::make()
            ->title('Status → '.$next->getLabel())
            ->success()
            ->send();
    }

    private function applyQuickTaskStatusStep(Get $get, SchemaSet $set, bool $back): void
    {
        if ($this->applyingTaskStatus) {
            return;
        }

        if (! $this->canSeeModule(AdminModule::Tasks)) {
            Notification::make()
                ->title('No access')
                ->danger()
                ->send();

            return;
        }

        $todo = $this->mountedEditTask();
        if ($todo === null) {
            Notification::make()
                ->title('Task not found')
                ->danger()
                ->send();

            return;
        }

        $actor = auth()->user() instanceof User ? auth()->user() : null;
        $from = $get('status') ?? $todo->status;
        $next = $back
            ? TodoStatusWorkflow::stepBack($todo, $from, $actor)
            : TodoStatusWorkflow::stepForward($todo, $from, $actor);

        if ($next === null) {
            return;
        }

        $this->applyingTaskStatus = true;
        try {
            $todo->update(['status' => $next]);
            $todo->refresh();
            $set('status', $next->value);
            $set('status_options', TodoStatusWorkflow::optionsFor($todo, $actor));
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not change status')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        } finally {
            $this->applyingTaskStatus = false;
        }

        Notification::make()
            ->title('Status → '.$next->getLabel())
            ->success()
            ->send();
    }

    public function markTaskDone(int $todoId): void
    {
        if (! $this->canSeeModule(AdminModule::Tasks)) {
            Notification::make()
                ->title('No access')
                ->danger()
                ->send();

            return;
        }

        $todo = Todo::query()->find($todoId);
        if ($todo === null) {
            Notification::make()
                ->title('Task not found')
                ->danger()
                ->send();

            return;
        }

        try {
            // Quick dismiss from dashboard — hide immediately regardless of stepper rules.
            $todo->ignoreStatusWorkflow = true;
            $todo->update(['status' => TodoStatus::Done]);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not change status')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Task marked Done')
            ->success()
            ->send();
    }

    /**
     * @return array<int, \Filament\Schemas\Components\Component>
     */
    private function taskQuickFormSchema(): array
    {
        return [
            TextInput::make('title')
                ->label('Title')
                ->required()
                ->maxLength(255)
                ->autofocus(),
            Select::make('project_id')
                ->label('Project')
                ->options(fn (): array => Project::query()
                    ->where('archived', false)
                    ->orderBy('name')
                    ->get()
                    ->mapWithKeys(fn (Project $project): array => [
                        $project->getKey() => $project->label(),
                    ])
                    ->all())
                ->searchable()
                ->default(fn (): ?int => Project::defaultId())
                ->required(),
            DatePicker::make('deadline')
                ->label('Deadline')
                ->native(false)
                ->default(now()->addDay()->toDateString())
                ->required(),
            Select::make('responsible_id')
                ->label('Responsible')
                ->options(fn (): array => User::query()
                    ->orderBy('name')
                    ->orderBy('surname')
                    ->get()
                    ->mapWithKeys(fn (User $user): array => [
                        $user->getKey() => $user->fullName() !== ''
                            ? $user->fullName()
                            : (string) ($user->email ?? $user->getKey()),
                    ])
                    ->all())
                ->searchable()
                ->default(fn (): ?int => auth()->id())
                ->required(),
            Textarea::make('description')
                ->label('Description')
                ->rows(3),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{title: string, description: ?string, project_id: int, responsible_id: int, deadline: mixed}|null
     */
    private function parseTaskQuickFormData(array $data): ?array
    {
        $title = trim((string) ($data['title'] ?? ''));
        $projectId = (int) ($data['project_id'] ?? 0);
        $responsibleId = (int) ($data['responsible_id'] ?? 0);

        if ($title === '' || $projectId <= 0 || $responsibleId <= 0) {
            Notification::make()
                ->title('Title, project and responsible are required')
                ->warning()
                ->send();

            return null;
        }

        return [
            'title' => $title,
            'description' => filled($data['description'] ?? null) ? (string) $data['description'] : null,
            'project_id' => $projectId,
            'responsible_id' => $responsibleId,
            'deadline' => $data['deadline'] ?? now()->addDay()->toDateString(),
        ];
    }

    /**
     * @return Collection<int, array{cargo: Cargo, label: string, late: bool, approaching: bool, badge: ?string, url: string}>
     */
    public function getIncomingCargos(): Collection
    {
        if (! $this->canSeeModule(AdminModule::WarehouseShipping)) {
            return collect();
        }

        return Cargo::query()
            ->where('status', '!=', CargoStatus::Received)
            ->where('status', '!=', CargoStatus::Draft)
            ->with('supplier')
            ->orderByRaw('estimated_arrival is null')
            ->orderBy('estimated_arrival')
            ->limit($this->blockLimit(DashboardLayout::BLOCK_CARGOS))
            ->get()
            ->map(function (Cargo $cargo): array {
                $arrival = $cargo->estimated_arrival;
                $days = $this->daysUntil($arrival);
                $late = $days !== null && $days < 0;
                $approaching = $days !== null && $days >= 0 && $days <= 2;

                return [
                    'cargo' => $cargo,
                    'label' => $this->arrivalLabel($arrival),
                    'late' => $late,
                    'approaching' => $approaching,
                    'badge' => $late ? 'Late' : ($approaching ? 'Soon' : null),
                    'url' => CargoResource::getUrl('edit', ['record' => $cargo]),
                ];
            });
    }

    /**
     * Contacts due for follow-up (next_contact set), overdue first — same idea as Contacts board.
     *
     * @return Collection<int, array{contact: DirectoryContact, late: bool, badge: ?string, url: string}>
     */
    public function getUpcomingContacts(): Collection
    {
        if (! $this->canSeeModule(AdminModule::Contacts)) {
            return collect();
        }

        $today = now()->startOfDay();

        return DirectoryContact::query()
            ->whereNotNull('next_contact')
            ->orderBy('next_contact')
            ->limit($this->blockLimit(DashboardLayout::BLOCK_CONTACTS))
            ->get()
            ->map(function (DirectoryContact $contact) use ($today): array {
                $next = $contact->next_contact?->copy()->startOfDay();
                $late = $next !== null && $next->lt($today);
                $dueToday = $next !== null && $next->equalTo($today);

                return [
                    'contact' => $contact,
                    'late' => $late,
                    'badge' => $late ? 'Late' : ($dueToday ? 'Today' : null),
                    'url' => DirectoryContactResource::getUrl('edit', ['record' => $contact]),
                ];
            });
    }

    /**
     * Least recently contacted companies — same idea as Contacts board "Last contacted".
     *
     * @return Collection<int, array{contact: DirectoryContact, url: string}>
     */
    public function getLastContacts(): Collection
    {
        if (! $this->canSeeModule(AdminModule::Contacts)) {
            return collect();
        }

        return DirectoryContact::query()
            ->whereNotNull('last_contact')
            ->orderBy('last_contact')
            ->limit($this->blockLimit(DashboardLayout::BLOCK_LAST_CONTACTS))
            ->get()
            ->map(fn (DirectoryContact $contact): array => [
                'contact' => $contact,
                'url' => DirectoryContactResource::getUrl('edit', ['record' => $contact]),
            ]);
    }

    /**
     * Newest CRM cards that have never been contacted (last_contact empty).
     *
     * @return Collection<int, array{contact: DirectoryContact, url: string}>
     */
    public function getNewNeverContactedContacts(): Collection
    {
        if (! $this->canSeeModule(AdminModule::Contacts)) {
            return collect();
        }

        return DirectoryContact::query()
            ->whereNull('last_contact')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($this->blockLimit(DashboardLayout::BLOCK_NEVER_CONTACTS))
            ->get()
            ->map(fn (DirectoryContact $contact): array => [
                'contact' => $contact,
                'url' => DirectoryContactResource::getUrl('edit', ['record' => $contact]),
            ]);
    }

    /**
     * Latest orders (any status).
     *
     * @return Collection<int, array{order: Order, status: string, pending: bool, url: string}>
     */
    public function getNewOrders(): Collection
    {
        if (! $this->canSeeModule(AdminModule::Orders)) {
            return collect();
        }

        return Order::query()
            ->with('user')
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->limit($this->blockLimit(DashboardLayout::BLOCK_ORDERS))
            ->get()
            ->map(fn (Order $order): array => [
                'order' => $order,
                'status' => $order->status?->getLabel() ?? (string) $order->status?->value,
                'pending' => $order->status === OrderStatus::Pending,
                'url' => OrderResource::getUrl('edit', ['record' => $order]),
            ]);
    }

    /**
     * Latest customer reservations (any status).
     *
     * @return Collection<int, array{reservation: Reservation, status: string, open: bool, url: string}>
     */
    public function getNewReservations(): Collection
    {
        if (! $this->canSeeModule(AdminModule::Orders)) {
            return collect();
        }

        return Reservation::query()
            ->with('user')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($this->blockLimit(DashboardLayout::BLOCK_RESERVATIONS))
            ->get()
            ->map(fn (Reservation $reservation): array => [
                'reservation' => $reservation,
                'status' => $reservation->statusEnum()?->label() ?? '—',
                'open' => $reservation->isOpen(),
                'url' => ReservationResource::getUrl('index'),
            ]);
    }

    /**
     * @return Collection<int, array{notification: DatabaseNotification, data: array<string, mixed>, unread: bool, badge: ?string}>
     */
    public function getNotifications(): Collection
    {
        $user = auth()->user();

        if ($user === null) {
            return collect();
        }

        return $user->notifications()
            ->latest()
            ->limit($this->blockLimit(DashboardLayout::BLOCK_NOTIFICATIONS))
            ->get()
            ->map(fn ($notification): array => [
                'notification' => $notification,
                'data' => (array) $notification->data,
                'unread' => $notification->read_at === null,
                'badge' => $notification->read_at === null ? 'New' : 'Viewed',
            ]);
    }

    public function dismissNotification(string $notificationId): void
    {
        $user = auth()->user();

        if ($user === null || blank($notificationId)) {
            return;
        }

        $notification = $user->notifications()->whereKey($notificationId)->first();

        if ($notification === null) {
            return;
        }

        if ($notification->read_at === null) {
            $notification->markAsRead();
        }
    }

    /**
     * Unpaid expense invoices + overdue contracts — payments we owe (I am late / missing).
     *
     * @return Collection<int, array{title: string, note: string, due: ?string, amount: string, late: bool, badge: string, url: string}>
     */
    public function getMyLatePayments(): Collection
    {
        if (! $this->canSeeFinancesPayments()) {
            return collect();
        }

        $invoiceRows = $this->outstandingInvoiceRows('expense');
        $contractRows = $this->outstandingContractRows();

        return $invoiceRows
            ->concat($contractRows)
            ->sort(function (array $left, array $right): int {
                if ($left['late'] !== $right['late']) {
                    return $left['late'] ? -1 : 1;
                }

                return strcmp((string) ($left['due'] ?? '9999-12-31'), (string) ($right['due'] ?? '9999-12-31'));
            })
            ->values()
            ->take($this->blockLimit(DashboardLayout::BLOCK_MY_LATE_PAYMENTS));
    }

    /**
     * Unpaid income invoices — customers late / missing payment to us.
     *
     * @return Collection<int, array{title: string, note: string, due: ?string, amount: string, late: bool, badge: string, url: string}>
     */
    public function getCustomerLatePayments(): Collection
    {
        if (! $this->canSeeFinancesPayments()) {
            return collect();
        }

        return $this->outstandingInvoiceRows('income')
            ->sort(function (array $left, array $right): int {
                if ($left['late'] !== $right['late']) {
                    return $left['late'] ? -1 : 1;
                }

                return strcmp((string) ($left['due'] ?? '9999-12-31'), (string) ($right['due'] ?? '9999-12-31'));
            })
            ->values()
            ->take($this->blockLimit(DashboardLayout::BLOCK_CUSTOMER_LATE_PAYMENTS));
    }

    /**
     * @return Collection<int, array{title: string, note: string, due: ?string, amount: string, late: bool, badge: string, url: string}>
     */
    public function getRegularPayments(): Collection
    {
        if (! $this->canSeeFinancesPayments()) {
            return collect();
        }

        $today = now()->startOfDay();
        $horizon = $today->copy()->addDays(30)->toDateString();

        return RegularPaymentPeriod::query()
            ->with('regularPayment.contact')
            ->whereNull('paid_at')
            ->whereDate('due_on', '<=', $horizon)
            ->whereHas('regularPayment', fn ($query) => $query->where('is_active', true))
            ->orderBy('due_on')
            ->limit($this->blockLimit(DashboardLayout::BLOCK_REGULAR_PAYMENTS))
            ->get()
            ->map(function (RegularPaymentPeriod $period) use ($today): array {
                $payment = $period->regularPayment;
                $due = $period->dueDateString();
                $late = $due !== null && $due < $today->toDateString();
                $needsAmount = $payment instanceof RegularPayment
                    && ! $payment->fixed_price
                    && $period->amount === null;
                $title = $payment instanceof RegularPayment ? (string) $payment->name : 'Regular payment';
                $payee = $payment instanceof RegularPayment ? $payment->payeeName() : null;
                $note = (string) $period->period_key;
                if ($payee !== null) {
                    $note .= ' · '.$payee;
                }

                return [
                    'title' => $title !== '' ? $title : 'Regular payment',
                    'note' => $note,
                    'due' => $due,
                    'amount' => $needsAmount ? 'Enter amount' : ($period->amount !== null ? Money::format($period->amount) : '—'),
                    'late' => $late || $needsAmount,
                    'badge' => $needsAmount ? 'Amount needed' : ($late ? 'Due' : 'Upcoming'),
                    'url' => $payment instanceof RegularPayment
                        ? RegularPaymentResource::getUrl('edit', ['record' => $payment])
                        : RegularPaymentResource::getUrl('index'),
                ];
            });
    }

    public function regularPaymentsUrl(): string
    {
        return RegularPaymentResource::getUrl('index');
    }

    public function canSeeFinancesPayments(): bool
    {
        return $this->canSeeModule(AdminModule::Finances)
            || $this->canSeeModule(AdminModule::Reports);
    }

    /**
     * Months where debit ≠ credit (invoice journals or own-account bank transfers).
     *
     * @return Collection<int, array{
     *     month_key: string,
     *     title: string,
     *     kind: 'journal'|'own_account',
     *     debit: float,
     *     credit: float,
     *     difference: float,
     *     difference_label: string,
     *     url: string,
     * }>
     */
    public function getUnbalancedMonths(): Collection
    {
        if (! $this->canSeeModule(AdminModule::Finances) && ! $this->canSeeModule(AdminModule::Reports)) {
            return collect();
        }

        return UnbalancedFinanceMonths::all()
            ->map(function (array $row): array {
                $row['url'] = match ($row['kind']) {
                    'own_account' => BankStatements::getUrl([
                        'filters' => [
                            'month' => $row['month_key'],
                            'direction' => 'own',
                        ],
                    ]),
                    default => ReportsDebitCredit::getUrl(),
                };

                return $row;
            });
    }

    public function latePaymentsUrl(): string
    {
        return OpenInvoices::getUrl([
            'bucket' => \App\Services\OpenInvoicesReportBuilder::BUCKET_LATE,
        ]);
    }

    /**
     * @param  'income'|'expense'  $kind
     * @return Collection<int, array{title: string, note: string, due: ?string, amount: string, late: bool, badge: string, url: string}>
     */
    private function outstandingInvoiceRows(string $kind): Collection
    {
        $query = Invoice::query()
            ->with('contact')
            ->where('paid', false)
            ->where('is_own_account', false);

        if ($kind === 'income') {
            $query->whereNotNull('income_type_id');
        } else {
            $query->whereNotNull('expense_type_id');
        }

        return $query
            ->orderByDesc('invoice_date')
            ->limit(200)
            ->get()
            ->filter(fn (Invoice $invoice): bool => $invoice->outstandingAmount() > 0.005)
            ->map(function (Invoice $invoice): array {
                $late = $invoice->isOverdue();
                $due = $invoice->dueDate();

                return [
                    'title' => $invoice->displayNumber(),
                    'note' => $invoice->contact?->company_name ?: '—',
                    'due' => $due?->toDateString(),
                    'amount' => Money::format($invoice->outstandingAmount()),
                    'late' => $late,
                    'badge' => $late ? 'Late' : 'Missing',
                    'url' => Invoices::getUrl(),
                ];
            })
            ->values();
    }

    /**
     * @return Collection<int, array{title: string, note: string, due: ?string, amount: string, late: bool, badge: string, url: string}>
     */
    private function outstandingContractRows(): Collection
    {
        return Payment::query()
            ->with('contact')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(function (Payment $payment): ?array {
                if ($payment->isOneTime()) {
                    if ((bool) $payment->paid || $payment->due_date === null) {
                        return null;
                    }

                    $due = $payment->due_date;
                    $late = $payment->isOverdue();
                } else {
                    if ((float) $payment->amount <= 0.005) {
                        return null;
                    }

                    $due = $payment->nextDueDate();
                    if ($due === null) {
                        return null;
                    }

                    $late = $due->copy()->startOfDay()->lt(now()->startOfDay());
                    // Periodical: only surface overdue occurrences on the dashboard.
                    if (! $late) {
                        return null;
                    }
                }

                return [
                    'title' => $payment->name ?: ('Contract #'.$payment->getKey()),
                    'note' => $payment->contact?->company_name ?: 'Contract',
                    'due' => $due?->toDateString(),
                    'amount' => Money::format((float) $payment->amount),
                    'late' => $late,
                    'badge' => $late ? 'Late' : 'Missing',
                    'url' => PaymentResource::getUrl('edit', ['record' => $payment]),
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * @return Collection<int, array{color: Color, meters: float, badge: string, url: ?string}>
     */
    public function getStockAlerts(): Collection
    {
        if (
            ! $this->canSeeModule(AdminModule::Reports)
            && ! $this->canSeeModule(AdminModule::WarehouseShipping)
            && ! $this->canSeeModule(AdminModule::Catalog)
        ) {
            return collect();
        }

        $metersSql = Color::stockMetersSqlExpression();
        $canOpenColor = $this->canSeeModule(AdminModule::Catalog);

        return Color::query()
            ->with('collection')
            ->belowRecommendedStock()
            ->select('colors.*')
            ->selectRaw("{$metersSql} as stock_meters_total")
            ->orderByRaw("{$metersSql} asc")
            ->limit($this->blockLimit(DashboardLayout::BLOCK_STOCK_ALERTS))
            ->get()
            ->map(fn (Color $color): array => [
                'color' => $color,
                'meters' => (float) ($color->stock_meters_total ?? $color->stockMeters()),
                'badge' => 'Low',
                'url' => $canOpenColor
                    ? ColorResource::getUrl('edit', ['record' => $color])
                    : null,
            ]);
    }

    public function notificationsUrl(): string
    {
        return Notifications::getUrl();
    }

    public function lowStockUrl(): string
    {
        if (auth()->user()?->canAccessModule(AdminModule::Reports) ?? false) {
            return ReportsLowStock::getUrl();
        }

        return Stock::getUrl();
    }

    public function tasksUrl(): string
    {
        return TaskResource::getUrl('index');
    }

    public function createTaskUrl(): string
    {
        return TaskResource::getUrl('create');
    }

    public function notesUrl(): string
    {
        return NoteResource::getUrl('index');
    }

    public function createNoteUrl(): string
    {
        return NoteResource::getUrl('create');
    }

    public function cargosUrl(): string
    {
        return CargoResource::getUrl('index');
    }

    public function createCargoUrl(): string
    {
        return CargoResource::getUrl('create');
    }

    /**
     * @return array<int|string, string>
     */
    public function lowStockSupplierOptions(): array
    {
        return Color::query()
            ->belowRecommendedStock()
            ->with('collection.supplier')
            ->get()
            ->map(fn (Color $color): ?Supplier => $color->collection?->supplier)
            ->filter()
            ->unique(fn (Supplier $supplier): int => (int) $supplier->getKey())
            ->sortBy(fn (Supplier $supplier): string => mb_strtolower((string) $supplier->name))
            ->mapWithKeys(fn (Supplier $supplier): array => [
                (int) $supplier->getKey() => (string) $supplier->name,
            ])
            ->all();
    }

    public function createLowStockOrderAction(): Action
    {
        return Action::make('createLowStockOrder')
            ->label('Create new order')
            ->modalHeading('Create factory order')
            ->modalDescription('Opens a new factory order with low-stock products filled at each color’s default order amount.')
            ->modalSubmitActionLabel('Continue')
            ->modalWidth('md')
            ->visible(fn (): bool => $this->canSeeModule(AdminModule::WarehouseShipping))
            ->fillForm(function (): array {
                $options = $this->lowStockSupplierOptions();
                $defaultId = CargoResource::defaultSupplierId();

                if ($defaultId !== null && isset($options[(int) $defaultId])) {
                    return ['supplier_id' => (int) $defaultId];
                }

                $firstId = array_key_first($options);

                return [
                    'supplier_id' => $firstId !== null ? (int) $firstId : null,
                ];
            })
            ->form([
                Select::make('supplier_id')
                    ->label('Supplier')
                    ->options(fn (): array => $this->lowStockSupplierOptions() ?: Supplier::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->required()
                    ->searchable()
                    ->native(false),
            ])
            ->action(function (array $data) {
                $supplierId = (int) ($data['supplier_id'] ?? 0);

                if ($supplierId <= 0) {
                    Notification::make()
                        ->title('Select a supplier')
                        ->warning()
                        ->send();

                    return;
                }

                return redirect()->to(
                    CargoResource::getUrl('create').'?'.http_build_query([
                        'supplier_id' => $supplierId,
                        'auto_order' => 1,
                    ])
                );
            });
    }

    public function incompleteDocumentsUrl(): string
    {
        return IncompleteDocuments::getUrl();
    }

    public function documentsUrl(): string
    {
        return DocumentResource::getUrl('index');
    }

    public function contactsUrl(): string
    {
        return ContactsBoard::getUrl();
    }

    public function ordersUrl(): string
    {
        return OrderResource::getUrl('index');
    }

    public function reservationsUrl(): string
    {
        return ReservationResource::getUrl('index');
    }

    public function createOrderUrl(): string
    {
        return OrderResource::getUrl('create');
    }

    public function canSeeModule(AdminModule $module): bool
    {
        return auth()->user()?->canAccessModule($module) ?? false;
    }

    public function formatMoney(float|string|null $amount): string
    {
        return Money::format($amount);
    }

    public function formatMeters(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }

    public function daysUntil(?CarbonInterface $date): ?int
    {
        if ($date === null) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays($date->copy()->startOfDay(), false);
    }

    public function arrivalLabel(?CarbonInterface $date): string
    {
        $days = $this->daysUntil($date);

        if ($days === null) {
            return 'No ETA';
        }

        if ($days < 0) {
            $lateBy = abs($days);

            return $lateBy === 1 ? 'late 1 day' : "late {$lateBy} days";
        }

        if ($days === 0) {
            return 'today';
        }

        if ($days === 1) {
            return 'in 1 day';
        }

        return "in {$days} days";
    }
}
