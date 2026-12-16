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
            Section::make('Agreement')->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('title')->columnSpanFull(),
                TextEntry::make('reference')->copyable(),
                TextEntry::make('version')->prefix('v'),
                TextEntry::make('kind')->badge()->formatStateUsing(fn ($state) => ucfirst($state)),
                TextEntry::make('status')->badge(),
                TextEntry::make('start_date')->label('Term start')->date('d M Y'),
                TextEntry::make('end_date')->label('Term end')->date('d M Y'),
                TextEntry::make('rental.unit.full_label')->label('Unit'),
                TextEntry::make('rental.tenant.name')->label('Tenant'),
                TextEntry::make('rental.landlord.name')->label('Landlord'),
                TextEntry::make('rental.annual_rent')->label('Annual rent')->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('rental.security_deposit')->label('Security deposit')->formatStateUsing(fn ($state) => Money::format($state)),
                Html::make(fn (Agreement $a) => Ui::kv(array_filter([
                    'Previous version / agreement' => $a->parent ? Links::anchor(Links::agreementUrl($a->parent), $a->parent->reference.' v'.$a->parent->version) : null,
                    'Newer versions' => $a->children->isNotEmpty() ? new HtmlString($a->children->map(fn ($c) => Links::anchor(Links::agreementUrl($c), $c->reference.' ('.$c->kind.')'))->implode(', ')) : null,
                ])))->columnSpanFull(),
            ]),
            Section::make('Signatures')->schema([
                Html::make(fn (Agreement $a) => Ui::kv(['Tenant' => static::signature($a, 'tenant'), 'Landlord' => static::signature($a, 'landlord'), 'Content hash (SHA-256)' => $a->content_hash ?: 'Set when the first party signs'])),
                Html::make(Ui::note('Signing is recorded from the secure approval page: you confirm with a one-time code sent to your verified e-mail or phone and type your full name. This is a recorded acknowledgement inside this system, not a certified electronic signature. Once one party signs, the document is locked.')),
            ]),
            Section::make('Document')->schema([
                Html::make(fn (Agreement $a) => new HtmlString('<iframe sandbox title="Agreement preview" class="w-full rounded-lg border bg-white" style="height:28rem" srcdoc="'.e('<body style="font-family:sans-serif;font-size:14px;padding:12px">'.$a->body.'</body>').'"></iframe>')),
                Html::make(fn (Agreement $a) => new HtmlString('<a class="text-primary-600 underline" target="_blank" rel="noopener" href="'.e(route('agreements.print', $a)).'">Open printable version</a>')),
            ]),
            Section::make('Attachments')->schema([Html::make(fn (Agreement $a) => Ui::attachments($a))]),
            Section::make('Amendments')->schema([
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
            static::signAction(), static::requestSignaturesAction(), static::uploadAction(),
            Action::make('print')->label('Print')->icon('heroicon-o-printer')->color('gray')->url(fn (Agreement $a) => route('agreements.print', $a), true),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['rental.unit.property', 'rental.unit.building', 'rental.tenant', 'rental.landlord']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('reference')->searchable()->sortable(),
                TextColumn::make('title')->limit(45)->wrap()->searchable(),
                TextColumn::make('kind')->badge()->formatStateUsing(fn ($state) => ucfirst($state)),
                TextColumn::make('version')->prefix('v'),
                TextColumn::make('status')->badge()->sortable(),
                TextColumn::make('rental.tenant.name')->label('Tenant'),
                TextColumn::make('rental.landlord.name')->label('Landlord')->visible(fn () => ! Viewer::is('landlord')),
                TextColumn::make('signatures')->label('Signed')->state(fn (Agreement $a) => ($a->tenant_signed_at ? 'Tenant ✓' : 'Tenant —').' · '.($a->landlord_signed_at ? 'Landlord ✓' : 'Landlord —')),
                TextColumn::make('end_date')->label('Ends')->date('d M Y')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(AgreementStatus::options()),
                SelectFilter::make('kind')->options(['original' => 'Original', 'renewal' => 'Renewal', 'amendment' => 'Amendment']),
            ])
            ->recordActions([ViewAction::make(), static::signAction()])
            ->emptyStateHeading('No agreements yet');
    }

    public static function getPages(): array
    {
        return ['index' => ListAgreements::route('/'), 'view' => ViewAgreement::route('/{record}')];
    }
}
