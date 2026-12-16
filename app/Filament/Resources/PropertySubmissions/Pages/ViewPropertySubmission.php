<?php

namespace App\Filament\Resources\PropertySubmissions\Pages;

use App\Filament\Resources\PropertySubmissions\PropertySubmissionResource;
use App\Filament\Support\ApprovalActions;
use Filament\Resources\Pages\ViewRecord;

class ViewPropertySubmission extends ViewRecord
{
    protected static string $resource = PropertySubmissionResource::class;
    protected function getHeaderActions(): array { return [ApprovalActions::review(), ApprovalActions::intervene()]; }
}
