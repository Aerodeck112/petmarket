<x-filament-panels::page>
    @php
        $labels = ['nou' => 'nou', 'de actualizat' => 'de actualizat', 'neschimbat' => 'neschimbat', 'creat' => 'creat', 'actualizat' => 'actualizat', 'conflict' => 'conflict', 'eroare' => 'eroare', 'publicat' => 'publicat'];
        $colors = ['nou' => '#2563eb', 'creat' => '#16a34a', 'actualizat' => '#16a34a', 'de actualizat' => '#2563eb', 'neschimbat' => '#6b7280', 'conflict' => '#d97706', 'eroare' => '#dc2626', 'publicat' => '#16a34a'];
    @endphp

    @if (! $batches)
        <x-filament::section>
            <p>Nu există loturi pregătite. Un lot vine în pachetul de actualizare (database/seeders/data/batches).</p>
        </x-filament::section>
    @else
        <x-filament::section>
            <div style="display:flex;gap:.75rem;flex-wrap:wrap;align-items:center">
                <label for="batch" style="font-weight:600">Lot</label>
                <select id="batch" wire:model.live="batch" style="min-width:22rem;border-radius:.5rem;padding:.4rem .6rem;border:1px solid rgba(127,127,127,.35);background:transparent">
                    @foreach ($batches as $id => $title)
                        <option value="{{ $id }}">{{ $title }}</option>
                    @endforeach
                </select>
                <x-filament::button color="gray" icon="heroicon-m-magnifying-glass" wire:click="check">Verifică (fără scriere)</x-filament::button>
                {{ $this->importAction }}
                {{ $this->rollbackAction }}
            </div>
            @if ($report)
                <p style="margin-top:1rem;font-size:.9rem">
                    <strong>{{ $report['batch']['title'] ?? $batch }}</strong> · furnizor {{ $report['batch']['supplier'] ?? '—' }}<br>
                    Prețuri: {{ $report['batch']['pricing'] ?? '—' }}<br>
                    Pe site acum: {{ $inSite['draft'] ?? 0 }} ciorne, {{ $inSite['published'] ?? 0 }} publicate
                    @if ($productsUrl && array_sum($inSite)) · <a href="{{ $productsUrl }}" style="text-decoration:underline">vezi produsele lotului</a> (le publici de acolo, după verificare)@endif
                </p>
                @if (! empty($report['batch']['not_included']))
                    <p style="font-size:.85rem;opacity:.75;margin-top:.4rem">Nu fac parte din import (rămân la furnizor pentru verificare): @foreach ($report['batch']['not_included'] as $k => $n){{ str_replace('_', ' ', $k) }} {{ $n }}@if (! $loop->last), @endif @endforeach.</p>
                @endif
            @endif
        </x-filament::section>

        @if ($report)
            <x-filament::section>
                <x-slot name="heading">{{ $mode === 'import' ? 'Rezultatul importului' : 'Verificare (nimic nu a fost scris)' }}</x-slot>
                <x-slot name="description">
                    {{ $report['counts']['total'] }} produse în lot ·
                    @foreach (collect($report['counts'])->except('total') as $k => $n){{ $labels[$k] ?? $k }}: {{ $n }}@if (! $loop->last) · @endif @endforeach
                    — în ordinea de publicare recomandată.
                </x-slot>
                <div style="overflow-x:auto">
                    <table style="width:100%;font-size:.88rem;border-collapse:collapse">
                        <thead><tr style="text-align:left;opacity:.7"><th style="padding:.35rem">#</th><th style="padding:.35rem">SKU</th><th style="padding:.35rem">Produs</th><th style="padding:.35rem">Preț cu TVA</th><th style="padding:.35rem">TVA</th><th style="padding:.35rem">Rezultat</th><th style="padding:.35rem">Detalii</th></tr></thead>
                        <tbody>
                            @foreach ($report['rows'] as $row)
                                <tr style="border-top:1px solid rgba(127,127,127,.2)">
                                    <td style="padding:.35rem">{{ $row['order'] }}</td>
                                    <td style="padding:.35rem;white-space:nowrap">{{ $row['sku'] }}</td>
                                    <td style="padding:.35rem">
                                        @if ($row['product_id'] && in_array($row['status'], ['creat', 'actualizat', 'neschimbat', 'de actualizat', 'publicat'], true))
                                            <a href="{{ \App\Filament\Resources\Products\ProductResource::getUrl('edit', ['record' => $row['product_id']]) }}" style="text-decoration:underline">{{ $row['name'] }}</a>
                                        @else
                                            {{ $row['name'] }}
                                        @endif
                                    </td>
                                    <td style="padding:.35rem;white-space:nowrap">{{ $row['price'] !== null ? number_format($row['price'], 2, ',', '.').' lei' : '—' }}</td>
                                    <td style="padding:.35rem">{{ $row['vat'] }}%</td>
                                    <td style="padding:.35rem;white-space:nowrap;font-weight:600;color:{{ $colors[$row['status']] ?? 'inherit' }}">{{ $labels[$row['status']] ?? $row['status'] }}</td>
                                    <td style="padding:.35rem;font-size:.82rem">{{ $row['message'] }}@foreach ($row['notes'] as $note)<br><span style="color:#d97706">⚠ {{ $note }}</span>@endforeach</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
