<?php

namespace App\Filament\Widgets;

use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Enums\PaymentStatus;
use App\Enums\PropertyStatus;
use App\Enums\RentalType;
use App\Enums\RequestStatus;
use App\Enums\VerificationStatus;
use App\Filament\Support\Viewer;
use App\Models\Agreement;
use App\Models\LandlordDetail;
use App\Models\MidTermRequest;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RenewalRequest;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class AdminStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;
    protected ?string $heading = 'Operations overview';
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool { return Viewer::is('admin'); }

    protected function getStats(): array
    {
        $open = [RequestStatus::Submitted->value, RequestStatus::InfoRequested->value];
        return [
            Stat::make('Pending landlord verifications', LandlordDetail::where('verification_status', VerificationStatus::Pending->value)->count())->color('warning'),
            Stat::make('Pending property verifications', Property::where('status', PropertyStatus::PendingVerification->value)->count())->color('warning'),
            Stat::make('Users', User::count()),
            Stat::make('Properties', Property::count()),
            Stat::make('Midterm registrations', Rental::where('type', RentalType::Midterm->value)->count()),
            Stat::make('New Rental applications', RentalApplication::whereIn('status', RentalApplication::OPEN)->count())->description('open'),
            Stat::make('Renewal requests', RenewalRequest::whereIn('status', array_merge($open, ['counteroffered']))->count())->description('open'),
            Stat::make('Mid-term Requests', MidTermRequest::whereIn('status', $open)->count())->description('open'),
            Stat::make('Agreements', Agreement::count()),
            Stat::make('Dummy payments', Payment::where('status', PaymentStatus::Succeeded->value)->whereIn('method', ['dummy_card', 'dummy_bank'])->count())->description('succeeded simulations'),
        ];
    }
}
