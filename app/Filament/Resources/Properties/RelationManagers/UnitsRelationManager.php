<?php

namespace App\Filament\Resources\Properties\RelationManagers;

use App\Filament\Resources\Units\UnitResource;
use App\Filament\Support\ToolsKit;
use App\Models\Unit;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/** Lists the property's units; creating and editing happens in the full unit form. */
class UnitsRelationManager extends RelationManager
{
    protected static string $relationship = 'units';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->check() && Gate::allows('view', $ownerRecord) && UnitResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('unit_number')
            ->columns([
                TextColumn::make('unit_number')->label('Unit')->searchable(),
                TextColumn::make('building.name')->placeholder('—'),
                TextColumn::make('bedrooms')->label('Beds'),
                TextColumn::make('annual_rent')->label('Annual rent')->formatStateUsing(fn ($state) => ToolsKit::money($state)),
                TextColumn::make('status')->badge(),
            ])
            ->headerActions([
                Action::make('addUnit')->label('Add unit')->icon('heroicon-o-plus')
                    ->visible(fn () => Gate::allows('update', $this->getOwnerRecord()) && Gate::allows('create', Unit::class))
                    ->url(fn () => UnitResource::getUrl('create').'?property='.$this->getOwnerRecord()->getKey()),
            ])
            ->recordActions([
                Action::make('edit')->label('Edit')->icon('heroicon-o-pencil-square')
                    ->visible(fn (Unit $record) => Gate::allows('update', $record))
                    ->url(fn (Unit $record) => UnitResource::getUrl('edit', ['record' => $record])),
            ]);
    }
}
