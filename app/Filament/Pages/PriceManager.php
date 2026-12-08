<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Brand;
use App\Models\PriceChange;
use App\Services\Pricing\BulkPricing;
use App\Support\Audit;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * Gestiunea preturilor in bloc: pe tot catalogul, pe categorii sau pe branduri. Scumpiri / ieftiniri cu procent sau
 * suma, promotii cu interval, incheierea promotiilor; previzualizare inainte de aplicare si anulare din istoric.
 */
class PriceManager extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';

    protected static string|UnitEnum|null $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'Gestiune prețuri';

    protected static ?string $title = 'Gestiune prețuri';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.price-manager';

    public ?array $data = [];

    public ?array $preview = null;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can(Permission::PRODUCTS_MANAGE);
    }

    public function mount(): void
    {
        $this->form->fill([
            'categories' => [], 'brands' => [], 'only_published' => false, 'action' => 'percent', 'direction' => 'up',
            'value' => null, 'rounding' => 'none', 'include_sale' => true, 'skip_on_sale' => false,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $isChange = fn (Get $get) => in_array($get('action'), ['percent', 'amount'], true);
        $isPromo = fn (Get $get) => in_array($get('action'), ['promo_percent', 'promo_amount'], true);

        return $schema->statePath('data')->components([
            Section::make('1. Ce produse')
                ->description('Lasă ambele câmpuri goale pentru toate produsele. O categorie include și subcategoriile ei. Dacă alegi și categorii și branduri, se modifică doar produsele brandurilor alese din acele categorii.')
                ->schema([
                    Grid::make(2)->schema([
                        Select::make('categories')->label('Categorii')->multiple()->searchable()
                            ->options(fn () => ProductResource::categoryOptions())->live()->afterStateUpdated(fn () => $this->preview = null),
                        Select::make('brands')->label('Branduri')->multiple()->searchable()
                            ->options(fn () => Brand::query()->orderBy('name')->pluck('name', 'id')->all())->live()->afterStateUpdated(fn () => $this->preview = null),
                    ]),
                    Toggle::make('only_published')->label('Doar produsele publicate (fără ciorne)')->live()->afterStateUpdated(fn () => $this->preview = null),
                ]),
            Section::make('2. Ce schimbi')->schema([
                Radio::make('action')->label('Operația')->options(BulkPricing::ACTIONS)->required()->live()
                    ->afterStateUpdated(fn () => $this->preview = null)
                    ->descriptions([
                        'percent' => 'Prețul normal crește sau scade cu procentul ales (ex. +10%).',
                        'amount' => 'Prețul normal crește sau scade cu aceeași sumă la fiecare produs (ex. +5 lei).',
                        'promo_percent' => 'Pune un preț redus calculat din prețul normal (ex. −15%), cu dată de început și de sfârșit.',
                        'promo_amount' => 'Pune un preț redus cu o sumă fixă sub prețul normal (ex. −20 lei).',
                        'end_promo' => 'Scoate prețul redus: produsele revin la prețul normal.',
                    ]),
                Grid::make(3)->schema([
                    ToggleButtons::make('direction')->label('Sens')->inline()->options(['up' => 'Mărește', 'down' => 'Scade'])
                        ->colors(['up' => 'success', 'down' => 'danger'])->icons(['up' => 'heroicon-m-arrow-trending-up', 'down' => 'heroicon-m-arrow-trending-down'])
                        ->visible($isChange)->live()->afterStateUpdated(fn () => $this->preview = null),
                    TextInput::make('value')->label(fn (Get $get) => in_array($get('action'), ['percent', 'promo_percent'], true) ? 'Procent' : 'Sumă')
                        ->suffix(fn (Get $get) => in_array($get('action'), ['percent', 'promo_percent'], true) ? '%' : 'lei')
                        ->numeric()->minValue(0.01)->maxValue(fn (Get $get) => in_array($get('action'), ['percent', 'promo_percent'], true) ? 90 : 100000)
                        ->required(fn (Get $get) => $get('action') !== 'end_promo')->visible(fn (Get $get) => $get('action') !== 'end_promo')
                        ->live(onBlur: true)->afterStateUpdated(fn () => $this->preview = null),
                    Select::make('rounding')->label('Rotunjire')->options(BulkPricing::ROUNDING)->selectablePlaceholder(false)
                        ->visible(fn (Get $get) => $get('action') !== 'end_promo')->live()->afterStateUpdated(fn () => $this->preview = null),
                ]),
                Toggle::make('include_sale')->label('Modifică în aceeași măsură și prețurile reduse existente')
                    ->helperText('Recomandat: altfel, la o scumpire, reducerea produselor aflate deja în promoție ar părea mai mare.')
                    ->visible($isChange)->live()->afterStateUpdated(fn () => $this->preview = null),
                Grid::make(2)->schema([
                    DateTimePicker::make('starts_at')->label('Promoția începe')->seconds(false)->native(false)->helperText('Gol = de acum.'),
                    DateTimePicker::make('ends_at')->label('Promoția se termină')->seconds(false)->native(false)->after('starts_at')
                        ->helperText('Gol = până o închei tu. După dată, prețul revine singur la normal.'),
                ])->visible($isPromo),
                Toggle::make('skip_on_sale')->label('Nu atinge produsele care sunt deja în promoție')->visible($isPromo)
                    ->live()->afterStateUpdated(fn () => $this->preview = null),
            ]),
        ]);
    }

    public function previewChanges(): void
    {
        $p = $this->form->getState();
        $this->preview = app(BulkPricing::class)->preview($p) + ['summary' => app(BulkPricing::class)->summary($p)];
    }

    public function applyAction(): Action
    {
        return Action::make('apply')->label('Aplică modificarea')->icon('heroicon-m-check')->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Aplici modificarea de preț?')
            ->modalDescription(fn () => ($this->preview['summary'] ?? '').' — '.($this->preview['changed'] ?? 0).' prețuri se schimbă. Poți anula oricând din istoricul de mai jos.')
            ->modalSubmitActionLabel('Da, aplică')
            ->disabled(fn () => ! ($this->preview['changed'] ?? 0))
            ->action(function () {
                $p = $this->form->getState();
                $change = app(BulkPricing::class)->apply($p, null, auth()->id());
                $this->preview = null;
                if (! $change) {
                    Notification::make()->title('Niciun preț nu s-a schimbat')->warning()->send();

                    return;
                }
                Audit::log('prices.bulk', $change, $change->description.' ('.$change->products_count.' produse)');
                Notification::make()->title('Prețurile au fost modificate')->body($change->description.' · '.$change->products_count.' produse')->success()->send();
            });
    }

    public function revertAction(): Action
    {
        return Action::make('revert')->label('Anulează')->icon('heroicon-m-arrow-uturn-left')->color('danger')->size('sm')->link()
            ->requiresConfirmation()
            ->modalHeading('Anulezi această modificare?')
            ->modalDescription('Produsele revin la prețurile de dinainte. Produsele al căror preț a fost schimbat între timp (din fișa lor sau de o altă modificare) rămân cum sunt.')
            ->modalSubmitActionLabel('Da, anulează')
            ->action(function (array $arguments) {
                $change = PriceChange::query()->whereNull('reverted_at')->findOrFail($arguments['change']);
                app(BulkPricing::class)->revert($change);
                Audit::log('prices.bulk_revert', $change, 'Anulat: '.$change->description);
                $body = $change->reverted_skipped ? $change->reverted_skipped.' produse modificate între timp au rămas neschimbate.' : null;
                Notification::make()->title('Modificarea a fost anulată')->body($body)->success()->send();
            });
    }

    protected function getViewData(): array
    {
        return [
            'history' => PriceChange::query()->with('user')->latest('id')->limit(30)->get(),
        ];
    }
}
