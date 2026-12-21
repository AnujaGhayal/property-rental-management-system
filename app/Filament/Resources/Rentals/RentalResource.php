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
use App\Models\Attachment;
use App\Models\Property;
use App\Models\Rental;
use App\Services\RentalService;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Html;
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
        $q = parent::getEloquentQuery()->visibleTo($u)->with(['unit.property', 'property', 'tenant', 'landlord']);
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
                TextColumn::make('status')->badge()->sortable()
                    ->state(fn (Rental $record) => \App\Filament\Support\StatusFilters::rentalLabel($record->status))
                    ->color(fn (Rental $record) => $record->status->getColor()),
                TextColumn::make('unit.unit_number')->label('Unit')->description(fn (Rental $r) => $r->property?->name)->searchable(),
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
                SelectFilter::make('status')->options(fn () => \App\Filament\Support\StatusFilters::rentalOptions(static::getEloquentQuery()))
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? \App\Filament\Support\StatusFilters::filterRental($query, $data['value'])
                        : $query),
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

            Section::make('Rental')->columnSpanFull()->columns(['default' => 1, 'md' => 4])->schema([
                TextEntry::make('type')->badge(),
                TextEntry::make('status')->badge(),
                TextEntry::make('id')->label('Reference')->formatStateUsing(fn ($state) => 'RNT-'.str_pad((string) $state, 6, '0', STR_PAD_LEFT)),
                TextEntry::make('property.name')->label('Property'),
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
                ->visible(fn (Rental $r) => $r->type === RentalType::Midterm)->columnSpanFull()->schema([
                    TextEntry::make('midterm_summary')->hiddenLabel()->html()->columnSpanFull()
                        ->state(fn (Rental $r) => static::summaryHtml($r)),
                ]),

            Section::make('Instalment schedule')->columnSpanFull()->schema([
                Html::make(function (Rental $r) {
                    $instalments = $r->instalments;
                    if ($instalments->isEmpty()) return new HtmlString('<p style="color:#a1a1aa;font-size:14px">No instalments recorded.</p>');

                    $rows = $instalments->map(function ($i) {
                        $status = $i->display_status?->getLabel() ?? '—';
                        $color = match ($i->display_status?->getColor()) {
                            'success' => '#4ade80', 'danger' => '#f87171', default => '#93c5fd',
                        };

                        return '<tr style="border-top:1px solid #303036">'
                            .'<td style="padding:12px 14px;color:#a1a1aa">'.e($i->sequence).'</td>'
                            .'<td style="padding:12px 14px;white-space:nowrap">'.e($i->due_date?->format('d M Y') ?? '—').'</td>'
                            .'<td style="padding:12px 14px;white-space:nowrap">'.e(ToolsKit::money($i->amount)).'</td>'
                            .'<td style="padding:12px 14px;white-space:nowrap">'.e(ToolsKit::money($i->paid_amount)).'</td>'
                            .'<td style="padding:12px 14px"><span style="display:inline-block;border:1px solid '.$color.'55;border-radius:999px;background:'.$color.'18;padding:3px 9px;color:'.$color.';font-size:12px">'.e($status).'</span></td>'
                            .'<td style="padding:12px 14px;white-space:nowrap;color:#a1a1aa">'.e($i->paid_at?->format('d M Y') ?? '—').'</td></tr>';
                    })->implode('');

                    return new HtmlString('<div style="overflow-x:auto;border:1px solid #3f3f46;border-radius:12px"><table style="width:100%;min-width:680px;border-collapse:collapse;text-align:left;font-size:13px"><thead style="background:#202023;color:#a1a1aa"><tr><th style="padding:12px 14px;font-weight:600">#</th><th style="padding:12px 14px;font-weight:600">Due date</th><th style="padding:12px 14px;font-weight:600">Amount</th><th style="padding:12px 14px;font-weight:600">Paid</th><th style="padding:12px 14px;font-weight:600">Status</th><th style="padding:12px 14px;font-weight:600">Paid on</th></tr></thead><tbody>'.$rows.'</tbody></table></div>');
                }),
            ]),

            Section::make('Payment history')->columnSpanFull()->collapsible()->collapsed()->schema([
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

            Section::make('Agreements')->description('Agreements linked to this rental, including signed copies and renewals.')
                ->columnSpanFull()->schema([
                RepeatableEntry::make('agreements')->hiddenLabel()->table([
                    TableColumn::make('Reference'), TableColumn::make('Status'), TableColumn::make('Period'),
                ])->schema([
                    TextEntry::make('reference')->url(fn ($record) => route('agreements.print', $record), true)->color('primary'),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('start_date')->formatStateUsing(fn ($state, $record) => $record->start_date->format('d M Y').' – '.$record->end_date->format('d M Y')),
                ]),
            ]),

            Section::make('Uploaded agreement documents')->description('Files attached to agreements for this rental. Select a file to open or download it.')
                ->columnSpanFull()->schema([
                    Html::make(function (Rental $r) {
                        $files = $r->agreements()->with('attachments')->get()
                            ->flatMap(fn ($agreement) => $agreement->attachments->where('collection', 'agreement')->map(fn (Attachment $file) => [$agreement, $file]));

                        if ($files->isEmpty()) {
                            return new HtmlString('<div style="border:1px dashed #52525b;border-radius:12px;padding:18px;color:#a1a1aa;font-size:14px">No agreement files have been uploaded.</div>');
                        }

                        $items = $files->map(function (array $item) {
                            [$agreement, $file] = $item;
                            $name = trim((string) ($file->title ?: $file->original_name));
                            if (preg_match('/^[A-Za-z0-9]{24,}\.[A-Za-z0-9]{2,8}$/', $name)) $name = 'Signed agreement document';
                            $size = $file->size > 0 ? number_format($file->size / 1024, 0).' KB' : null;
                            $details = array_filter([$agreement->reference, strtoupper(pathinfo($name, PATHINFO_EXTENSION)), $size]);

                            return '<div style="display:flex;align-items:center;justify-content:space-between;gap:18px;border:1px solid #3f3f46;border-radius:12px;background:#202023;padding:16px">'
                                .'<div style="display:flex;align-items:center;gap:13px;min-width:0">'
                                .'<span aria-hidden="true" style="display:flex;align-items:center;justify-content:center;flex:0 0 42px;width:42px;height:42px;border:1px solid #285b55;border-radius:11px;background:#17312f;color:#5eead4;font-size:20px">↗</span>'
                                .'<span style="display:block;min-width:0"><strong style="display:block;overflow-wrap:anywhere;color:#f4f4f5;font-size:14px">'.e($name).'</strong>'
                                .'<span style="display:block;margin-top:5px;color:#a1a1aa;font-size:12px">'.e(implode(' · ', $details)).'</span></span></div>'
                                .'<a href="'.e($file->url()).'" target="_blank" rel="noopener" style="display:inline-flex;flex:0 0 auto;align-items:center;gap:7px;border:1px solid #0f766e;border-radius:9px;background:#0f766e;padding:9px 13px;color:#fff;font-size:13px;font-weight:600;text-decoration:none">Open document <span aria-hidden="true">↗</span></a>'
                                .'</div>';
                        })->implode('');

                        return new HtmlString('<div style="display:grid;gap:10px">'.$items.'</div>');
                    })->columnSpanFull(),
                ]),

            Section::make('Renewals & mid-term requests')->columnSpanFull()->collapsible()->schema([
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
