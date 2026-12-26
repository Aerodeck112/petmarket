<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Services\Pricing\SupplierPriceList;
use App\Support\Audit;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/**
 * Actualizarea preturilor din lista unui furnizor (Pamas Trading): alegi lista livrata sau incarci una noua (.xlsx,
 * .csv, .json), vezi previzualizarea pe fiecare produs, apoi aplici. Anularea se face din Gestiune preturi.
 */
class SupplierPriceLists extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-currency-euro';

    protected static string|UnitEnum|null $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'Liste prețuri furnizori';

    protected static ?string $title = 'Prețuri din lista furnizorului';

    protected static ?int $navigationSort = 7;

    protected string $view = 'filament.pages.supplier-price-lists';

    public ?array $data = [];

    public ?string $token = null;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can(Permission::PRODUCTS_MANAGE);
    }

    public function mount(): void
    {
        $this->form->fill(['source' => array_key_first(SupplierPriceList::available()) ?? 'upload', 'markup' => SupplierPriceList::MAX_MARKUP,
            'fix_vat' => false, 'include_over30' => false, 'include_regulated' => false]);
    }

    public function form(Schema $schema): Schema
    {
        $reset = fn () => $this->token = null;

        return $schema->statePath('data')->components([
            Section::make('1. Lista furnizorului')->schema([
                Select::make('source')->label('Listă')->required()->selectablePlaceholder(false)->live()->afterStateUpdated($reset)
                    ->options(fn () => SupplierPriceList::available() + ['upload' => 'Încarc o listă nouă (Excel .xlsx, .csv sau .json)']),
                FileUpload::make('file')->label('Fișierul listei')->disk('local')->directory('supplier-prices')->preserveFilenames()->maxSize(30720)
                    ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'text/csv', 'text/plain', 'application/json', 'application/vnd.ms-excel'])
                    ->helperText('Prețul folosit este cel „cu TVA inclus” per bucată din listă (nu prețul de pe piață). Rândul de antet trebuie să conțină coloanele Cod, EAN și Preț … cu TVA.')
                    ->visible(fn (Get $get) => $get('source') === 'upload')->required(fn (Get $get) => $get('source') === 'upload')->live()->afterStateUpdated($reset),
            ]),
            Section::make('2. Regula de preț')->schema([
                Grid::make(3)->schema([
                    TextInput::make('markup')->label('Adaos peste prețul de listă cu TVA')->suffix('%')->numeric()->integer()->minValue(0)->maxValue(SupplierPriceList::MAX_MARKUP)->required()
                        ->helperText('Maximum 15%. Prețul nou se rotunjește în jos, la ban.')->live(onBlur: true)->afterStateUpdated($reset),
                ]),
                Toggle::make('fix_vat')->label('Corectează și cota de TVA la produsele care au cota implicită a magazinului (21%), iar lista spune altfel (ex. hrană 11%)')
                    ->helperText('Prețul final plătit de client nu se schimbă din cauza TVA-ului; se schimbă doar defalcarea pe factură. Confirmă cu contabilul.')->live()->afterStateUpdated($reset),
                Toggle::make('include_over30')->label('Include și diferențele de peste 30% față de prețul actual (după ce le-ai verificat)')->live()->afterStateUpdated($reset),
                Toggle::make('include_regulated')->label('Include și produsele cu regim special (rețetă, uz veterinar, farmacie, antiparazitare)')->live()->afterStateUpdated($reset),
            ]),
        ]);
    }

    /** @return array{0:string,1:?string} sursa pentru serviciu si numele original al fisierului incarcat */
    private function source(array $data): array
    {
        if (($data['source'] ?? '') !== 'upload') {
            return [(string) $data['source'], null];
        }
        $file = is_array($data['file'] ?? null) ? reset($data['file']) : ($data['file'] ?? null);
        if (! $file) {
            throw new \RuntimeException('Încarcă fișierul listei.');
        }

        return [Storage::disk('local')->path($file), basename((string) $file)];
    }

    public function check(): void
    {
        $data = $this->form->getState();
        try {
            [$source, $name] = $this->source($data);
            $plan = app(SupplierPriceList::class)->plan($source, $data, $name);
            $this->token = $plan['token'];
        } catch (\Throwable $e) {
            $this->token = null;
            Notification::make()->title('Lista nu a putut fi citită')->body($e->getMessage())->danger()->send();
        }
    }

    public function plan(): ?array
    {
        return $this->token ? app(SupplierPriceList::class)->cached($this->token) : null;
    }

    public function applyAction(): Action
    {
        return Action::make('apply')->label('Aplică actualizarea')->icon('heroicon-m-check')->color('primary')
            ->requiresConfirmation()->modalHeading('Aplici prețurile din listă?')
            ->modalDescription(fn () => ($this->plan()['counts']['actualizare'] ?? 0).' produse primesc prețul nou. Se schimbă doar prețul normal (și TVA-ul, dacă ai bifat). Produsele al căror preț s-a schimbat între timp sunt sărite. Poți anula din Gestiune prețuri → Istoric.')
            ->modalSubmitActionLabel('Da, aplică')
            ->disabled(fn () => ! ($this->plan()['counts']['actualizare'] ?? 0))
            ->action(function () {
                $plan = $this->plan();
                if (! $plan) {
                    Notification::make()->title('Previzualizarea a expirat; apasă din nou „Verifică”.')->warning()->send();

                    return;
                }
                $r = app(SupplierPriceList::class)->apply($plan, auth()->id());
                Audit::log('prices.supplier_list', null, 'Listă '.$plan['list']['title'].': '.$r['updated'].' prețuri actualizate, '.$r['skipped'].' sărite (adaos '.$plan['options']['markup'].'%)');
                $this->token = null;
                Notification::make()->title($r['updated'].' prețuri actualizate')
                    ->body($r['skipped'] ? $r['skipped'].' produse au fost sărite: prețul lor se schimbase între timp.' : 'Anularea: Catalog → Gestiune prețuri → Istoric.')->success()->send();
            });
    }

    public function downloadAction(): Action
    {
        return Action::make('download')->label('Descarcă raportul (CSV)')->icon('heroicon-m-arrow-down-tray')->color('gray')
            ->disabled(fn () => ! $this->plan())
            ->action(function () {
                $plan = $this->plan();
                $csv = $plan ? app(SupplierPriceList::class)->csv($plan) : '';

                return response()->streamDownload(fn () => print ($csv), 'raport-preturi-furnizor-'.now()->format('Y-m-d-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
            });
    }
}
