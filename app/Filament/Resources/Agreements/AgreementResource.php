<?php

namespace App\Filament\Resources\Agreements;

use App\Enums\AgreementStatus;
use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Enums\RentalType;
use App\Filament\Resources\Agreements\Pages\ListAgreements;
use App\Filament\Resources\Agreements\Pages\ViewAgreement;
use App\Filament\Support\Links;
use App\Filament\Support\Service;
use App\Filament\Support\Ui;
use App\Filament\Support\Viewer;
use App\Models\Agreement;
use App\Models\Rental;
use App\Services\AgreementService;
use App\Services\AttachmentService;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/** Read-only: agreements are generated and signed only through the services (never edited or deleted here). */
class AgreementResource extends Resource
{
    protected static ?string $model = Agreement::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;
    protected static string|\UnitEnum|null $navigationGroup = 'Rentals';
    protected static ?string $navigationLabel = 'Agreements';
    protected static ?int $navigationSort = 5;

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getNavigationBadge(): ?string
    {
        $n = static::getEloquentQuery()->where('status', AgreementStatus::PendingSignatures->value)->count();
        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeTooltip(): ?string { return 'Agreements awaiting signature'; }

    public static function getEloquentQuery(): Builder
    {
        $u = auth()->user();
        $q = parent::getEloquentQuery();
        if (! $u) return $q->whereRaw('1 = 0');
        if ($u->isTenant() || $u->isLandlord()) return $q->whereHas('rental', fn ($r) => $r->visibleTo($u));
        return Viewer::can('agreements.manage') ? $q : $q->whereRaw('1 = 0');
    }

    private static function signature(Agreement $a, string $party): string
    {
        $at = $a->{$party.'_signed_at'};
        if ($at) return 'Signed by '.($a->{$party.'_signature_name'} ?: 'party').' on '.$at->format('d M Y H:i');
        if ($a->kind === 'original' && $a->rental?->type === RentalType::Midterm && $a->isLocked()) return 'Signed offline before this system (registered record)';
        return 'Not signed yet';
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Agreement')->columnSpanFull()->columns(['default' => 1, 'md' => 4])->schema([
                TextEntry::make('title')->columnSpanFull(),
                TextEntry::make('reference')->copyable(),
                TextEntry::make('status')->badge(),
                TextEntry::make('start_date')->label('Term start')->date('d M Y'),
                TextEntry::make('end_date')->label('Term end')->date('d M Y'),
                TextEntry::make('rental.unit.full_label')->label('Unit'),
                TextEntry::make('rental.tenant.name')->label('Tenant'),
                TextEntry::make('rental.landlord.name')->label('Landlord'),
                TextEntry::make('rental.annual_rent')->label('Annual rent')->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('rental.security_deposit')->label('Security deposit')->formatStateUsing(fn ($state) => Money::format($state)),
                Html::make(fn (Agreement $a) => Ui::kv(array_filter([
                    'Earlier agreement' => $a->parent ? Links::anchor(Links::agreementUrl($a->parent), $a->parent->reference) : null,
                    'Related agreements' => $a->children->isNotEmpty() ? new HtmlString($a->children->map(fn ($c) => Links::anchor(Links::agreementUrl($c), $c->reference))->implode(', ')) : null,
                ])))->columnSpanFull(),
            ]),
            Section::make('Signatures')->columnSpanFull()->schema([
                Html::make(function (Agreement $a) {
                    $card = function (string $party, string $label) use ($a): string {
                        $detail = static::signature($a, $party);
                        $signed = $detail !== 'Not signed yet';
                        $name = $a->{$party.'_signature_name'} ?: ($signed ? 'Recorded signature' : 'Awaiting signature');
                        $tone = $signed ? '#86efac' : '#fcd34d';
                        $background = $signed ? '#052e16' : '#422006';

                        return '<div style="border:1px solid #30323a;border-radius:12px;background:#1b1c20;padding:15px">'
                            .'<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:12px">'
                            .'<strong style="color:#f4f4f5;font-size:14px">'.e($label).'</strong>'
                            .'<span style="border-radius:999px;background:'.$background.';padding:4px 9px;color:'.$tone.';font-size:11px;font-weight:650">'.($signed ? 'Signed' : 'Pending').'</span>'
                            .'</div><div style="color:#e4e4e7;font-size:14px;font-weight:600">'.e($name).'</div>'
                            .'<div style="margin-top:5px;color:#a1a1aa;font-size:12px;line-height:1.5">'.e($detail).'</div></div>';
                    };

                    return new HtmlString(
                        '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:12px">'
                        .$card('tenant', 'Tenant').$card('landlord', 'Landlord')
                        .'<p style="grid-column:1/-1;margin:0;border-left:3px solid #0f766e;border-radius:5px;background:#202126;padding:11px 13px;color:#a1a1aa;font-size:12px;line-height:1.55">Each party confirms through the secure approval page using a one-time code and their full name. This records acknowledgement in PRMS; it is not a certified electronic signature.</p>'
                        .'</div>'
                    );
                }),
            ]),
            Section::make('Agreement document')
                ->columnSpanFull()
                ->description('Review the generated agreement below. Use Print to print it or save a PDF copy.')
                ->schema([
                    Html::make(function (Agreement $a) {
                        $url = e(route('agreements.print', $a));
                        $title = e($a->title);

                        return new HtmlString(
                            '<div style="overflow:hidden;border:1px solid #3f3f46;border-radius:14px;background:#202126">'
                            .'<div style="display:flex;align-items:center;justify-content:space-between;gap:16px;border-bottom:1px solid #3f3f46;padding:14px 16px">'
                            .'<div style="display:flex;align-items:center;gap:11px;min-width:0">'
                            .'<span style="display:flex;align-items:center;justify-content:center;width:38px;height:38px;flex:0 0 38px;border:1px solid #285b55;border-radius:10px;background:#20312f;color:#5eead4">'
                            .'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="width:20px;height:20px"><path stroke-linecap="round" stroke-linejoin="round" d="M8 3.75h5.5L19 9.25v10A1.75 1.75 0 0 1 17.25 21h-9.5A1.75 1.75 0 0 1 6 19.25v-13.75A1.75 1.75 0 0 1 7.75 3.75Z"/><path stroke-linecap="round" stroke-linejoin="round" d="M13 4v5h5M9 13h6M9 16h6"/></svg>'
                            .'</span><span style="display:grid;gap:3px;min-width:0"><strong style="overflow:hidden;color:#f4f4f5;font-size:14px;text-overflow:ellipsis;white-space:nowrap">'.$title.'</strong><small style="color:#a1a1aa;font-size:12px">Print-ready agreement document</small></span>'
                            .'</div><a href="'.$url.'" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;gap:7px;flex:0 0 auto;border:1px solid #0f766e;border-radius:9px;background:#0f766e;padding:9px 12px;color:#fff;font-size:12px;font-weight:650;text-decoration:none">Open printable document <span aria-hidden="true">↗</span></a>'
                            .'</div><iframe src="'.$url.'" title="Agreement document: '.$title.'" loading="lazy" referrerpolicy="no-referrer" sandbox="allow-same-origin" onload="this.style.height = Math.max(680, this.contentDocument.documentElement.scrollHeight + 24) + String.fromCharCode(112,120)" style="display:block;width:100%;height:78vh;min-height:680px;border:0;background:#fff"></iframe></div>'
                        );
                    })->columnSpanFull(),
                ]),
            Section::make('Attachments')->visible(false)->schema([Html::make(fn (Agreement $a) => Ui::attachments($a))]),
            Section::make('Amendments')->visible(false)->schema([
                Html::make(function (Agreement $a) {
                    $rows = $a->amendments()->with('amendedAgreement')->latest('id')->get();
                    if ($rows->isEmpty()) return new HtmlString('<span class="text-sm text-gray-500">No amendments.</span>');
                    return Ui::timeline($rows->map(fn ($m) => [$m->effective_date->format('d M Y'), ucfirst(str_replace('_', ' ', is_object($m->type) ? $m->type->value : $m->type)), $m->summary])->all());
                }),
            ]),
        ]);
    }

    public static function signAction(): Action
    {
        return Action::make('sign')->label('Sign')->icon('heroicon-o-pencil-square')->color('primary')
            ->visible(fn (Agreement $a) => (bool) static::signingApproval($a))
            ->tooltip('You will confirm with a one-time code on the secure approval page, then type your full name.')
            ->url(fn (Agreement $a) => ($ap = static::signingApproval($a)) ? route('approvals.show', $ap) : null);
    }

    public static function signingApproval(Agreement $a)
    {
        return $a->approvals()->where('type', ApprovalType::AgreementSigning->value)->where('approver_id', auth()->id())
            ->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())->latest('id')->first();
    }

    public static function uploadAction(): Action
    {
        return Action::make('upload')->label('Upload document')->icon('heroicon-o-arrow-up-tray')->color('gray')
            ->visible(fn () => Viewer::can('agreements.manage'))
            ->modalHeading('Upload an agreement document')->modalDescription('Stored privately; only the parties and authorised staff can open it.')
            ->schema([
                TextInput::make('title')->label('Document title')->maxLength(160),
                FileUpload::make('files')->label('File')->multiple()->required()->maxFiles(5)->disk('private')->visibility('private')->directory('agreement/'.date('Y/m'))
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])->maxSize(10240),
            ])
            ->action(function (Agreement $a, array $data) {
                $items = app(AttachmentService::class)->attachStored($a, $data['files'], 'agreement', auth()->user());
                if (! empty($data['title'])) foreach ($items as $i) $i->update(['title' => $data['title']]);
                if ($a->rental?->agreement_document_missing) $a->rental->update(['agreement_document_missing' => false]);
                Notification::make()->success()->title('Document uploaded')->send();
            });
    }

    public static function requestSignaturesAction(): Action
    {
        return Action::make('request_signatures')->label('Request signatures')->icon('heroicon-o-envelope')->color('warning')
            ->visible(fn (Agreement $a) => $a->status === AgreementStatus::PendingSignatures
                && (Viewer::can('agreements.manage') || (Viewer::is('landlord') && $a->rental?->landlord_id === auth()->id()))
                && ! $a->approvals()->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())->exists())
            ->requiresConfirmation()->modalDescription('Each party who has not signed receives a secure link and a one-time code step.')
            ->action(fn (Agreement $a) => Service::run(fn () => app(AgreementService::class)->requestSignatures($a, auth()->user()), 'Signature requests sent'));
    }

    public static function actions(): array
    {
        return [
            static::signAction(), static::requestSignaturesAction(),
            Action::make('print')->label('Print')->icon('heroicon-o-printer')->color('gray')->url(fn (Agreement $a) => route('agreements.print', $a), true),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['rental.unit.property', 'rental.tenant', 'rental.landlord']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('reference')->searchable()->sortable(),
                TextColumn::make('title')->limit(45)->wrap()->searchable(),
                TextColumn::make('status')->badge()->sortable()
                    ->state(fn (Agreement $record) => \App\Filament\Support\StatusFilters::agreementLabel($record->status))
                    ->color(fn (Agreement $record) => $record->status->getColor()),
                TextColumn::make('rental.tenant.name')->label('Tenant'),
                TextColumn::make('rental.landlord.name')->label('Landlord')->visible(fn () => ! Viewer::is('landlord')),
                TextColumn::make('signatures')->label('Signed')->state(fn (Agreement $a) => ($a->tenant_signed_at ? 'Tenant ✓' : 'Tenant —').' · '.($a->landlord_signed_at ? 'Landlord ✓' : 'Landlord —')),
                TextColumn::make('end_date')->label('Ends')->date('d M Y')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(fn () => \App\Filament\Support\StatusFilters::agreementOptions(static::getEloquentQuery()))
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? \App\Filament\Support\StatusFilters::filterAgreement($query, $data['value'])
                        : $query),
            ])
            ->recordActions([ViewAction::make(), static::signAction()])
            ->emptyStateHeading('No agreements yet');
    }

    public static function getPages(): array
    {
        return ['index' => ListAgreements::route('/'), 'view' => ViewAgreement::route('/{record}')];
    }
}
