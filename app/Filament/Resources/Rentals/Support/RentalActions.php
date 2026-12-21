<?php

namespace App\Filament\Resources\Rentals\Support;

use App\Enums\RentalStatus;
use App\Models\Rental;
use App\Services\AttachmentService;
use App\Services\RentalLifecycleService;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;

/** Staff row / header actions on rentals. All of them go through RentalLifecycleService / AttachmentService. */
final class RentalActions
{
    /** @return array<int, Action> */
    public static function all(): array
    {
        $staff = fn (Rental $r) => Gate::allows('update', $r);
        $open = [RentalStatus::PendingAgreement, RentalStatus::PendingStart, RentalStatus::Active];

        return [
            Action::make('markDepositReceived')->label('Mark deposit received')->icon('heroicon-o-banknotes')->color('success')
                ->visible(fn (Rental $r) => $staff($r) && ! $r->deposit_received_at && in_array($r->status, $open, true))
                ->requiresConfirmation()->modalDescription('Records that the security deposit has been received. The rental activates once the agreement is signed and the start date is reached.')
                ->action(function (Rental $r) use ($staff) {
                    abort_unless($staff($r), 403);
                    app(RentalLifecycleService::class)->markDepositReceived($r, auth()->user());
                    Notification::make()->success()->title('Deposit marked as received')->send();
                }),

            Action::make('uploadAgreement')->label('Upload agreement document')->icon('heroicon-o-arrow-up-tray')->color('warning')
                ->visible(function (Rental $r) use ($staff) {
                    $agreement = $r->currentAgreement();

                    return $staff($r) && $r->status !== RentalStatus::Cancelled && $agreement
                        && ! $agreement->attachments()->where('collection', 'agreement')->exists();
                })
                ->schema([
                    FileUpload::make('files')->label('Signed agreement (PDF / scan)')->required()
                        ->storeFiles(false)
                        ->disk('private')->visibility('private')->directory('agreements')
                        ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])->maxSize(10240),
                ])
                ->action(function (Rental $r, array $data) use ($staff) {
                    abort_unless($staff($r), 403);
                    $agreement = $r->currentAgreement();
                    if (! $agreement) {
                        Notification::make()->danger()->title('This rental has no agreement to attach the document to.')->send();

                        return;
                    }
                    if ($agreement->attachments()->where('collection', 'agreement')->exists()) {
                        Notification::make()->warning()->title('An agreement document is already uploaded')->body('Only one agreement document can be uploaded for this agreement.')->send();

                        return;
                    }
                    $files = array_values(array_filter(\Illuminate\Support\Arr::wrap($data['files'] ?? null), fn ($file) => $file instanceof \Illuminate\Http\UploadedFile));   // one file or a list; (array) on a file object would break it
                    if ($files === []) {
                        Notification::make()->danger()->title('Upload failed')->body('Choose at least one agreement file and try again.')->send();

                        return;
                    }
                    try {
                        foreach ($files as $file) {
                            app(AttachmentService::class)->store($agreement, $file, 'agreement', auth()->user(), $file->getClientOriginalName());
                        }
                    } catch (\Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title('Agreement upload failed')->body('The document could not be saved. Please try again.')->send();

                        return;
                    }
                    if ($r->agreement_document_missing) $r->update(['agreement_document_missing' => false]);
                    Audit::log('rental.agreement_document_uploaded', $r, null, ['agreement_id' => $agreement->id, 'files' => count($files)]);
                    Notification::make()->success()->title('Agreement document uploaded')->body('The document was attached to '.$agreement->reference.'.')->send();
                }),

        ];
    }
}
