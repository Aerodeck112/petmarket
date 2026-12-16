<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Services\Import\SupplierBatch;
use App\Support\Audit;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use UnitEnum;

/**
 * Loturile de produse de la furnizori (ex. Dona VET): verificare pe SKU fara scriere, import ca ciorne „stoc epuizat”
 * (idempotent: reluarea nu dubleaza nimic) si anularea lotului. Publicarea ramane la administrator, din Produse.
 */
class SupplierBatches extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static string|UnitEnum|null $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'Loturi furnizori';

    protected static ?string $title = 'Loturi de produse de la furnizori';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.supplier-batches';

    public ?string $batch = null;

    public ?array $report = null;

    public ?string $mode = null;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can(Permission::IMPORT_RUN);
    }

    public function mount(): void
    {
        $this->batch = array_key_last(SupplierBatch::available());
        if ($this->batch) {
            $this->check();
        }
    }

    public function updatedBatch(): void
    {
        $this->check();
    }

    public function check(): void
    {
        $this->report = $this->batch ? app(SupplierBatch::class)->check($this->batch) : null;
        $this->mode = 'check';
    }

    public function importAction(): Action
    {
        return Action::make('import')->label('Importă')->icon('heroicon-o-arrow-down-on-square')->color('primary')
            ->requiresConfirmation()->modalHeading('Import lot')
            ->modalDescription('Fără bifă, produsele noi se creează ca ciorne, nevizibile pe site. Cu bifa, ciornele lotului se publică imediat, în stoc. Produsele care există deja pe site nu sunt atinse. Poți relua importul oricând: nu se dublează nimic.')
            ->modalSubmitActionLabel('Importă')
            ->schema([Toggle::make('publish')->label('Publică direct pe site și pune în stoc')->default(false)])
            ->disabled(fn () => ! $this->batch)
            ->action(function (array $data) {
                $this->report = app(SupplierBatch::class)->import($this->batch);
                if (! empty($data['publish'])) {
                    $published = app(SupplierBatch::class)->publish($this->batch);
                    Audit::log('import.batch_publish', null, "Lot {$this->batch}: {$published} produse publicate și puse în stoc");
                }
                $this->mode = 'import';
                Audit::log('import.batch', null, "Import lot {$this->batch}: ".json_encode($this->report['counts'], JSON_UNESCAPED_UNICODE));
                $c = $this->report['counts'];
                Notification::make()->title(! empty($data['publish']) ? 'Lot importat și publicat' : 'Lot importat ca ciorne')
                    ->body('Create: '.($c['creat'] ?? 0).' · actualizate: '.($c['actualizat'] ?? 0).' · neschimbate: '.($c['neschimbat'] ?? 0).' · conflicte: '.($c['conflict'] ?? 0).' · erori: '.($c['eroare'] ?? 0))
                    ->success()->send();
            });
    }

    public function rollbackAction(): Action
    {
        return Action::make('rollback')->label('Anulează lotul')->icon('heroicon-o-arrow-uturn-left')->color('danger')
            ->requiresConfirmation()->modalHeading('Anulează importul lotului')
            ->modalDescription('Se șterg definitiv produsele acestui lot care sunt încă ciorne (cu imaginile lor). Produsele pe care le-ai publicat deja rămân.')
            ->modalSubmitActionLabel('Șterge ciornele lotului')
            ->disabled(fn () => ! $this->batch)
            ->action(function () {
                $r = app(SupplierBatch::class)->rollback($this->batch);
                Audit::log('import.batch_rollback', null, "Anulare lot {$this->batch}: {$r['deleted']} ciorne șterse, {$r['kept']} rămase");
                Notification::make()->title("Șterse {$r['deleted']} ciorne")->body($r['kept'] ? "{$r['kept']} produse publicate au rămas." : null)->success()->send();
                $this->check();
            });
    }

    protected function getViewData(): array
    {
        return [
            'batches' => SupplierBatch::available(),
            'inSite' => $this->batch ? Product::query()->where('import_batch', $this->batch)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all() : [],
            'productsUrl' => $this->batch ? ProductResource::getUrl('index', ['filters' => ['import_batch' => ['value' => $this->batch]]]) : null,
        ];
    }
}
