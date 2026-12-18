<?php

namespace App\Filament\Pages;

use App\Enums\InstalmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\RentalStatus;
use App\Enums\RentalType;
use App\Enums\Role;
use App\Filament\Support\ToolsKit;
use App\Models\Instalment;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Rental;
use App\Models\User;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Operational reports for staff, filterable by date range, landlord and property. Plain aggregates; CSV export for the detailed lists. */
class Reports extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Reports';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Reports';

    protected static ?string $title = 'Reports';

    protected static ?string $slug = 'reports';

    protected string $view = 'filament.pages.reports';

    public ?array $data = [];

    /** Hidden from the menu for now (the page, permission and exports still work if opened directly). Remove this method to show it again. */
    public static function shouldRegisterNavigation(): bool { return false; }

    public static function canAccess(): bool
    {
        return ToolsKit::can('reports.view');
    }

    public function mount(): void
    {
        $this->form->fill(['from' => null, 'until' => null, 'landlord_id' => null, 'property_id' => null]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(['default' => 1, 'md' => 4])->components([
            DatePicker::make('from')->label('From')->native(false)->live()->helperText('Rentals active in the period, instalments due, payments made.'),
            DatePicker::make('until')->label('Until')->native(false)->live()->afterOrEqual('from'),
            Select::make('landlord_id')->label('Landlord')->searchable()->native(false)->live()->placeholder('All landlords')
                ->options(fn () => User::role(Role::Landlord->value)->orderBy('name')->pluck('name', 'id')->all()),
            Select::make('property_id')->label('Property')->searchable()->native(false)->live()->placeholder('All properties')
                ->options(fn () => Property::query()->when($this->data['landlord_id'] ?? null, fn ($q, $l) => $q->where('owner_id', $l))->orderBy('name')->pluck('name', 'id')->all()),
        ]);
    }

    private function f(string $k): mixed
    {
        return filled($this->data[$k] ?? null) ? $this->data[$k] : null;
    }

    private function rentals(): Builder
    {
        return Rental::query()
            ->when($this->f('landlord_id'), fn ($q, $v) => $q->where('rentals.landlord_id', $v))
            ->when($this->f('property_id'), fn ($q, $v) => $q->where('rentals.property_id', $v))
            ->when($this->f('until'), fn ($q, $v) => $q->whereDate('rentals.start_date', '<=', $v))
            ->when($this->f('from'), fn ($q, $v) => $q->whereDate('rentals.end_date', '>=', $v));
    }

    /** Instalments of rentals matching the landlord / property filters, restricted to the date range by due date. */
    private function instalments(): Builder
    {
        return Instalment::query()->join('rentals', 'rentals.id', '=', 'instalments.rental_id')->whereNull('rentals.deleted_at')
            ->whereNotIn('instalments.status', [InstalmentStatus::Cancelled->value, InstalmentStatus::Waived->value])
            ->when($this->f('landlord_id'), fn ($q, $v) => $q->where('rentals.landlord_id', $v))
            ->when($this->f('property_id'), fn ($q, $v) => $q->where('rentals.property_id', $v))
            ->when($this->f('from'), fn ($q, $v) => $q->whereDate('instalments.due_date', '>=', $v))
            ->when($this->f('until'), fn ($q, $v) => $q->whereDate('instalments.due_date', '<=', $v));
    }

    public function occupancy(): array
    {
        return Property::query()
            ->when($this->f('landlord_id'), fn ($q, $v) => $q->where('owner_id', $v))
            ->when($this->f('property_id'), fn ($q, $v) => $q->where('id', $v))
            ->withCount([
                'units as total', 'units as occupied' => fn ($q) => $q->where('status', 'occupied'), 'units as reserved' => fn ($q) => $q->where('status', 'reserved'),
                'units as available' => fn ($q) => $q->where('status', 'available'), 'units as unavailable' => fn ($q) => $q->where('status', 'unavailable'),
            ])->orderBy('name')->get()
            ->map(fn ($p) => ['name' => $p->name, 'total' => $p->total, 'occupied' => $p->occupied, 'reserved' => $p->reserved, 'available' => $p->available, 'unavailable' => $p->unavailable,
                'rate' => $p->total ? round($p->occupied / $p->total * 100).'%' : '—'])->all();
    }

    /** @return array{types: array<string,string>, statuses: array<string,string>, matrix: array<string, array<string,int>>} */
    public function rentalMatrix(): array
    {
        $rows = $this->rentals()->select('type', 'status', DB::raw('count(*) as n'))->groupBy('type', 'status')->get();
        $matrix = [];
        foreach ($rows as $r) $matrix[$r->type->value][$r->status->value] = (int) $r->n;

        return ['types' => RentalType::options(), 'statuses' => RentalStatus::options(), 'matrix' => $matrix];
    }

    public function expiring(): array
    {
        $base = Rental::query()->where('status', RentalStatus::Active->value)
            ->when($this->f('landlord_id'), fn ($q, $v) => $q->where('landlord_id', $v))->when($this->f('property_id'), fn ($q, $v) => $q->where('property_id', $v));
        $buckets = [];
        foreach ([1, 7, 15, 30] as $d) {
            $buckets[$d] = (clone $base)->whereBetween('end_date', [today()->toDateString(), today()->addDays($d)->toDateString()])->count();
        }
        $list = (clone $base)->with(['unit', 'property', 'tenant'])->whereBetween('end_date', [today()->toDateString(), today()->addDays(30)->toDateString()])->orderBy('end_date')->limit(50)->get()
            ->map(fn (Rental $r) => ['id' => $r->id, 'unit' => $r->property?->name.' — '.$r->unit?->unit_number, 'tenant' => $r->tenant?->name, 'end' => $r->end_date->format('d M Y'), 'days' => $r->daysUntilExpiry()])->all();

        return ['buckets' => $buckets, 'list' => $list];
    }

    public function collection(): array
    {
        $t = $this->instalments()->selectRaw("coalesce(sum(instalments.amount),0) as total, coalesce(sum(instalments.paid_amount),0) as paid,
            coalesce(sum(case when instalments.status in ('scheduled','partially_paid') and instalments.due_date < ? then instalments.amount - instalments.paid_amount else 0 end),0) as overdue", [today()->toDateString()])->first();
        $total = Money::toCents($t->total);
        $paid = Money::toCents($t->paid);

        return ['scheduled' => Money::fromCents($total), 'collected' => Money::fromCents($paid), 'outstanding' => Money::fromCents($total - $paid), 'overdue' => Money::fromCents(Money::toCents($t->overdue)),
            'rate' => $total ? round($paid / $total * 100).'%' : '—'];
    }

    public function overdueQuery(): Builder
    {
        return $this->instalments()->whereIn('instalments.status', [InstalmentStatus::Scheduled->value, InstalmentStatus::PartiallyPaid->value])
            ->whereDate('instalments.due_date', '<', today()->toDateString())->select('instalments.*')->with(['rental.tenant', 'rental.property', 'rental.unit'])->orderBy('instalments.due_date');
    }

    public function overdue(): array
    {
        return $this->overdueQuery()->limit(100)->get()->map(fn (Instalment $i) => $this->overdueRow($i))->all();
    }

    private function overdueRow(Instalment $i): array
    {
        return ['rental' => $i->rental_id, 'unit' => $i->rental->property?->name.' — '.$i->rental->unit?->unit_number, 'tenant' => $i->rental->tenant?->name, 'sequence' => $i->sequence,
            'due' => $i->due_date->format('d M Y'), 'days' => (int) $i->due_date->diffInDays(today()), 'amount' => Money::format($i->outstanding)];
    }

    public function payments(): array
    {
        $q = Payment::query()->join('rentals', 'rentals.id', '=', 'payments.rental_id')
            ->when($this->f('landlord_id'), fn ($q, $v) => $q->where('rentals.landlord_id', $v))->when($this->f('property_id'), fn ($q, $v) => $q->where('rentals.property_id', $v))
            ->when($this->f('from'), fn ($q, $v) => $q->whereDate(DB::raw('coalesce(payments.paid_at, payments.created_at)'), '>=', $v))
            ->when($this->f('until'), fn ($q, $v) => $q->whereDate(DB::raw('coalesce(payments.paid_at, payments.created_at)'), '<=', $v));
        $rows = $q->select('payments.status', DB::raw('count(*) as n'), DB::raw('coalesce(sum(payments.amount),0) as total'))->groupBy('payments.status')->get()->keyBy(fn ($r) => $r->status instanceof PaymentStatus ? $r->status->value : $r->status);

        return collect(PaymentStatus::cases())->map(fn (PaymentStatus $s) => ['status' => $s->getLabel(), 'count' => (int) ($rows[$s->value]->n ?? 0), 'total' => Money::format($rows[$s->value]->total ?? 0)])->all();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportOverdue')->label('Export overdue instalments (CSV)')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->action(fn () => $this->csv('overdue-instalments', ['Rental', 'Property / unit', 'Tenant', 'Instalment', 'Due date', 'Days overdue', 'Outstanding'],
                    $this->overdueQuery()->get()->map(fn (Instalment $i) => array_values(Arr::except($this->overdueRow($i), []))))),
            Action::make('exportRentals')->label('Export rentals (CSV)')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->action(fn () => $this->csv('rentals', ['Rental', 'Type', 'Status', 'Property', 'Unit', 'Landlord', 'Tenant', 'Start', 'End', 'Annual rent', 'Outstanding'],
                    $this->rentals()->with(['property', 'unit', 'landlord', 'tenant'])->withSum(['instalments as outstanding_sum' => fn ($q) => $q->whereIn('status', ['scheduled', 'partially_paid'])], 'amount')
                        ->withSum(['instalments as outstanding_paid' => fn ($q) => $q->whereIn('status', ['scheduled', 'partially_paid'])], 'paid_amount')
                        ->orderBy('id')->get()->map(fn (Rental $r) => [$r->id, $r->type->value, $r->status->getLabel(), $r->property?->name, $r->unit?->unit_number, $r->landlord?->name, $r->tenant?->name,
                            $r->start_date->toDateString(), $r->end_date->toDateString(), $r->annual_rent, Money::fromCents(Money::toCents($r->outstanding_sum ?? 0) - Money::toCents($r->outstanding_paid ?? 0))]))),
        ];
    }

    private function csv(string $name, array $header, $rows)
    {
        abort_unless(static::canAccess(), 403);
        $safe = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;

        return response()->streamDownload(function () use ($header, $rows, $safe) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $header);
            foreach ($rows as $r) fputcsv($out, array_map($safe, (array) $r));
            fclose($out);
        }, $name.'-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }
}
