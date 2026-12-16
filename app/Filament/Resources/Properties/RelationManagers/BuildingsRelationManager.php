<?php

namespace App\Filament\Resources\Properties\RelationManagers;

use App\Filament\Resources\Buildings\BuildingResource;
use App\Models\Building;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class BuildingsRelationManager extends RelationManager
{
    protected static string $relationship = 'buildings';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->check() && Gate::allows('view', $ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return parent::isReadOnly() || ! Gate::allows('update', $this->getOwnerRecord());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(['default' => 1, 'md' => 2])->components(BuildingResource::fields(false));
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('code')->placeholder('—'),
                TextColumn::make('floors'),
                TextColumn::make('total_units')->label('Total units')->placeholder('—'),
                TextColumn::make('units_count')->counts('units')->label('Units added'),
                IconColumn::make('has_parking')->label('Parking')->boolean(),
                IconColumn::make('has_elevator')->label('Elevator')->boolean(),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([EditAction::make(), DeleteAction::make()->visible(fn (Building $record) => ! $record->units()->exists())]);
    }
}
