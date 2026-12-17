<?php

namespace App\Filament\Resources\PropertySubmissions;

use App\Enums\Furnishing;
use App\Enums\PropertyType;
use App\Enums\RequestStatus;
use App\Enums\VerificationStatus;
use App\Filament\Resources\PropertySubmissions\Pages\CreatePropertySubmission;
use App\Filament\Resources\PropertySubmissions\Pages\ListPropertySubmissions;
use App\Filament\Resources\PropertySubmissions\Pages\ViewPropertySubmission;
use App\Filament\Support\ApprovalActions;
use App\Filament\Support\Viewer;
use App\Models\PropertySubmission;
use App\Models\User;
use App\Services\SettingsService;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Tenants propose a property; the named landlord approves (property is added) or declines (with a message). */
class PropertySubmissionResource extends Resource
{
    protected static ?string $model = PropertySubmission::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;
    protected static string|\UnitEnum|null $navigationGroup = 'Properties';
    protected static ?string $modelLabel = 'property submission';
    protected static ?string $navigationLabel = 'Tenant-suggested properties';
    protected static ?int $navigationSort = 5;

    public static function getNavigationLabel(): string { return Viewer::is('tenant') ? 'Add a property' : 'Property submissions'; }

    public static function canCreate(): bool { return Viewer::is('tenant'); }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getNavigationBadge(): ?string
    {
        $u = auth()->user();
        if (! $u || ! $u->isLandlord()) return null;
        $n = PropertySubmission::where('landlord_id', $u->id)->where('status', 'submitted')->count();
        return $n ? (string) $n : null;
    }

    public static function getEloquentQuery(): Builder
    {
        $u = auth()->user();
        $q = parent::getEloquentQuery();
        return match (true) {
            ! $u => $q->whereRaw('1 = 0'),
            $u->isTenant() => $q->where('tenant_id', $u->id),
            $u->isLandlord() => $q->where('landlord_id', $u->id),
            default => $q,
        };
    }

    public static function form(Schema $schema): Schema
    {
        $cur = app(SettingsService::class)->currency();
        return $schema->components([
            Section::make('Landlord / owner')->description('A registered landlord gets an approval request by e-mail/SMS; otherwise the owner is invited by email. The property is added only if approved.')->columns(['default' => 1, 'md' => 2])->schema([
                Select::make('landlord_id')->label('Landlord (owner) — registered account')->searchable()->preload()->live()
                    ->options(fn () => User::role('landlord')->where('status', 'active')->whereHas('landlordDetail', fn ($d) => $d->where('verification_status', VerificationStatus::Verified->value))->pluck('name', 'id'))
                    ->helperText('Optional. Pick the owner if they already have an account here.'),
                TextInput::make('landlord_name')->label('Landlord (owner) name')->maxLength(160)->requiredWithout('landlord_id')
                    ->helperText('Type the owner\'s name if they are not in the list.'),
                TextInput::make('landlord_contact')->label('Landlord email')->email()->maxLength(190)->requiredWithout('landlord_id')
                    ->helperText('If the owner is not registered, we email them an invitation to register and accept or decline your property.'),
                Select::make('relationship')->label('Your relationship to the property')->required()
                    ->options(['tenant' => 'I am a tenant there', 'agent' => 'I manage it for the owner', 'family' => 'Family member of the owner', 'other' => 'Other']),
            ]),
            Section::make('Property')->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('name')->label('Property name')->required()->maxLength(160),
                Select::make('type')->label('Property type')->required()->options(PropertyType::options()),
                Textarea::make('description')->rows(3)->maxLength(2000)->columnSpanFull(),
                TextInput::make('address_line')->label('Address')->required()->maxLength(255)->columnSpanFull(),
                TextInput::make('area')->label('Area / community')->maxLength(120),
                TextInput::make('city')->required()->maxLength(80),
                TextInput::make('emirate')->maxLength(80),
                TextInput::make('postal_code')->maxLength(20),
                TextInput::make('title_deed_number')->label('Title deed number')->required()->maxLength(80)->helperText('Used for ownership verification.'),
            ]),
            Section::make('Unit to list')->columns(['default' => 1, 'md' => 3])->schema([
                TextInput::make('unit_number')->label('Unit number')->required()->maxLength(30),
                TextInput::make('bedrooms')->numeric()->minValue(0)->maxValue(20)->default(1)->required(),
                TextInput::make('bathrooms')->numeric()->minValue(1)->maxValue(20)->default(1)->required(),
                TextInput::make('area_sqm')->label('Area (m²)')->numeric()->minValue(1)->step('0.01'),
                Select::make('furnishing')->options(Furnishing::options())->default('unfurnished')->required(),
                TextInput::make('annual_rent')->label('Annual rent')->prefix($cur)->numeric()->minValue(1)->step('0.01')->required(),
                TextInput::make('security_deposit')->label('Security deposit')->prefix($cur)->numeric()->minValue(0)->step('0.01')->default(0)->required(),
            ]),
            Section::make('Message to the landlord')->schema([
                Textarea::make('message')->rows(3)->maxLength(2000)->placeholder('Optional note for the landlord'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            TextColumn::make('id')->label('#')->sortable(),
            TextColumn::make('name')->label('Property')->searchable()->wrap(),
            TextColumn::make('tenant.name')->label('Submitted by')->visible(fn () => ! Viewer::is('tenant')),
            TextColumn::make('landlord.name')->label('Landlord')->placeholder('—')->formatStateUsing(fn ($state, $record) => $state ?: $record->landlord_name.' (unregistered)')->visible(fn () => ! Viewer::is('landlord')),
            TextColumn::make('city'),
            TextColumn::make('status')->badge()->sortable(),
            TextColumn::make('decision_notes')->label("Landlord's message")->limit(40)->placeholder('—'),
            TextColumn::make('created_at')->label('Submitted')->dateTime('d M Y')->sortable(),
        ])->filters([SelectFilter::make('status')->options(RequestStatus::options())])
          ->recordActions([ViewAction::make(), ApprovalActions::review(), ApprovalActions::intervene()])
          ->emptyStateHeading('No property submissions');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPropertySubmissions::route('/'),
            'create' => CreatePropertySubmission::route('/create'),
            'view' => ViewPropertySubmission::route('/{record}'),
        ];
    }
}
