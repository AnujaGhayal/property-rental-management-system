<?php

namespace App\Filament\Pages;

use App\Enums\Furnishing;
use App\Enums\PropertyType;
use App\Filament\Resources\RentalApplications\RentalApplicationResource;
use App\Filament\Support\Ui;
use App\Filament\Support\Viewer;
use App\Models\Attachment;
use App\Models\Property;
use App\Models\Unit;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/** Tenant property search: only AVAILABLE units in VERIFIED properties (Unit::searchable()). */
class BrowseUnits extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;
    protected static string|\UnitEnum|null $navigationGroup = 'Rentals';
    protected static ?string $navigationLabel = 'Search properties';
    protected static ?string $title = 'Search properties';
    protected static ?string $slug = 'search-properties';
    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool { return Viewer::is('tenant'); }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $filled = fn (array $d, string $k) => isset($d[$k]) && $d[$k] !== '' && $d[$k] !== null;
        return $table
            ->query(fn () => Unit::searchable()->with(['property', 'building']))
            ->defaultSort('annual_rent')
            ->columns([
                TextColumn::make('property.name')->label('Property')->searchable()->weight('bold')
                    ->description(fn (Unit $u) => collect([$u->property->area, $u->property->city])->filter()->implode(', ')),
                TextColumn::make('property.area')->label('Area')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('property.city')->label('City')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('building.name')->label('Building')->placeholder('—'),
                TextColumn::make('unit_number')->label('Unit')->searchable(),
                TextColumn::make('bedrooms')->label('Beds')->sortable(),
                TextColumn::make('bathrooms')->label('Baths')->sortable(),
                TextColumn::make('area_sqm')->label('Area (m²)')->sortable()->placeholder('—'),
                TextColumn::make('furnishing')->badge(),
                TextColumn::make('annual_rent')->label('Annual rent')->sortable()->formatStateUsing(fn ($state) => Money::format($state)),
                TextColumn::make('security_deposit')->label('Deposit')->formatStateUsing(fn ($state) => Money::format($state)),
                TextColumn::make('available_from')->label('Available from')->date('d M Y')->placeholder('Now')->sortable(),
            ])
            ->filters([
                SelectFilter::make('city')->options(fn () => Property::verified()->orderBy('city')->distinct()->pluck('city', 'city')->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($query, $v) => $query->whereHas('property', fn ($p) => $p->where('city', $v)))),
                SelectFilter::make('property_type')->label('Property type')->options(PropertyType::options())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($query, $v) => $query->whereHas('property', fn ($p) => $p->where('type', $v)))),
                SelectFilter::make('bedrooms')->options(collect(range(0, 6))->mapWithKeys(fn ($n) => [$n => $n === 0 ? 'Studio' : $n.' bedroom'.($n > 1 ? 's' : '')])->all())
                    ->query(fn (Builder $query, array $data) => $filled($data, 'value') ? $query->where('bedrooms', (int) $data['value']) : $query),
                SelectFilter::make('bathrooms')->options(collect(range(1, 5))->mapWithKeys(fn ($n) => [$n => $n.' bathroom'.($n > 1 ? 's' : '')])->all())
                    ->query(fn (Builder $query, array $data) => $filled($data, 'value') ? $query->where('bathrooms', (int) $data['value']) : $query),
                SelectFilter::make('furnishing')->options(Furnishing::options()),
                Filter::make('rent')->label('Annual rent range')->columns(2)->schema([
                    TextInput::make('min')->label('Min rent')->numeric()->minValue(0), TextInput::make('max')->label('Max rent')->numeric()->minValue(0),
                ])->query(fn (Builder $query, array $data) => $query->when($filled($data, 'min'), fn ($query) => $query->where('annual_rent', '>=', $data['min']))->when($filled($data, 'max'), fn ($query) => $query->where('annual_rent', '<=', $data['max'])))
                    ->indicateUsing(fn (array $data) => array_filter([$filled($data, 'min') ? 'Rent from '.Money::format($data['min']) : null, $filled($data, 'max') ? 'Rent up to '.Money::format($data['max']) : null])),
                Filter::make('available')->label('Available by')->schema([DatePicker::make('by')->label('Available by')->native(false)])
                    ->query(fn (Builder $query, array $data) => $query->when($data['by'] ?? null, fn ($query, $v) => $query->where(fn ($w) => $w->whereNull('available_from')->orWhereDate('available_from', '<=', $v)))),
            ])
            ->recordActions([
                Action::make('details')->label('View details')->icon('heroicon-o-eye')->color('gray')
                    ->modalHeading(fn (Unit $u) => $u->full_label)->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth('3xl')
                    ->modalContent(fn (Unit $u) => static::details($u)),
                Action::make('apply')->label('Apply')->icon('heroicon-o-paper-airplane')->color('primary')
                    ->url(fn (Unit $u) => RentalApplicationResource::getUrl('create').'?unit='.$u->id),
            ])
            ->emptyStateHeading('No matching units')->emptyStateDescription('Try widening your filters. Only available units in verified properties are listed.');
    }

    public static function details(Unit $u): HtmlString
    {
        $images = Attachment::query()->where(fn ($q) => $q->where(fn ($w) => $w->where('attachable_type', $u->getMorphClass())->where('attachable_id', $u->id))
            ->orWhere(fn ($w) => $w->where('attachable_type', $u->property->getMorphClass())->where('attachable_id', $u->property_id)))
            ->where('mime', 'like', 'image/%')->limit(8)->get();
        $gallery = $images->isEmpty() ? '' : '<div class="grid grid-cols-2 gap-2 md:grid-cols-4 mb-4">'.$images->map(fn ($a) => '<img class="h-28 w-full rounded-lg object-cover" alt="'.e($a->original_name).'" src="'.e(route('attachments.show', $a)).'">')->implode('').'</div>';
        $amenities = collect(array_merge((array) $u->property->amenities, (array) $u->amenities))->filter()->unique();
        return new HtmlString($gallery
            .Ui::kv([
                'Property' => $u->property->name.' ('.$u->property->type->getLabel().')', 'Location' => collect([$u->property->address_line, $u->property->area, $u->property->city])->filter()->implode(', '),
                'Building / unit' => ($u->building?->name ? $u->building->name.' · ' : '').'Unit '.$u->unit_number.($u->floor !== null ? ' · floor '.$u->floor : ''),
                'Bedrooms / bathrooms' => $u->bedrooms.' / '.$u->bathrooms, 'Area' => $u->area_sqm ? $u->area_sqm.' m²' : null, 'Furnishing' => $u->furnishing->getLabel(),
                'Annual rent' => Money::format($u->annual_rent), 'Security deposit' => Money::format($u->security_deposit),
                'Available from' => $u->available_from?->format('d M Y') ?? 'Now',
            ])
            .'<p class="mt-4 text-sm">'.e($u->description ?: $u->property->description ?: 'No description provided.').'</p>'
            .($amenities->isNotEmpty() ? '<div class="mt-3 flex flex-wrap gap-2">'.$amenities->map(fn ($a) => '<span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs dark:bg-gray-700">'.e($a).'</span>')->implode('').'</div>' : ''));
    }
}
