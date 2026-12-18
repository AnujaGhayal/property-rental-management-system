<?php

namespace App\Filament\Resources\MidTermRequests\Pages;

use App\Filament\Resources\MidTermRequests\MidTermRequestResource;
use App\Filament\Support\Service;
use App\Models\Rental;
use App\Services\MidTermRequestService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateMidTermRequest extends CreateRecord
{
    protected static string $resource = MidTermRequestResource::class;
    protected static bool $canCreateAnother = false;

    public function getTitle(): string { return \App\Filament\Support\OnBehalf::staff() ? 'Mid-term request for a tenant' : 'New mid-term request'; }

    protected function handleRecordCreation(array $data): Model
    {
        $tenant = \App\Filament\Support\OnBehalf::resolveTenant($data, 'midterm-requests.manage');
        $rental = \App\Filament\Resources\MidTermRequests\MidTermRequestResource::matchRental($tenant->id, $data['rental_name'] ?? null);
        if (! $rental) throw ValidationException::withMessages(['data.rental_name' => 'No rental was found for this tenant.']);
        // keep only the payload fields that belong to the chosen type
        $keep = ['add_occupant' => ['full_name', 'relationship', 'date_of_birth', 'nationality', 'id_number', 'phone', 'email'], 'remove_occupant' => ['occupant_id'],
            'change_rent' => ['new_annual_rent'], 'change_payment_plan' => ['new_instalment_count', 'end_date'], 'early_termination' => ['reason'], 'change_terms' => ['terms_text'], 'other' => ['terms_text']][$data['type'] ?? 'change_payment_plan'] ?? [];
        $payload = array_filter(array_intersect_key($data['payload'] ?? [], array_flip($keep)), fn ($v) => $v !== null && $v !== '');
        if (($data['type'] ?? 'change_payment_plan') === 'change_payment_plan') {
            // Simple form: the plan applies to the unpaid balance from today until the rental's own end date.
            if (($data['payment_plan'] ?? 'monthly') === 'monthly') $payload['new_instalment_count'] = 'monthly';
        }
        try {
            $req = app(MidTermRequestService::class)->submit($tenant, $rental, [
                'type' => $data['type'] ?? 'change_payment_plan', 'effective_date' => $data['effective_date'], 'details' => $data['details'] ?? '', 'payload' => $payload,
            ]);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('Request not submitted')->body(Service::errors($e))->send();
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['data.'.($k === 'rental' ? 'rental_name' : $k) => $m])->all());
        }
        \App\Filament\Support\OnBehalf::audit('mid_term_request.created_on_behalf', $req, $tenant);
        return $req;
    }

    protected function getCreatedNotificationTitle(): ?string { return 'Request sent to the landlord'; }
    protected function getCreateFormAction(): \Filament\Actions\Action { return parent::getCreateFormAction()->label('Submit request'); }
}
