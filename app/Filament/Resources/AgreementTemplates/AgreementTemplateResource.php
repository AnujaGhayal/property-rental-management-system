<?php

namespace App\Filament\Resources\AgreementTemplates;

use App\Filament\Resources\AgreementTemplates\Pages\CreateAgreementTemplate;
use App\Filament\Resources\AgreementTemplates\Pages\EditAgreementTemplate;
use App\Filament\Resources\AgreementTemplates\Pages\ListAgreementTemplates;
use App\Models\AgreementTemplate;
use App\Services\AgreementService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class AgreementTemplateResource extends Resource
{
    protected static ?string $model = AgreementTemplate::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-duplicate';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'name';

    public const TYPES = ['standard' => 'Standard (new rental)', 'renewal' => 'Renewal', 'amendment' => 'Amendment'];

    /** Placeholders understood by AgreementService::render(). */
    public const PLACEHOLDERS = [
        'reference' => 'Agreement reference', 'version' => 'Version number', 'date' => 'Date generated',
        'landlord_name' => 'Landlord name', 'tenant_name' => 'Tenant name', 'unit' => 'Unit label', 'property_name' => 'Property name', 'property_address' => 'Property address',
        'start_date' => 'Start date', 'end_date' => 'End date', 'duration' => 'Duration in months', 'annual_rent' => 'Annual rent', 'contract_total' => 'Contract total for the term',
        'security_deposit' => 'Security deposit', 'instalment_table' => 'Instalment schedule table', 'occupants' => 'Occupants list', 'amendment_summary' => 'Amendment summary (amendments only)',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Template')->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('name')->required()->maxLength(120),
                Select::make('type')->options(self::TYPES)->required()->default('standard')->native(false),
                Toggle::make('is_default')->label('Default for this type')->helperText('Only one template per type can be the default; turning this on replaces the current default.')->columnSpanFull(),
            ]),
            Section::make('Agreement text')->schema([
                Placeholder::make('placeholder_help')->label('Available placeholders')->content(new HtmlString(
                    '<div class="text-sm">Use these in the text; they are replaced when an agreement is generated: '
                    .collect(self::PLACEHOLDERS)->map(fn ($d, $k) => '<code title="'.e($d).'">{{'.e($k).'}}</code>')->implode(' ')
                    .'<br><span class="text-gray-500">Hover a placeholder for its meaning. Unknown placeholders are removed.</span></div>')),
                RichEditor::make('body')->required()->columnSpanFull()
                    ->hintAction(Action::make('loadDefault')->label('Load the built-in default text')->requiresConfirmation()
                        ->action(fn (Set $set) => $set('body', AgreementService::DEFAULT_BODY))),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('type')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('type')->badge()->formatStateUsing(fn ($state) => self::TYPES[$state] ?? $state),
                IconColumn::make('is_default')->label('Default')->boolean(),
                TextColumn::make('updated_at')->since(),
            ])
            ->filters([SelectFilter::make('type')->options(self::TYPES)])
            ->recordActions([EditAction::make(), DeleteAction::make()->visible(fn (AgreementTemplate $r) => ! $r->is_default)]);
    }

    /** Keep exactly one default per type: the template just saved wins. */
    public static function enforceSingleDefault(AgreementTemplate $saved): void
    {
        if ($saved->is_default) {
            AgreementTemplate::where('type', $saved->type)->where('id', '!=', $saved->id)->where('is_default', true)->update(['is_default' => false]);
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAgreementTemplates::route('/'),
            'create' => CreateAgreementTemplate::route('/create'),
            'edit' => EditAgreementTemplate::route('/{record}/edit'),
        ];
    }
}
