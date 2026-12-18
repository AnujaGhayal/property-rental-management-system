<?php

namespace App\Filament\Resources\Units\Pages;

use App\Filament\Resources\Units\UnitResource;
use App\Enums\Furnishing;
use App\Filament\Support\PropertyScope;
use App\Filament\Support\ToolsKit;
use App\Models\Building;
use App\Services\SettingsService;
use App\Services\UnitBulkService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Validation\ValidationException;
use Filament\Resources\Pages\ListRecords;

class ListUnits extends ListRecords
{
    protected static string $resource = UnitResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('bulkCreate')->label('Bulk create units')->icon('heroicon-o-squares-plus')->color('gray')
                ->visible(fn () => UnitResource::canCreate())
                ->modalWidth('4xl')->modalHeading('Bulk create identical units')
                ->modalDescription('Describe one unit type once (e.g. 1-bedroom) and create all of them in one go. Run it again for the next type (e.g. 2-bedroom). Units can be edited individually afterwards.')
                ->schema(fn () => [
                    Section::make('Where')->columns(['default' => 1, 'md' => 2])->schema([
                        Select::make('property_id')->label('Property')->required()->searchable()->native(false)->live()
                            ->options(fn () => PropertyScope::properties(auth()->user(), 'units.manage')->orderBy('name')->pluck('name', 'id')->all())
                            ->afterStateUpdated(fn (Set $set) => $set('building_id', null))
                            ->createOptionForm([
                                TextInput::make('name')->required()->maxLength(160),
                                \Filament\Forms\Components\Select::make('type')->options(\App\Enums\PropertyType::residentialOptions())->required()->native(false),
                                \Filament\Forms\Components\Select::make('owner_id')->label('Owner (landlord)')->required()->searchable()->native(false)->options(fn () => \App\Filament\Resources\Properties\PropertyResource::landlordOptions()),
                                TextInput::make('address_line')->label('Address line')->required()->maxLength(255),
                                TextInput::make('city')->required()->maxLength(80),
                            ])->createOptionModalHeading('Add a property that is not listed')
                            ->createOptionAction(fn ($action) => $action->visible(fn () => ToolsKit::can('properties.manage')))
                            ->createOptionUsing(function (array $data) {
                                abort_unless(ToolsKit::can('properties.manage'), 403);
                                $owner = \App\Models\User::find($data['owner_id']);
                                if (! $owner || ! $owner->holdsRole(\App\Enums\Role::Landlord)) throw ValidationException::withMessages(['owner_id' => 'Select a landlord as the owner.']);
                                $p = \App\Models\Property::create($data + ['status' => \App\Enums\PropertyStatus::Draft->value, 'country' => 'United Arab Emirates']);
                                \App\Support\Audit::log('property.created', $p, null, ['name' => $p->name, 'via' => 'bulk unit creation']);

                                return $p->getKey();
                            })
                            ->helperText('Property not listed? Use the + to add it (landlords only see their own properties).'),
                        Select::make('building_id')->label('Building')->searchable()->native(false)->placeholder('No building (standalone)')
                            ->options(fn (Get $get) => $get('property_id') ? Building::where('property_id', $get('property_id'))->orderBy('name')->pluck('name', 'id')->all() : [])
                            ->createOptionForm([
                                TextInput::make('name')->required()->maxLength(160),
                                TextInput::make('floors')->numeric()->integer()->required()->minValue(1)->maxValue(300)->default(1),
                            ])->createOptionModalHeading('Add a building that is not listed')
                            ->createOptionAction(fn ($action) => $action->visible(fn () => ToolsKit::can('buildings.manage')))
                            ->createOptionUsing(function (array $data, Get $get) {
                                $property = PropertyScope::assertProperty($get('property_id') ? (int) $get('property_id') : null, 'buildings.manage', 'property_id');
                                if (Building::withTrashed()->where('property_id', $property->id)->where('name', $data['name'])->exists()) throw ValidationException::withMessages(['name' => 'This property already has a building with that name.']);

                                return Building::create($data + ['property_id' => $property->id])->getKey();
                            })
                            ->helperText(fn (Get $get) => $get('property_id') && ! Building::where('property_id', $get('property_id'))->exists() ? 'This property has no buildings yet — leave empty for standalone units, or use the + to add one.' : 'Leave empty if the units are not inside a building.'),
                    ]),
                    Section::make('Numbering')->description('Unit number = prefix + floor + position (2 digits). Floor 3, position 7 → 307.')->columns(['default' => 2, 'md' => 4])->schema([
                        TextInput::make('prefix')->maxLength(10)->placeholder('e.g. A-')->live(onBlur: true),
                        TextInput::make('floor_from')->label('First floor')->numeric()->integer()->required()->default(1)->minValue(0)->maxValue(300)->live(onBlur: true),
                        TextInput::make('floor_to')->label('Last floor')->numeric()->integer()->required()->default(10)->minValue(0)->maxValue(300)->live(onBlur: true),
                        TextInput::make('units_per_floor')->label('Units per floor')->numeric()->integer()->required()->default(7)->minValue(1)->maxValue(99)->live(onBlur: true),
                        TextInput::make('first_position')->label('First position')->numeric()->integer()->required()->default(1)->minValue(0)->maxValue(98)->live(onBlur: true),
                        Placeholder::make('preview')->label('This will create')->columnSpan(['md' => 3])->content(function (Get $get) {
                            try {
                                $n = app(UnitBulkService::class)->numbers($get());
                            } catch (ValidationException $e) {
                                return collect($e->errors())->flatten()->first();
                            }

                            return count($n).' units: '.implode(', ', array_slice($n, 0, 4)).(count($n) > 4 ? ' … '.end($n) : '');
                        }),
                    ]),
                    Section::make('Specification (same for every unit)')->columns(['default' => 1, 'md' => 3])->schema([
                        TextInput::make('bedrooms')->numeric()->integer()->required()->minValue(0)->maxValue(20)->default(1)->helperText('0 = studio'),
                        TextInput::make('bathrooms')->numeric()->integer()->required()->minValue(1)->maxValue(20)->default(1),
                        TextInput::make('area_sqm')->label('Area (m²)')->numeric()->minValue(1)->maxValue(100000)->step(0.01),
                        Select::make('furnishing')->options(Furnishing::options())->required()->default('unfurnished')->native(false),
                        TagsInput::make('amenities')->columnSpan(['md' => 2]),
                        Textarea::make('description')->rows(2)->maxLength(3000)->columnSpanFull(),
                        TextInput::make('annual_rent')->label('Annual rent')->numeric()->required()->minValue(1)->step(0.01)->prefix(app(SettingsService::class)->currency()),
                        TextInput::make('security_deposit')->label('Security deposit')->numeric()->required()->minValue(0)->step(0.01)->default(0)->prefix(app(SettingsService::class)->currency()),
                        DatePicker::make('available_from')->label('Available from')->native(false)->displayFormat('d M Y'),
                    ]),
                ])
                ->action(function (array $data) {
                    try {
                        $property = PropertyScope::assertProperty($data['property_id'] ?? null, 'units.manage', 'property_id');
                        $building = PropertyScope::assertBuilding($data['building_id'] ?? null, $property, 'building_id');
                        $n = app(UnitBulkService::class)->create($property, $building?->id, $data, auth()->user());
                        Notification::make()->success()->title($n.' units created')->body('They are available for rent. Open the Units list to review or edit them.')->send();
                    } catch (ValidationException $e) {
                        ToolsKit::notifyInvalid($e);
                    }
                }),
        ];
    }
}
