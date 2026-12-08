<x-filament-panels::page>
    <form wire:submit="previewChanges">
        {{ $this->form }}
        <div style="margin-top:1.25rem;display:flex;gap:.75rem;flex-wrap:wrap;align-items:center">
            <x-filament::button type="submit" color="gray" icon="heroicon-m-eye">Previzualizează</x-filament::button>
            {{ $this->applyAction }}
            <span style="font-size:.85rem;opacity:.7">Întâi previzualizează: vezi câte prețuri se schimbă și câteva exemple, apoi aplică.</span>
        </div>
    </form>

    @if ($preview)
        <x-filament::section>
            <x-slot name="heading">Previzualizare: {{ $preview['summary'] }}</x-slot>
            <x-slot name="description">{{ $preview['products'] }} produse vizate · {{ $preview['changed'] }} prețuri se schimbă</x-slot>
            @if ($preview['sample'])
                <table style="width:100%;font-size:.9rem;border-collapse:collapse">
                    <thead><tr style="text-align:left;opacity:.7"><th style="padding:.4rem">Produs</th><th style="padding:.4rem">Acum</th><th style="padding:.4rem">După</th></tr></thead>
                    <tbody>
                        @foreach ($preview['sample'] as $row)
                            <tr style="border-top:1px solid rgba(127,127,127,.2)">
                                <td style="padding:.4rem">{{ $row['name'] }}</td>
                                <td style="padding:.4rem;white-space:nowrap">{{ $row['old'] }}</td>
                                <td style="padding:.4rem;white-space:nowrap;font-weight:600">{{ $row['new'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($preview['changed'] > count($preview['sample']))
                    <p style="font-size:.85rem;opacity:.7;margin-top:.5rem">… și încă {{ $preview['changed'] - count($preview['sample']) }}.</p>
                @endif
            @else
                <p>Niciun preț nu se schimbă cu aceste setări.</p>
            @endif
        </x-filament::section>
    @endif

    <x-filament::section>
        <x-slot name="heading">Istoricul modificărilor</x-slot>
        <x-slot name="description">Ultimele 30 de modificări în bloc. „Anulează” pune înapoi prețurile de dinainte.</x-slot>
        @if ($history->isEmpty())
            <p style="opacity:.7">Nicio modificare încă.</p>
        @else
            <table style="width:100%;font-size:.9rem;border-collapse:collapse">
                <thead><tr style="text-align:left;opacity:.7"><th style="padding:.4rem">Data</th><th style="padding:.4rem">Modificarea</th><th style="padding:.4rem">Produse</th><th style="padding:.4rem">De către</th><th style="padding:.4rem"></th></tr></thead>
                <tbody>
                    @foreach ($history as $change)
                        <tr style="border-top:1px solid rgba(127,127,127,.2);{{ $change->reverted_at ? 'opacity:.55' : '' }}">
                            <td style="padding:.4rem;white-space:nowrap">{{ $change->created_at->format('d.m.Y H:i') }}</td>
                            <td style="padding:.4rem">{{ $change->description }}</td>
                            <td style="padding:.4rem">{{ $change->products_count }}</td>
                            <td style="padding:.4rem">{{ $change->user?->name ?? 'Actualizare automată' }}</td>
                            <td style="padding:.4rem;white-space:nowrap">
                                @if ($change->reverted_at)
                                    Anulată {{ $change->reverted_at->format('d.m.Y H:i') }}@if ($change->reverted_skipped) ({{ $change->reverted_skipped }} neatinse)@endif
                                @else
                                    {{ ($this->revertAction)(['change' => $change->id]) }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

</x-filament-panels::page>
