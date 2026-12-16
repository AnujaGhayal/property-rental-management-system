<?php

namespace App\Filament\Resources\Rentals\Support;

use App\Enums\RentalStatus;
use App\Models\Rental;
use App\Services\AttachmentService;
use App\Services\RentalLifecycleService;
use App\Support\Audit;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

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

            Action::make('confirmMoveIn')->label('Confirm move-in')->icon('heroicon-o-key')->color('info')
                ->visible(fn (Rental $r) => $staff($r) && ! $r->move_in_confirmed_at && in_array($r->status, [RentalStatus::PendingStart, RentalStatus::Active], true))
                ->requiresConfirmation()
                ->action(function (Rental $r) use ($staff) {
                    abort_unless($staff($r), 403);
                    app(RentalLifecycleService::class)->confirmMoveIn($r, auth()->user());
                    Notification::make()->success()->title('Move-in confirmed')->send();
                }),

            Action::make('uploadAgreement')->label('Upload agreement document')->icon('heroicon-o-arrow-up-tray')->color('warning')
                ->visible(fn (Rental $r) => $staff($r) && $r->status !== RentalStatus::Cancelled)
                ->schema([
                    FileUpload::make('files')->label('Signed agreement (PDF / scan)')->required()->multiple()->maxFiles(5)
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
                    app(AttachmentService::class)->attachStored($agreement, $data['files'], 'agreement', auth()->user());
                    if ($r->agreement_document_missing) $r->update(['agreement_document_missing' => false]);
                    Audit::log('rental.agreement_document_uploaded', $r, null, ['agreement_id' => $agreement->id, 'files' => count((array) $data['files'])]);
                    Notification::make()->success()->title('Agreement document uploaded')->send();
                }),

            Action::make('terminate')->label('Terminate early')->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (Rental $r) => $staff($r) && auth()->user()?->isStaff() && in_array($r->status, [RentalStatus::PendingStart, RentalStatus::Active], true))
                ->requiresConfirmation()->modalHeading('Terminate this rental early?')
                ->modalDescription('Future instalments after the effective date are cancelled and the unit is released after that date. This is recorded in the audit log.')
                ->schema(fn (Rental $r) => [
                    DatePicker::make('effective_date')->label('Effective date')->required()->native(false)->default(today())
                        ->minDate($r->start_date)->maxDate($r->end_date)->displayFormat('d M Y'),
                    Textarea::make('reason')->required()->minLength(5)->maxLength(1000)->rows(3),
                ])
                ->action(function (Rental $r, array $data) use ($staff) {
                    abort_unless($staff($r) && auth()->user()?->isStaff(), 403);
                    try {
                        $eff = Carbon::parse($data['effective_date'])->startOfDay();
                        if ($eff->lt($r->start_date) || $eff->gt($r->end_date)) {
                            throw ValidationException::withMessages(['effective_date' => 'The effective date must fall within the agreement period.']);
                        }
                        app(RentalLifecycleService::class)->terminate($r, $eff, auth()->user(), trim($data['reason']));
                        Notification::make()->success()->title('Rental terminated')->send();
                    } catch (ValidationException $e) {
                        \App\Filament\Support\ToolsKit::notifyInvalid($e);
                    }
                }),
        ];
    }
}
