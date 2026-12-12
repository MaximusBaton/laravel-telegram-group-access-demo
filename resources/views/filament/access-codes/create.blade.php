<x-filament-panels::page>
    @if ($codes === [])
        <form wire:submit="generate">
            {{ $this->form }}

            <div style="margin-top: 1.5rem">
                <x-filament::button type="submit">Create codes</x-filament::button>
            </div>
        </form>
    @else
        <x-filament::section>
            <x-slot name="heading">{{ count($codes) }} {{ \Illuminate\Support\Str::plural('code', count($codes)) }} for {{ $planName }}</x-slot>
            <x-slot name="description">
                Copy or download them now. Only a hash of each code is stored, so they cannot be shown again after you leave this page.
            </x-slot>

            <table style="width: 100%; border-collapse: collapse; font-size: 0.875rem">
                <thead>
                    <tr>
                        <th style="text-align: left; padding: 0.375rem 0.5rem">Code</th>
                        <th style="text-align: left; padding: 0.375rem 0.5rem">Link to the bot</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($codes as $code)
                        <tr style="border-top: 1px solid rgba(127, 127, 127, 0.2)">
                            <td style="padding: 0.375rem 0.5rem; font-family: monospace">{{ $code }}</td>
                            <td style="padding: 0.375rem 0.5rem; font-family: monospace; word-break: break-all">{{ $this->link($code) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div style="margin-top: 1.5rem; display: flex; gap: 0.75rem">
                <x-filament::button wire:click="downloadCsv" icon="heroicon-o-arrow-down-tray">Download CSV</x-filament::button>
                <x-filament::button wire:click="forget" color="gray">Done, hide the codes</x-filament::button>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
