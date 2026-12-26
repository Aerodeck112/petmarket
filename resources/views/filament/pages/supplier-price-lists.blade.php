<x-filament-panels::page>
    <form wire:submit="check">
        {{ $this->form }}
        <div style="margin-top:1.25rem;display:flex;gap:.75rem;flex-wrap:wrap;align-items:center">
            <x-filament::button type="submit" color="gray" icon="heroicon-m-magnifying-glass">Verifică (fără scriere)</x-filament::button>
            {{ $this->applyAction }}
            {{ $this->downloadAction }}
            <span style="font-size:.85rem;opacity:.7">Potrivirea se face exact: codul furnizorului = SKU-ul produsului și EAN-ul = EAN-ul produsului.</span>
        </div>
    </form>

    @php
        $plan = $this->plan();
    @endphp
    @if ($plan)
        @php
            $labels = \App\Services\Pricing\SupplierPriceList::STATUSES;
            $lei = fn ($b) => $b === null ? '—' : number_format($b / 100, 2, ',', '.').' lei';
            $update = collect($plan['rows'])->where('status', 'actualizare');
            $review = collect($plan['rows'])->whereNotIn('status', ['actualizare', 'neschimbat', 'negasit']);
        @endphp
        <x-filament::section>
            <x-slot name="heading">Previzualizare: {{ $plan['list']['title'] }}</x-slot>
            <x-slot name="description">Adaos {{ $plan['options']['markup'] }}% · {{ $plan['counts']['total'] }} rânduri în listă. Nimic nu a fost scris încă.</x-slot>
            <table style="font-size:.9rem;border-collapse:collapse">
                @foreach ($labels as $key => $label)
                    @if ($plan['counts'][$key] ?? 0)
                        <tr style="border-top:1px solid rgba(127,127,127,.2)"><td style="padding:.3rem .8rem .3rem 0;text-align:right;font-weight:700">{{ $plan['counts'][$key] }}</td><td style="padding:.3rem 0">{{ $label }}</td></tr>
                    @endif
                @endforeach
            </table>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Se actualizează ({{ $update->count() }})</x-slot>
            @if ($update->isEmpty())
                <p style="opacity:.7">Niciun preț de schimbat cu aceste setări.</p>
            @else
                <div style="overflow-x:auto">
                    <table style="width:100%;font-size:.86rem;border-collapse:collapse">
                        <thead><tr style="text-align:left;opacity:.7"><th style="padding:.35rem">Cod</th><th style="padding:.35rem">Produs pe site</th><th style="padding:.35rem">Preț listă</th><th style="padding:.35rem">Acum</th><th style="padding:.35rem">Nou</th><th style="padding:.35rem">%</th><th style="padding:.35rem">Observații</th></tr></thead>
                        <tbody>
                            @foreach ($update->take(300) as $r)
                                <tr style="border-top:1px solid rgba(127,127,127,.2)">
                                    <td style="padding:.35rem;white-space:nowrap">{{ $r['sku'] }}</td>
                                    <td style="padding:.35rem"><a href="{{ \App\Filament\Resources\Products\ProductResource::getUrl('edit', ['record' => $r['product_id']]) }}" style="text-decoration:underline">{{ $r['site_name'] }}</a></td>
                                    <td style="padding:.35rem;white-space:nowrap">{{ $lei($r['list_gross']) }}</td>
                                    <td style="padding:.35rem;white-space:nowrap">{{ $lei($r['old']) }}</td>
                                    <td style="padding:.35rem;white-space:nowrap;font-weight:600">{{ $lei($r['new']) }}</td>
                                    <td style="padding:.35rem;white-space:nowrap">{{ $r['change_pct'] !== null ? number_format($r['change_pct'], 1, ',', '') : '' }}</td>
                                    <td style="padding:.35rem;font-size:.8rem">{{ $r['reason'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($update->count() > 300)<p style="font-size:.85rem;opacity:.7;margin-top:.5rem">… și încă {{ $update->count() - 300 }}. Lista completă este în raportul CSV.</p>@endif
            @endif
        </x-filament::section>

        @if ($review->isNotEmpty())
            <x-filament::section collapsible collapsed>
                <x-slot name="heading">De verificat, nu se aplică ({{ $review->count() }})</x-slot>
                <x-slot name="description">Corectează codul sau EAN-ul în fișa produsului, sau bifează opțiunea potrivită de mai sus, apoi verifică din nou.</x-slot>
                <div style="overflow-x:auto">
                    <table style="width:100%;font-size:.84rem;border-collapse:collapse">
                        <thead><tr style="text-align:left;opacity:.7"><th style="padding:.35rem">Cod</th><th style="padding:.35rem">În listă</th><th style="padding:.35rem">Pe site</th><th style="padding:.35rem">Acum → nou</th><th style="padding:.35rem">Motiv</th></tr></thead>
                        <tbody>
                            @foreach ($review->take(400) as $r)
                                <tr style="border-top:1px solid rgba(127,127,127,.2)">
                                    <td style="padding:.35rem;white-space:nowrap">{{ $r['sku'] }}</td>
                                    <td style="padding:.35rem">{{ \Illuminate\Support\Str::limit($r['name'], 60) }}</td>
                                    <td style="padding:.35rem">{{ $r['site_name'] ? \Illuminate\Support\Str::limit($r['site_name'], 60) : '—' }}</td>
                                    <td style="padding:.35rem;white-space:nowrap">{{ $lei($r['old']) }} → {{ $lei($r['new']) }}</td>
                                    <td style="padding:.35rem;font-size:.8rem"><strong>{{ $labels[$r['status']] ?? $r['status'] }}</strong>@if ($r['reason'])<br>{{ $r['reason'] }}@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
