<?php

namespace App\Filament\Resources\Buildings;

use App\Filament\Resources\Buildings\Pages\CreateBuilding;
use App\Filament\Resources\Buildings\Pages\EditBuilding;
use App\Filament\Resources\Buildings\Pages\ListBuildings;
use App\Filament\Support\PropertyScope;
use App\Models\Building;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

class BuildingResource extends Resource
{
    protected static ?string $model = Building::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Properties';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'name';

    /** Building is now a legacy schema detail; the user-facing parent concept is Property. */
    public static function canViewAny(): bool { return false; }
    public static function canView(\Illuminate\Database\Eloquent\Model $record): bool { return false; }
    public static function canCreate(): bool { return false; }
    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool { return false; }
    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        $q = parent::getEloquentQuery()->with('property');
        $u = auth()->user();
        if ($u?->isLandlord()) return $q->whereHas('property', fn ($p) => $p->where('owner_id', $u->id));

        return \App\Filament\Support\ToolsKit::can('buildings.manage') ? $q : $q->whereRaw('1 = 0');
    }

    /** @param bool $withProperty false when the form lives inside a property's relation manager */
    public static function fields(bool $withProperty = true): array
    {

        return [
            ...($withProperty ? [Select::make('property_id')->label('Property')->required()->searchable()->native(false)->live()
                ->options(fn () => PropertyScope::properties(auth()->user(), 'buildings.manage')->orderBy('name')->pluck('name', 'id')->all())] : []),
            TextInput::make('name')->required()->maxLength(160)
                ->rules([fn (?Building $record, Get $get, $livewire) => function (string $a, $v, \Closure $fail) use ($record, $get, $livewire) {
                    $pid = $get('property_id') ?? ($livewire instanceof \Filament\Resources\RelationManagers\RelationManager ? $livewire->getOwnerRecord()->getKey() : null);
                    $exists = Building::withTrashed()->where('property_id', $pid)->where('name', $v)->when($record, fn ($q) => $q->where('id', '!=', $record->id))->exists();
                    if ($exists) $fail('This property already has a building with that name.');
                }]),
            TextInput::make('code')->label('Code')->maxLength(30)->placeholder('e.g. A'),
            TextInput::make('floors')->numeric()->integer()->required()->minValue(1)->maxValue(300)->default(1),
            TextInput::make('total_units')->label('Total units')->numeric()->integer()->minValue(0)->maxValue(10000),
            Toggle::make('has_parking')->label('Parking'),
            Toggle::make('has_elevator')->label('Elevator'),
            Textarea::make('description')->rows(3)->maxLength(3000)->columnSpanFull(),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(['default' => 1, 'md' => 2])->components(static::fields(true));
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('code')->placeholder('—'),
                TextColumn::make('property.name')->searchable()->sortable(),
                TextColumn::make('floors')->numeric(),
                TextColumn::make('units_count')->counts('units')->label('Units'),
                IconColumn::make('has_parking')->label('Parking')->boolean(),
                IconColumn::make('has_elevator')->label('Elevator')->boolean(),
            ])
            ->filters([
                SelectFilter::make('property_id')->label('Property')
                    ->options(fn () => PropertyScope::properties(auth()->user(), 'buildings.manage')->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBuildings::route('/'),
            'create' => CreateBuilding::route('/create'),
            'edit' => EditBuilding::route('/{record}/edit'),
        ];
    }
}
