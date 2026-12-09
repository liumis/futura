<?php

namespace App\Filament\Admin\Pages;

use App\Enums\InvoiceLanguage;
use App\Filament\Admin\Concerns\ManagesInvoiceUploads;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Models\Currency;
use App\Models\IncomeType;
use App\Models\Invoice;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Models\VatRate;
use App\Services\ManualSalesInvoiceCreator;
use App\Services\VatRateResolver;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Throwable;

/**
 * @property-read Schema $form
 */
class IssueInvoice extends Page implements HasForms
{
    use InteractsWithForms;
    use ManagesInvoiceUploads;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Issue invoice';

    protected static ?string $navigationLabel = 'Issue invoice';

    protected string $view = 'filament.admin.pages.issue-invoice';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'invoice_date' => now()->toDateString(),
            'income_type_id' => Invoice::servicesIncomeTypeId(),
            'currency' => Currency::defaultCode(),
            'payment_term' => Invoice::DEFAULT_PAYMENT_TERM_DAYS,
            'paid_amount' => 0,
            'paid' => false,
            'invoice_language' => InvoiceLanguage::English->value,
            'lines' => [
                [
                    'description' => '',
                    'quantity' => 1,
                    'unit_price' => null,
                ],
            ],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Select::make('user_id')
                    ->label('Customer')
                    ->options(fn (): array => User::query()
                        ->role('customer')
                        ->orderBy('company_name')
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (User $user): array => [
                            $user->getKey() => OrderResource::formatCustomerOptionLabel($user),
                        ])
                        ->all())
                    ->searchable()
                    ->preload()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (?int $state, Set $set): void {
                        if ($state === null) {
                            return;
                        }

                        $customer = User::query()->find($state);
                        if ($customer === null) {
                            return;
                        }

                        $set('payment_term', Invoice::paymentTermFromCustomer($customer) ?? Invoice::DEFAULT_PAYMENT_TERM_DAYS);
                        $set(
                            'invoice_language',
                            InvoiceLanguage::normalize($customer->invoice_language)->value,
                        );
                        $set('vat_rate_id', VatRateResolver::forUser($customer)?->getKey());
                    })
                    ->columnSpanFull(),

                DatePicker::make('invoice_date')
                    ->label('Invoice date')
                    ->required()
                    ->native(false),

                Select::make('income_type_id')
                    ->label('Income category')
                    ->options(fn (): array => IncomeType::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->default(fn (): ?int => Invoice::servicesIncomeTypeId())
                    ->required()
                    ->native(false)
                    ->helperText('Use Paslaugos for services; Prekės only when issuing goods without an order.'),

                Select::make('vat_rate_id')
                    ->label('PVM / VAT classificator')
                    ->helperText('Prefills from the customer; change only for this invoice.')
                    ->options(fn (): array => VatRate::query()
                        ->orderBy('classificator')
                        ->get()
                        ->mapWithKeys(fn (VatRate $rate): array => [
                            (int) $rate->getKey() => VatRateResolver::optionLabel($rate),
                        ])
                        ->all())
                    ->searchable()
                    ->preload()
                    ->required()
                    ->live()
                    ->native(false),

                Select::make('invoice_language')
                    ->label('PDF language (primary)')
                    ->options([
                        InvoiceLanguage::Lithuanian->value => 'Lithuanian',
                        InvoiceLanguage::English->value => 'English',
                    ])
                    ->required()
                    ->native(false),

                $this->invoiceCurrencyFormField(),

                Repeater::make('lines')
                    ->label('Lines')
                    ->schema([
                        TextInput::make('description')
                            ->label('Description')
                            ->required()
                            ->maxLength(500)
                            ->columnSpan(6),
                        TextInput::make('quantity')
                            ->label('Qty')
                            ->numeric()
                            ->required()
                            ->default(1)
                            ->step(0.001)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Get $get, Set $set) => $this->recalcLineTotal($get, $set))
                            ->columnSpan(2),
                        TextInput::make('unit_price')
                            ->label('Unit price (excl. VAT)')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->step(0.01)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Get $get, Set $set) => $this->recalcLineTotal($get, $set))
                            ->columnSpan(2),
                        TextInput::make('line_total')
                            ->label('Line total')
                            ->numeric()
                            ->readOnly()
                            ->dehydrated()
                            ->columnSpan(2),
                    ])
                    ->columns(12)
                    ->defaultItems(1)
                    ->minItems(1)
                    ->addActionLabel('Add line')
                    ->columnSpanFull()
                    ->live(),

                TextInput::make('preview_net')
                    ->label('Net (excl. VAT)')
                    ->disabled()
                    ->dehydrated(false)
                    ->formatStateUsing(fn (Get $get): string => number_format($this->linesNet($get('lines') ?? []), 2, '.', ''))
                    ->prefix('€'),

                TextInput::make('preview_vat')
                    ->label('VAT')
                    ->disabled()
                    ->dehydrated(false)
                    ->formatStateUsing(function (Get $get): string {
                        [, $vat] = VatRateResolver::calculateFromNet(
                            $this->linesNet($get('lines') ?? []),
                            $this->selectedVatRate($get),
                        );

                        return number_format((float) $vat, 2, '.', '');
                    })
                    ->prefix('€'),

                TextInput::make('preview_total')
                    ->label('Total (incl. VAT)')
                    ->disabled()
                    ->dehydrated(false)
                    ->formatStateUsing(function (Get $get): string {
                        [, , $total] = VatRateResolver::calculateFromNet(
                            $this->linesNet($get('lines') ?? []),
                            $this->selectedVatRate($get),
                        );

                        return number_format((float) $total, 2, '.', '');
                    })
                    ->prefix('€'),

                ...$this->invoicePaymentFormFields(
                    fn (Get $get): float => (float) (VatRateResolver::calculateFromNet(
                        $this->linesNet($get('lines') ?? []),
                        $this->selectedVatRate($get),
                    )[2] ?? 0),
                ),

                Textarea::make('comment')
                    ->label('Comment')
                    ->rows(2)
                    ->maxLength(1000)
                    ->columnSpanFull(),
            ]);
    }

    public function create(): void
    {
        $data = $this->form->getState();
        $customer = User::query()->find($data['user_id'] ?? null);
        if ($customer === null) {
            Notification::make()->title('Select a customer')->danger()->send();

            return;
        }

        if (! SharepointSetting::instance()->isReady()) {
            Notification::make()
                ->title('SharePoint is not configured')
                ->body('Enable SharePoint under System → Integrations → SharePoint. Issued invoice PDFs are stored only on SharePoint.')
                ->danger()
                ->send();

            return;
        }

        try {
            $invoice = ManualSalesInvoiceCreator::create(
                $customer,
                is_array($data['lines'] ?? null) ? $data['lines'] : [],
                [
                    'invoice_date' => $data['invoice_date'] ?? null,
                    'income_type_id' => $data['income_type_id'] ?? null,
                    'currency' => $data['currency'] ?? null,
                    'payment_term' => $data['payment_term'] ?? null,
                    'paid_amount' => $data['paid_amount'] ?? 0,
                    'paid' => $data['paid'] ?? false,
                    'comment' => $data['comment'] ?? null,
                    'invoice_language' => $data['invoice_language'] ?? null,
                    'vat_rate_id' => $data['vat_rate_id'] ?? null,
                ],
            );
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Invoice was not issued')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Invoice issued')
            ->body($invoice->displayNumber().' — PDF uploaded to SharePoint.')
            ->success()
            ->send();

        $this->redirect(Invoices::getUrl());
    }

    private function recalcLineTotal(Get $get, Set $set): void
    {
        $qty = round((float) ($get('quantity') ?? 0), 3);
        $price = round((float) ($get('unit_price') ?? 0), 2);
        $set('line_total', round($qty * $price, 2));
    }

    /**
     * @param  mixed  $lines
     */
    private function linesNet(mixed $lines): float
    {
        if (! is_array($lines)) {
            return 0.0;
        }

        return round(array_sum(array_column(
            ManualSalesInvoiceCreator::normalizeLines($lines),
            'line_total',
        )), 2);
    }

    private function selectedVatRate(Get $get): ?VatRate
    {
        if (filled($get('vat_rate_id'))) {
            $rate = VatRate::query()->find((int) $get('vat_rate_id'));
            if ($rate instanceof VatRate) {
                return $rate;
            }
        }

        return VatRateResolver::forUser(User::query()->find($get('user_id')));
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup('Finances') ?? false;
    }
}
