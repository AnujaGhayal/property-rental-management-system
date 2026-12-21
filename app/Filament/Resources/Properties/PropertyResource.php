<?php

namespace App\Filament\Resources\Properties;

use App\Enums\PropertyStatus;
use App\Enums\PropertyType;
use App\Enums\Role;
use App\Filament\RelationManagers\AuditHistoryRelationManager;
use App\Filament\Resources\Properties\Pages\CreateProperty;
use App\Filament\Resources\Properties\Pages\EditProperty;
use App\Filament\Resources\Properties\Pages\ListProperties;
use App\Filament\Resources\Properties\Pages\ViewProperty;
use App\Filament\Resources\Properties\RelationManagers\OwnershipsRelationManager;
use App\Filament\Resources\Properties\RelationManagers\UnitsRelationManager;
use App\Filament\Support\ToolsKit;
use App\Models\Property;
use App\Models\Attachment;
use App\Models\User;
use App\Services\VerificationService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class PropertyResource extends Resource
{
    protected static ?string $model = Property::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Properties';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public const EMIRATES = ['Abu Dhabi', 'Dubai', 'Sharjah', 'Ajman', 'Umm Al Quwain', 'Ras Al Khaimah', 'Fujairah'];

    public static function getEloquentQuery(): Builder
    {
        $q = parent::getEloquentQuery()->with('owner')->withCount('units');
        $u = auth()->user();
        if ($u?->isLandlord()) return $q->where('owner_id', $u->id);

        return ToolsKit::can('properties.manage') ? $q : $q->whereRaw('1 = 0');
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof Property && (bool) auth()->user()?->can('update', $record);
    }

    public static function landlordOptions(): array
    {
        return User::role(Role::Landlord->value)->where('status', 'active')->orderBy('name')->get()->mapWithKeys(fn (User $u) => [$u->id => $u->name.' ('.($u->email ?? $u->phone).')'])->all();
    }

    public static function form(Schema $schema): Schema
    {
        $staff = fn () => (bool) auth()->user()?->isStaff();

        return $schema->components([
            Section::make('Property')->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('name')->required()->maxLength(160),
                Select::make('type')->options(PropertyType::residentialOptions())->required()->native(false),
                Select::make('owner_id')->label('Owner (landlord)')->options(fn () => static::landlordOptions())->searchable()->native(false)
                    ->required($staff)->visible($staff)->disabled(fn (?Property $record) => $record !== null)
                    ->helperText('The owner cannot be changed after the property is created.'),
                Placeholder::make('owner_name')->label('Owner')->visible(fn () => ! auth()->user()?->isStaff())->content(fn () => auth()->user()?->name.' (you)'),
                Placeholder::make('status_display')->label('Status')->visible(fn (?Property $record) => $record !== null)
                    ->content(fn (?Property $record) => $record?->status?->getLabel())
                    ->helperText('Changed only by submitting for verification and by the verification decision.'),
                Textarea::make('description')->rows(4)->maxLength(5000)->columnSpanFull(),
                TagsInput::make('amenities')->suggestions(['Parking', 'Gym', 'Swimming pool', 'Security', 'Children\'s play area', 'Garden', 'BBQ area'])
                    ->helperText('Press Enter after each amenity.')->columnSpanFull(),
            ]),
            Section::make('Address')->columns(['default' => 1, 'md' => 3])->schema([
                TextInput::make('address_line')->label('Address line')->required()->maxLength(255)->columnSpanFull(),
                TextInput::make('area')->label('Area / community')->maxLength(120),
                TextInput::make('city')->required()->maxLength(80),
                Select::make('emirate')->options(array_combine(static::EMIRATES, static::EMIRATES))->native(false),
                TextInput::make('country')->required()->default('United Arab Emirates')->maxLength(80),
                TextInput::make('postal_code')->label('Postal code')->maxLength(20),
                TextInput::make('year_built')->label('Year built')->numeric()->integer()->minValue(1900)->maxValue((int) date('Y') + 5),
                TextInput::make('latitude')->numeric()->minValue(-90)->maxValue(90)->step(0.0000001),
                TextInput::make('longitude')->numeric()->minValue(-180)->maxValue(180)->step(0.0000001),
            ]),
            Section::make('Ownership document')->description(fn () => auth()->user()?->isStaff()
                ? 'Upload the title deed to keep it on file. Properties created by staff are approved immediately.'
                : 'Upload the title deed for administrator review. The property will be listed after approval.')
                ->visible(fn (?Property $record) => $record === null)
                ->schema([
                    FileUpload::make('title_deed_document')->label('Title deed')->required()
                        ->disk(Attachment::DISK)->visibility('private')->directory('title-deeds')
                        ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])->maxSize(10240)
                        ->helperText(fn () => auth()->user()?->isStaff()
                            ? 'PDF, JPG, PNG, or WebP, up to 10 MB. Stored privately with the property.'
                            : 'PDF, JPG, PNG, or WebP, up to 10 MB. Stored privately and sent for administrator review.'),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Property')->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('name'),
                TextEntry::make('type')->badge(),
                TextEntry::make('status')->badge(),
                TextEntry::make('owner.name')->label('Owner')->visible(fn () => auth()->user()?->isStaff()),
                TextEntry::make('address_line')->label('Address'),
                TextEntry::make('area')->placeholder('—'),
                TextEntry::make('city'),
                TextEntry::make('emirate')->placeholder('—'),
                TextEntry::make('country'),
                TextEntry::make('postal_code')->placeholder('—'),
                TextEntry::make('year_built')->placeholder('—'),
                TextEntry::make('latitude')->placeholder('—'),
                TextEntry::make('longitude')->placeholder('—'),
                TextEntry::make('amenities')->badge()->placeholder('—')->columnSpanFull(),
                TextEntry::make('description')->placeholder('—')->columnSpanFull(),
                TextEntry::make('verification_notes')->label('Latest verification note')->placeholder('—')->columnSpanFull(),
                TextEntry::make('verified_at')->label('Verified at')->dateTime('d M Y H:i')->placeholder('—'),
                TextEntry::make('verifier.name')->label('Verified by')->placeholder('—'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('type')->badge()->sortable(),
                TextColumn::make('city')->searchable()->sortable(),
                TextColumn::make('owner.name')->label('Owner')->searchable()->visible(fn () => auth()->user()?->isStaff()),
                TextColumn::make('units_count')->label('Units')->sortable(),
                TextColumn::make('status')->badge()->sortable(),
                TextColumn::make('updated_at')->label('Updated')->since()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(PropertyStatus::options()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()->visible(fn (Property $record) => static::canEdit($record)),
            ]);
    }

    /** Landlord: submit a draft / rejected / info-requested property for verification. */
    public static function submitAction(): Action
    {
        return Action::make('submitForVerification')->label('Submit for verification')->icon('heroicon-o-paper-airplane')->color('primary')
            ->visible(fn (Property $record) => ($u = auth()->user()) && $u->isLandlord() && $record->owner_id === $u->id
                && in_array($record->status, [PropertyStatus::Draft, PropertyStatus::Rejected, PropertyStatus::InfoRequested], true))
            ->requiresConfirmation()
            ->modalHeading('Submit for verification?')
            ->modalDescription('Our team will review the property and its ownership (title deed) details. You will be notified of the decision.')
            ->action(function (Property $record) {
                $u = auth()->user();
                abort_unless($u && $u->isLandlord() && $record->owner_id === $u->id, 403);
                try {
                    app(VerificationService::class)->submitProperty($record, $u);
                    Notification::make()->success()->title('Submitted for verification')->send();
                } catch (ValidationException $e) {
                    ToolsKit::notifyInvalid($e, 'Cannot submit yet');
                }
            });
    }

    public static function getRelations(): array
    {
        return [
            UnitsRelationManager::class,
            OwnershipsRelationManager::class,
            AuditHistoryRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProperties::route('/'),
            'create' => CreateProperty::route('/create'),
            'view' => ViewProperty::route('/{record}'),
            'edit' => EditProperty::route('/{record}/edit'),
        ];
    }
}
