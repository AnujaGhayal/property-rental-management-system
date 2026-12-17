<?php

namespace App\Filament\Resources\Rentals;

use App\Enums\RentalStatus;
use App\Enums\RentalType;
use App\Filament\Resources\Rentals\Pages\CreateRental;
use App\Filament\Resources\Rentals\Pages\ListRentals;
use App\Filament\Resources\Rentals\Pages\ViewRental;
use App\Filament\Resources\Rentals\Support\MidtermMath;
use App\Filament\Resources\Rentals\Support\RentalActions;
use App\Filament\Support\ToolsKit;
use App\Models\Property;
use App\Models\Rental;
use App\Services\RentalService;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class RentalResource extends Resource
{
    protected static ?string $model = Rental::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Rentals';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'id';

    public static function getRecordTitle(?\Illuminate\Database\Eloquent\Model $record): string|\Illuminate\Contracts\Support\Htmlable|null
    {
        return $record ? 'Rental #'.$record->getKey() : null;
    }

    public static function getEloquentQuery(): Builder
    {
        $u = auth()->user();
        $q = parent::getEloquentQuery()->visibleTo($u)->with(['unit.building', 'property', 'tenant', 'landlord']);
        if ($u && ($u->isStaff() ? ! ToolsKit::can('rentals.view') : false)) return $q->whereRaw('1 = 0');

        return $q;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query) {
                $query->select('rentals.*')->selectSub(
                    "select coalesce(sum(i.amount - i.paid_amount), 0) from instalments i where i.rental_id = rentals.id and i.status in ('scheduled','partially_paid')", 'outstanding_amount');

                return $query;
            })
            ->defaultSort('id', 'desc')
            ->recordUrl(fn (Rental $r) => static::getUrl('view', ['record' => $r]))
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('type')->badge()->sortable(),
                TextColumn::make('status')->badge()->sortable(),
                TextColumn::make('unit.unit_number')->label('Unit')->description(fn (Rental $r) => $r->property?->name.($r->unit?->building ? ' — '.$r->unit->building->name : ''))->searchable(),
                TextColumn::make('tenant.name')->label('Tenant')->searchable(),
                TextColumn::make('landlord.name')->label('Landlord')->searchable(),
                TextColumn::make('start_date')->date('d M Y')->sortable(),
                TextColumn::make('end_date')->date('d M Y')->sortable(),
                TextColumn::make('annual_rent')->label('Annual rent')->formatStateUsing(fn ($state) => ToolsKit::money($state))->sortable(),
                TextColumn::make('outstanding_amount')->label('Outstanding')->formatStateUsing(fn ($state) => ToolsKit::money($state))->sortable()
                    ->color(fn ($state) => (float) $state > 0 ? 'warning' : 'success'),
            ])
            ->filters([
                SelectFilter::make('type')->options(RentalType::options()),
                SelectFilter::make('status')->options(RentalStatus::options()),
                SelectFilter::make('expiring')->label('Expiring within')
                    ->options([30 => '30 days', 15 => '15 days', 7 => '7 days', 1 => '1 day'])
                    ->query(function (Builder $query, array $data) {
                        if (! filled($data['value'])) return $query;

                        return $query->where('status', RentalStatus::Active->value)->whereBetween('end_date', [today()->toDateString(), today()->addDays((int) $data['value'])->toDateString()]);
                    }),
                SelectFilter::make('property_id')->label('Property')->searchable()
                    ->options(fn () => Property::whereIn('id', static::getEloquentQuery()->reorder()->select('rentals.property_id')->distinct())->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([ViewAction::make(), ...RentalActions::all()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn ($state) => $state === null ? null : ToolsKit::money($state);
        $isStaff = fn () => (bool) auth()->user()?->isStaff();

        return $schema->components([
            Callout::make('The signed agreement document is missing')->warning()
                ->description('This existing agreement was registered without an uploaded copy. Upload it from the “Upload agreement document” action.')
                ->visible(fn (Rental $r) => $r->agreement_document_missing),

            Section::make('Rental')->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('type')->badge(),
                TextEntry::make('status')->badge(),
                TextEntry::make('id')->label('Reference')->formatStateUsing(fn ($state) => 'RNT-'.str_pad((string) $state, 6, '0', STR_PAD_LEFT)),
                TextEntry::make('property.name')->label('Property'),
                TextEntry::make('unit.building.name')->label('Building')->placeholder('—'),
                TextEntry::make('unit.unit_number')->label('Unit'),
                TextEntry::make('landlord.name')->label('Landlord'),
                TextEntry::make('tenant.name')->label('Tenant'),
                TextEntry::make('original_start_date')->label('Original start date')->date('d M Y'),
                TextEntry::make('start_date')->label('Start date')->date('d M Y'),
                TextEntry::make('end_date')->label('End date')->date('d M Y'),
                TextEntry::make('duration_months')->label('Duration')->suffix(' months'),
                TextEntry::make('annual_rent')->label('Annual rent')->formatStateUsing($money),
                TextEntry::make('security_deposit')->label('Security deposit')->formatStateUsing($money),
                TextEntry::make('instalment_count')->label('Payment plan')->formatStateUsing(fn ($state, $record) => \App\Services\InstalmentCalculator::planLabel((int) $state, (int) $record->duration_months)),
                TextEntry::make('deposit_received_at')->label('Deposit received')->dateTime('d M Y')->placeholder('Not yet'),
                TextEntry::make('move_in_confirmed_at')->label('Move-in confirmed')->dateTime('d M Y')->placeholder('Not yet'),
                TextEntry::make('termination_effective_date')->label('Terminated effective')->date('d M Y')->visible(fn (Rental $r) => $r->termination_effective_date !== null),
                TextEntry::make('registrar.name')->label('Registered by')->placeholder('—')->visible($isStaff),
                TextEntry::make('previousRental.id')->label('Previous rental (renewal chain)')->placeholder('—')
                    ->formatStateUsing(fn ($state) => $state ? 'Rental #'.$state : null)
                    ->url(fn (Rental $r) => $r->previous_rental_id && auth()->user()?->can('view', $r->previousRental) ? static::getUrl('view', ['record' => $r->previous_rental_id]) : null),
                TextEntry::make('nextRental.id')->label('Next rental (renewal chain)')->placeholder('—')
                    ->formatStateUsing(fn ($state) => $state ? 'Rental #'.$state : null)
                    ->url(fn (Rental $r) => $r->nextRental && auth()->user()?->can('view', $r->nextRental) ? static::getUrl('view', ['record' => $r->nextRental->id]) : null),
                TextEntry::make('notes')->placeholder('—')->columnSpanFull()->visible($isStaff),
            ]),

            Section::make('Midterm summary')->description('Calculated from the agreement dates and the actual payment schedule.')
                ->visible(fn (Rental $r) => $r->type === RentalType::Midterm)->schema([
                    TextEntry::make('midterm_summary')->hiddenLabel()->html()->columnSpanFull()
                        ->state(fn (Rental $r) => static::summaryHtml($r)),
                ]),

            Section::make('Instalment schedule')->schema([
                RepeatableEntry::make('instalments')->hiddenLabel()->table([
                    TableColumn::make('#'), TableColumn::make('Due date'), TableColumn::make('Amount'), TableColumn::make('Paid'), TableColumn::make('Status'), TableColumn::make('Paid on'),
                ])->schema([
                    TextEntry::make('sequence'),
                    TextEntry::make('due_date')->date('d M Y'),
                    TextEntry::make('amount')->formatStateUsing($money),
                    TextEntry::make('paid_amount')->formatStateUsing($money),
                    TextEntry::make('display_status')->badge(),
                    TextEntry::make('paid_at')->date('d M Y')->placeholder('—'),
                ]),
            ]),

            Section::make('Payment history')->collapsible()->schema([
                RepeatableEntry::make('payments')->hiddenLabel()->table([
                    TableColumn::make('Reference'), TableColumn::make('Amount'), TableColumn::make('Method'), TableColumn::make('Status'), TableColumn::make('Paid on'),
                ])->schema([
                    TextEntry::make('reference')->url(fn ($record) => $record->receipt_number ? route('payments.receipt', $record) : null, true),
                    TextEntry::make('amount')->formatStateUsing($money),
                    TextEntry::make('method')->formatStateUsing(fn ($state) => str($state)->headline()),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('paid_at')->dateTime('d M Y H:i')->placeholder('—'),
                ]),
            ]),

            Section::make('Agreements')->description('Each version links to its printable copy; amendments and renewals reference the version they replace.')->schema([
                RepeatableEntry::make('agreements')->hiddenLabel()->table([
                    TableColumn::make('Reference'), TableColumn::make('Kind'), TableColumn::make('Version'), TableColumn::make('Status'), TableColumn::make('Period'), TableColumn::make('Replaces'),
                ])->schema([
                    TextEntry::make('reference')->url(fn ($record) => route('agreements.print', $record), true)->color('primary'),
                    TextEntry::make('kind')->badge(),
                    TextEntry::make('version'),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('start_date')->formatStateUsing(fn ($state, $record) => $record->start_date->format('d M Y').' – '.$record->end_date->format('d M Y')),
                    TextEntry::make('parent.reference')->placeholder('—'),
                ]),
            ]),

            Section::make('Occupants')->collapsible()->schema([
                RepeatableEntry::make('occupants')->hiddenLabel()->table([
                    TableColumn::make('Name'), TableColumn::make('Relationship'), TableColumn::make('Moved in'), TableColumn::make('Moved out'),
                ])->schema([
                    TextEntry::make('full_name'),
                    TextEntry::make('relationship')->formatStateUsing(fn ($state) => str($state)->headline()),
                    TextEntry::make('moved_in_on')->date('d M Y')->placeholder('—'),
                    TextEntry::make('moved_out_on')->date('d M Y')->placeholder('—'),
                ]),
            ]),

            Section::make('Renewals & mid-term requests')->collapsible()->schema([
                RepeatableEntry::make('renewalRequests')->label('Renewal requests')->table([
                    TableColumn::make('Proposed period'), TableColumn::make('Proposed rent'), TableColumn::make('Status'), TableColumn::make('Requested'),
                ])->schema([
                    TextEntry::make('proposed_start_date')->formatStateUsing(fn ($state, $record) => $record->proposed_start_date->format('d M Y').' – '.$record->proposed_end_date->format('d M Y')),
                    TextEntry::make('proposed_annual_rent')->formatStateUsing($money),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('created_at')->date('d M Y'),
                ]),
                RepeatableEntry::make('midTermRequests')->label('Mid-term requests')->table([
                    TableColumn::make('Type'), TableColumn::make('Title'), TableColumn::make('Effective'), TableColumn::make('Status'),
                ])->schema([
                    TextEntry::make('type')->badge(),
                    TextEntry::make('title'),
                    TextEntry::make('effective_date')->date('d M Y'),
                    TextEntry::make('status')->badge(),
                ]),
            ]),
        ]);
    }

    /** Summary panel for Midterm rentals (RentalService::summary). */
    public static function summaryHtml(Rental $r): HtmlString
    {
        $s = app(RentalService::class)->summary($r);
        $kv = ToolsKit::kv([
            'Total duration' => $s['total_duration']['text'],
            'Elapsed' => $s['elapsed']['text'],
            'Remaining' => $s['remaining']['text'],
            'Contract total' => MidtermMath::money($s['contract_total']),
            'Amount paid' => MidtermMath::money($s['amount_paid']),
            'Outstanding (remaining contractual balance)' => MidtermMath::money($s['remaining_contractual_balance']),
            'Overdue amount' => MidtermMath::money($s['overdue_amount']),
            'Last payment date' => MidtermMath::fmtDate($s['last_payment_date']),
            'Rent paid through' => MidtermMath::fmtDate($s['rent_paid_through']),
            'Next due date' => MidtermMath::fmtDate($s['next_due_date']),
            'Next instalment amount' => MidtermMath::money($s['next_instalment_amount']),
            'Instalments paid' => $s['instalments_paid'].' of '.$s['instalments_total'],
        ]);
        $upcoming = $s['upcoming'] ? '<div class="mt-3 text-sm"><div class="text-gray-500">Upcoming instalments</div><ul class="list-disc ps-5">'
            .collect($s['upcoming'])->map(fn ($u) => '<li>'.e(MidtermMath::fmtDate($u['due_date'])).' — '.e(MidtermMath::money($u['amount'])).'</li>')->implode('').'</ul></div>' : '';

        return new HtmlString((string) $kv.$upcoming);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRentals::route('/'),
            'create' => CreateRental::route('/create'),
            'view' => ViewRental::route('/{record}'),
        ];
    }
}
