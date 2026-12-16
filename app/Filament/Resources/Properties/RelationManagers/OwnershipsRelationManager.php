<?php

namespace App\Filament\Resources\Properties\RelationManagers;

use App\Enums\Role;
use App\Models\Attachment;
use App\Models\PropertyOwnership;
use App\Models\User;
use App\Services\AttachmentService;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/** Title deed / ownership records of a property (required before a property can be submitted for verification). */
class OwnershipsRelationManager extends RelationManager
{
    protected static string $relationship = 'ownerships';

    protected static ?string $title = 'Ownership & title deed';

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
        return $schema->columns(['default' => 1, 'md' => 2])->components([
            Select::make('owner_id')->label('Owner')->required()->searchable()->native(false)
                ->options(fn () => User::role(Role::Landlord->value)->orderBy('name')->pluck('name', 'id')->all())
                ->default(fn () => $this->getOwnerRecord()->owner_id)
                ->disabled(fn () => ! (auth()->user()?->isStaff()))->dehydrated()
                ->unique('property_ownerships', 'owner_id', ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('property_id', $this->getOwnerRecord()->getKey()))
                ->validationMessages(['unique' => 'This owner already has an ownership record on this property.']),
            Select::make('ownership_type')->label('Ownership type')->required()->native(false)->default('freehold')
                ->options(['freehold' => 'Freehold', 'leasehold' => 'Leasehold', 'co_owned' => 'Co-owned', 'company' => 'Company']),
            TextInput::make('title_deed_number')->label('Title deed number')->required()->maxLength(80),
            TextInput::make('ownership_share')->label('Ownership share (%)')->numeric()->required()->default(100)->minValue(0.01)->maxValue(100)->step(0.01)->suffix('%'),
            DatePicker::make('acquired_on')->label('Acquired on')->native(false)->displayFormat('d M Y')->maxDate(today()),
            TextInput::make('authorised_signatory')->label('Authorised signatory')->maxLength(120),
            Textarea::make('notes')->rows(3)->maxLength(2000)->columnSpanFull(),
            Placeholder::make('existing_deeds')->label('Deed documents on file')->columnSpanFull()->visible(fn (?PropertyOwnership $record) => $record !== null)
                ->content(fn (?PropertyOwnership $record) => $record && $record->attachments()->exists()
                    ? new HtmlString('<ul class="list-disc ps-5 text-sm">'.$record->attachments->map(fn (Attachment $a) => '<li><a class="text-primary-600 underline" target="_blank" href="'.e(route('attachments.show', $a)).'">'.e($a->original_name).'</a></li>')->implode('').'</ul>')
                    : 'None yet'),
            FileUpload::make('deed_document')->label('Title deed document')->multiple()->maxFiles(5)
                ->disk(Attachment::DISK)->visibility('private')->directory('title-deeds')
                ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])->maxSize(10240)->columnSpanFull()
                ->helperText('Scan or photo of the title deed (PDF/JPG/PNG, up to 10 MB). Stored privately.'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('title_deed_number')
            ->columns([
                TextColumn::make('title_deed_number')->label('Title deed')->searchable(),
                TextColumn::make('owner.name')->label('Owner'),
                TextColumn::make('ownership_type')->label('Type')->badge()->formatStateUsing(fn ($state) => str($state)->headline()),
                TextColumn::make('ownership_share')->label('Share')->suffix('%'),
                TextColumn::make('acquired_on')->date('d M Y')->placeholder('—'),
                TextColumn::make('authorised_signatory')->placeholder('—')->toggleable(),
                TextColumn::make('attachments_count')->counts('attachments')->label('Documents'),
            ])
            ->headerActions([
                CreateAction::make()->using(function (array $data, RelationManager $livewire): Model {
                    $docs = Arr::pull($data, 'deed_document');
                    if (! auth()->user()->isStaff()) $data['owner_id'] = $livewire->getOwnerRecord()->owner_id;
                    $m = $livewire->getOwnerRecord()->ownerships()->create($data);
                    app(AttachmentService::class)->attachStored($m, $docs, 'deed', auth()->user());

                    return $m;
                }),
            ])
            ->recordActions([
                EditAction::make()->using(function (Model $record, array $data): Model {
                    $docs = Arr::pull($data, 'deed_document');
                    if (! auth()->user()->isStaff()) unset($data['owner_id']);
                    $record->update($data);
                    app(AttachmentService::class)->attachStored($record, $docs, 'deed', auth()->user());

                    return $record;
                }),
                DeleteAction::make()->requiresConfirmation(),
            ]);
    }
}
