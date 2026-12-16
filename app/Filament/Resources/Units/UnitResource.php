<?php

namespace App\Filament\Resources\Units;

use App\Enums\Furnishing;
use App\Enums\UnitStatus;
use App\Filament\RelationManagers\AttachmentsRelationManager;
use App\Filament\RelationManagers\AuditHistoryRelationManager;
use App\Filament\Resources\Units\Pages\CreateUnit;
use App\Filament\Resources\Units\Pages\EditUnit;
use App\Filament\Resources\Units\Pages\ListUnits;
use App\Filament\Support\PropertyScope;
use App\Filament\Support\ToolsKit;
use App\Models\Building;
use App\Models\Unit;
use App\Services\SettingsService;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UnitResource extends Resource
{
    protected static ?string $model = Unit::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Properties';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-home-modern';

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'unit_number';

    public static function getEloquentQuery(): Builder
    {
        $q = parent::getEloquentQuery()->with(['property', 'building']);
        $u = auth()->user();
        if ($u?->isLandlord()) return $q->whereHas('property', fn ($p) => $p->where('owner_id', $u->id));

        return ToolsKit::can('units.manage') ? $q : $q->whereRaw('1 = 0');
    }

    /** Statuses a user can pick. Reserved / occupied are driven by the rental workflow, never set by hand. */
    public static function statusOptions(?Unit $record): array
    {
        if ($record && in_array($record->status, [UnitStatus::Reserved, UnitStatus::Occupied], true)) {
            return [$record->status->value => $record->status->getLabel()];
        }

        return [UnitStatus::Available->value => UnitStatus::Available->getLabel(), UnitStatus::Unavailable->value => UnitStatus::Unavailable->getLabel()];
    }

    public static function form(Schema $schema): Schema
    {
        $cur = app(SettingsService::class)->currency();

        return $schema->components([
            Section::make('Location')->columns(['default' => 1, 'md' => 3])->schema([
                Select::make('property_id')->label('Property')->required()->searchable()->native(false)->live()
                    ->options(fn () => PropertyScope::properties(auth()->user(), 'units.manage')->orderBy('name')->pluck('name', 'id')->all())
                    ->afterStateUpdated(fn (Set $set) => $set('building_id', null)),
                Select::make('building_id')->label('Building')->searchable()->native(false)->live()->placeholder('No building (standalone)')
                    ->options(fn (Get $get) => $get('property_id') ? Building::where('property_id', $get('property_id'))->orderBy('name')->pluck('name', 'id')->all() : [])
                    ->helperText('Only buildings of the chosen property are listed.'),
                TextInput::make('unit_number')->label('Unit number')->required()->maxLength(30)
                    ->rules([fn (?Unit $record, Get $get) => function (string $a, $v, \Closure $fail) use ($record, $get) {
                        $dup = Unit::withTrashed()->where('property_id', $get('property_id'))->where('unit_number', $v)
                            ->when($get('building_id'), fn ($q, $b) => $q->where('building_id', $b), fn ($q) => $q->whereNull('building_id'))
                            ->when($record, fn ($q) => $q->where('id', '!=', $record->id))->exists();
                        if ($dup) $fail('A unit numbered “'.$v.'” already exists in this '.($get('building_id') ? 'building' : 'property').'. Unit numbers must be unique.');
                    }]),
                TextInput::make('floor')->numeric()->integer()->minValue(-5)->maxValue(300),
            ]),
            Section::make('Specification')->columns(['default' => 1, 'md' => 3])->schema([
                TextInput::make('bedrooms')->numeric()->integer()->required()->minValue(0)->maxValue(20)->default(1)->helperText('0 = studio'),
                TextInput::make('bathrooms')->numeric()->integer()->required()->minValue(1)->maxValue(20)->default(1),
                TextInput::make('area_sqm')->label('Area (m²)')->numeric()->minValue(1)->maxValue(100000)->step(0.01),
                Select::make('furnishing')->options(Furnishing::options())->required()->default('unfurnished')->native(false),
                TagsInput::make('amenities')->suggestions(['Balcony', 'Built-in wardrobes', 'Central A/C', 'Covered parking', 'Kitchen appliances', 'Maid\'s room', 'Sea view', 'Study room'])->columnSpan(['md' => 2]),
                Textarea::make('description')->rows(3)->maxLength(3000)->columnSpanFull(),
            ]),
            Section::make('Pricing & availability')->columns(['default' => 1, 'md' => 3])->schema([
                TextInput::make('annual_rent')->label('Annual rent')->numeric()->required()->minValue(1)->step(0.01)->prefix($cur),
                TextInput::make('security_deposit')->label('Security deposit')->numeric()->required()->minValue(0)->step(0.01)->default(0)->prefix($cur)
                    ->rules([fn (Get $get) => function (string $a, $v, \Closure $fail) use ($get) {
                        if (is_numeric($v) && is_numeric($get('annual_rent')) && (float) $v > (float) $get('annual_rent')) $fail('The deposit cannot exceed the annual rent.');
                    }]),
                DatePicker::make('available_from')->label('Available from')->native(false)->displayFormat('d M Y'),
                Select::make('status')->options(fn (?Unit $record) => static::statusOptions($record))->default('available')->required()->native(false)
                    ->disabled(fn (?Unit $record) => $record && in_array($record->status, [UnitStatus::Reserved, UnitStatus::Occupied], true))
                    ->helperText('Reserved and occupied are set automatically by applications and rentals. You can toggle between available and unavailable.'),
            ]),
            Section::make('Photos')->schema([
                FileUpload::make('images')->label('Add photos')->image()->multiple()->maxFiles(12)
                    ->disk('private')->visibility('private')->directory('units')->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])->maxSize(10240)
                    ->helperText('JPG, PNG or WebP up to 10 MB each. Existing images are managed in the “Images & documents” tab.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('unit_number')->label('Unit')->searchable()->sortable(),
                TextColumn::make('property.name')->searchable()->sortable(),
                TextColumn::make('building.name')->placeholder('—'),
                TextColumn::make('bedrooms')->label('Beds')->sortable(),
                TextColumn::make('annual_rent')->label('Annual rent')->formatStateUsing(fn ($state) => ToolsKit::money($state))->sortable(),
                TextColumn::make('furnishing')->badge()->toggleable(),
                TextColumn::make('status')->badge()->sortable(),
                TextColumn::make('available_from')->date('d M Y')->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('property_id')->label('Property')->options(fn () => PropertyScope::properties(auth()->user(), 'units.manage')->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('status')->options(UnitStatus::options()),
                SelectFilter::make('furnishing')->options(Furnishing::options()),
                SelectFilter::make('bedrooms')->options(collect(range(0, 6))->mapWithKeys(fn ($n) => [$n => $n === 0 ? 'Studio' : "$n bedroom".($n > 1 ? 's' : '')])->all()),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getRelations(): array
    {
        return [AttachmentsRelationManager::class, AuditHistoryRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUnits::route('/'),
            'create' => CreateUnit::route('/create'),
            'edit' => EditUnit::route('/{record}/edit'),
        ];
    }
}
