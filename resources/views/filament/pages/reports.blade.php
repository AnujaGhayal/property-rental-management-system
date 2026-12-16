@php
    $th = 'text-align:left;padding:6px 10px;border-bottom:1px solid rgba(128,128,128,.35);font-weight:600;white-space:nowrap';
    $td = 'padding:6px 10px;border-bottom:1px solid rgba(128,128,128,.15)';
    $tbl = 'width:100%;border-collapse:collapse;font-size:.875rem';
    $occupancy = $this->occupancy();
    $matrix = $this->rentalMatrix();
    $expiring = $this->expiring();
    $collection = $this->collection();
    $overdue = $this->overdue();
    $payments = $this->payments();
@endphp
<x-filament-panels::page>
    {{ $this->form }}

    <x-filament::section heading="Collected vs outstanding rent" description="Instalments in the selected period (cancelled and waived excluded).">
        <table style="{{ $tbl }}">
            <thead><tr>@foreach (['Scheduled', 'Collected', 'Outstanding', 'Overdue', 'Collection rate'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr></thead>
            <tbody><tr>
                <td style="{{ $td }}">{{ \App\Support\Money::format($collection['scheduled']) }}</td>
                <td style="{{ $td }}">{{ \App\Support\Money::format($collection['collected']) }}</td>
                <td style="{{ $td }}">{{ \App\Support\Money::format($collection['outstanding']) }}</td>
                <td style="{{ $td }};color:#dc2626">{{ \App\Support\Money::format($collection['overdue']) }}</td>
                <td style="{{ $td }}">{{ $collection['rate'] }}</td>
            </tr></tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="Occupancy by property">
        <table style="{{ $tbl }}">
            <thead><tr>@foreach (['Property', 'Units', 'Occupied', 'Reserved', 'Available', 'Unavailable', 'Occupancy'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr></thead>
            <tbody>
            @forelse ($occupancy as $r)
                <tr><td style="{{ $td }}">{{ $r['name'] }}</td><td style="{{ $td }}">{{ $r['total'] }}</td><td style="{{ $td }}">{{ $r['occupied'] }}</td><td style="{{ $td }}">{{ $r['reserved'] }}</td><td style="{{ $td }}">{{ $r['available'] }}</td><td style="{{ $td }}">{{ $r['unavailable'] }}</td><td style="{{ $td }}">{{ $r['rate'] }}</td></tr>
            @empty
                <tr><td style="{{ $td }}" colspan="7">No properties match the filters.</td></tr>
            @endforelse
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="Rentals by type and status" description="Rentals whose term overlaps the selected period.">
        <table style="{{ $tbl }}">
            <thead><tr><th style="{{ $th }}">Type</th>@foreach ($matrix['statuses'] as $label)<th style="{{ $th }}">{{ $label }}</th>@endforeach<th style="{{ $th }}">Total</th></tr></thead>
            <tbody>
            @foreach ($matrix['types'] as $type => $typeLabel)
                <tr><td style="{{ $td }}">{{ $typeLabel }}</td>
                    @foreach ($matrix['statuses'] as $status => $label)<td style="{{ $td }}">{{ $matrix['matrix'][$type][$status] ?? 0 }}</td>@endforeach
                    <td style="{{ $td }};font-weight:600">{{ array_sum($matrix['matrix'][$type] ?? []) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="Expiring rentals" description="Active rentals ending within the next 1 / 7 / 15 / 30 days.">
        <table style="{{ $tbl }};margin-bottom:12px">
            <thead><tr>@foreach ($expiring['buckets'] as $d => $n)<th style="{{ $th }}">Within {{ $d }} {{ $d === 1 ? 'day' : 'days' }}</th>@endforeach</tr></thead>
            <tbody><tr>@foreach ($expiring['buckets'] as $n)<td style="{{ $td }}">{{ $n }}</td>@endforeach</tr></tbody>
        </table>
        <table style="{{ $tbl }}">
            <thead><tr>@foreach (['Rental', 'Property / unit', 'Tenant', 'Ends', 'Days left'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr></thead>
            <tbody>
            @forelse ($expiring['list'] as $r)
                <tr><td style="{{ $td }}"><a href="{{ \App\Filament\Resources\Rentals\RentalResource::getUrl('view', ['record' => $r['id']]) }}">#{{ $r['id'] }}</a></td><td style="{{ $td }}">{{ $r['unit'] }}</td><td style="{{ $td }}">{{ $r['tenant'] }}</td><td style="{{ $td }}">{{ $r['end'] }}</td><td style="{{ $td }}">{{ $r['days'] }}</td></tr>
            @empty
                <tr><td style="{{ $td }}" colspan="5">Nothing expires in the next 30 days.</td></tr>
            @endforelse
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="Overdue instalments" description="Unpaid instalments past their due date (first 100 shown; export for the full list).">
        <table style="{{ $tbl }}">
            <thead><tr>@foreach (['Rental', 'Property / unit', 'Tenant', 'Instalment', 'Due', 'Days overdue', 'Outstanding'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr></thead>
            <tbody>
            @forelse ($overdue as $r)
                <tr><td style="{{ $td }}"><a href="{{ \App\Filament\Resources\Rentals\RentalResource::getUrl('view', ['record' => $r['rental']]) }}">#{{ $r['rental'] }}</a></td><td style="{{ $td }}">{{ $r['unit'] }}</td><td style="{{ $td }}">{{ $r['tenant'] }}</td><td style="{{ $td }}">{{ $r['sequence'] }}</td><td style="{{ $td }}">{{ $r['due'] }}</td><td style="{{ $td }}">{{ $r['days'] }}</td><td style="{{ $td }}">{{ $r['amount'] }}</td></tr>
            @empty
                <tr><td style="{{ $td }}" colspan="7">No overdue instalments.</td></tr>
            @endforelse
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="Payments by status">
        <table style="{{ $tbl }}">
            <thead><tr>@foreach (['Status', 'Payments', 'Total'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr></thead>
            <tbody>@foreach ($payments as $r)<tr><td style="{{ $td }}">{{ $r['status'] }}</td><td style="{{ $td }}">{{ $r['count'] }}</td><td style="{{ $td }}">{{ $r['total'] }}</td></tr>@endforeach</tbody>
        </table>
    </x-filament::section>
</x-filament-panels::page>
