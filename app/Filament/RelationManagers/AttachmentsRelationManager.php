<?php

namespace App\Filament\RelationManagers;

use App\Models\Attachment;
use App\Services\AttachmentService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/** Images and documents of a property / unit. Files live on the private disk and are served only through attachments.show. */
class AttachmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'attachments';

    protected static ?string $title = 'Images & documents';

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
        return $schema->components([
            Select::make('collection')->label('Type')->options(['images' => 'Image', 'documents' => 'Document'])->required()->default('images')->native(false),
            TextInput::make('title')->maxLength(160),
            FileUpload::make('file')->label('File')->required()->multiple()->maxFiles(10)
                ->disk(Attachment::DISK)->visibility('private')->directory('attachments/'.date('Y/m'))
                ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])->maxSize(10240)
                ->helperText('PDF, JPG, PNG or WebP, up to 10 MB each. Files are stored privately.'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('original_name')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('collection')->label('Type')->badge(),
                TextColumn::make('title')->label('File')->state(fn (Attachment $a) => $a->title ?: $a->original_name)
                    ->url(fn (Attachment $a) => route('attachments.show', $a), true)->color('primary'),
                TextColumn::make('mime')->label('Format')->toggleable(),
                TextColumn::make('size')->formatStateUsing(fn ($state) => number_format($state / 1024, 0).' KB'),
                TextColumn::make('uploader.name')->label('Uploaded by')->placeholder('—'),
                TextColumn::make('created_at')->dateTime('d M Y H:i')->sortable(),
            ])
            ->headerActions([
                CreateAction::make()->label('Upload')->modalHeading('Upload files')
                    ->using(function (array $data, RelationManager $livewire): Model {
                        $created = app(AttachmentService::class)->attachStored($livewire->getOwnerRecord(), $data['file'], $data['collection'], auth()->user());
                        foreach ($created as $a) {
                            if (! empty($data['title'])) $a->update(['title' => $data['title']]);
                        }

                        return $created[0];
                    }),
            ])
            ->recordActions([
                DeleteAction::make()->requiresConfirmation()->before(fn (Attachment $record) => Storage::disk(Attachment::DISK)->delete($record->path)),
            ]);
    }
}
