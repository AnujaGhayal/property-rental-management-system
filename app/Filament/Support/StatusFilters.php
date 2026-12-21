<?php

namespace App\Filament\Support;

use App\Enums\AgreementStatus;
use App\Enums\RequestStatus;
use App\Enums\RentalStatus;
use Illuminate\Database\Eloquent\Builder;

/** Compact status labels, filters, and counts for workflow lists. */
final class StatusFilters
{
    private const REQUEST_GROUPS = [
        'pending' => [RequestStatus::Submitted->value, RequestStatus::InfoRequested->value, RequestStatus::Counteroffered->value],
        'accepted' => [RequestStatus::Accepted->value, RequestStatus::Completed->value],
        'rejected' => [RequestStatus::Rejected->value],
        'closed' => [RequestStatus::Withdrawn->value, RequestStatus::Expired->value],
    ];

    private const AGREEMENT_GROUPS = [
        'pending' => [AgreementStatus::Draft->value, AgreementStatus::PendingSignatures->value],
        'signed' => [AgreementStatus::Signed->value],
        'closed' => [AgreementStatus::Superseded->value, AgreementStatus::Void->value],
    ];

    private const RENTAL_GROUPS = [
        'pending' => [RentalStatus::PendingAgreement->value, RentalStatus::PendingStart->value],
        'active' => [RentalStatus::Active->value],
        'closed' => [RentalStatus::Expired->value, RentalStatus::Terminated->value, RentalStatus::Renewed->value, RentalStatus::Cancelled->value],
    ];

    public static function requestLabel(RequestStatus|string $status): string
    {
        $value = $status instanceof RequestStatus ? $status->value : $status;

        return self::groupLabel($value, self::REQUEST_GROUPS, ['pending' => 'Pending', 'accepted' => 'Accepted', 'rejected' => 'Rejected', 'closed' => 'Closed']);
    }

    public static function requestOptions(Builder $query): array
    {
        return self::groupedOptions($query, self::REQUEST_GROUPS, ['pending' => 'Pending', 'accepted' => 'Accepted', 'rejected' => 'Rejected']);
    }

    public static function filterRequest(Builder $query, string $state): Builder
    {
        return self::filterGroup($query, $state, self::REQUEST_GROUPS);
    }

    public static function agreementLabel(AgreementStatus|string $status): string
    {
        $value = $status instanceof AgreementStatus ? $status->value : $status;

        return self::groupLabel($value, self::AGREEMENT_GROUPS, ['pending' => 'Pending', 'signed' => 'Signed', 'closed' => 'Closed']);
    }

    public static function agreementOptions(Builder $query): array
    {
        return self::groupedOptions($query, self::AGREEMENT_GROUPS, ['pending' => 'Pending', 'signed' => 'Signed']);
    }

    public static function filterAgreement(Builder $query, string $state): Builder
    {
        return self::filterGroup($query, $state, self::AGREEMENT_GROUPS);
    }

    public static function rentalLabel(RentalStatus|string $status): string
    {
        $value = $status instanceof RentalStatus ? $status->value : $status;

        return self::groupLabel($value, self::RENTAL_GROUPS, ['pending' => 'Pending', 'active' => 'Active', 'closed' => 'Closed']);
    }

    public static function rentalOptions(Builder $query): array
    {
        return self::groupedOptions($query, self::RENTAL_GROUPS, ['pending' => 'Pending', 'active' => 'Active']);
    }

    public static function filterRental(Builder $query, string $state): Builder
    {
        return self::filterGroup($query, $state, self::RENTAL_GROUPS);
    }

    /** @param array<string, list<string>> $groups @param array<string, string> $labels @return array<string, string> */
    private static function groupedOptions(Builder $query, array $groups, array $labels): array
    {
        return array_intersect_key($labels, $groups);
    }

    /** @param array<string, list<string>> $groups */
    private static function filterGroup(Builder $query, string $state, array $groups): Builder
    {
        return isset($groups[$state]) ? $query->whereIn('status', $groups[$state]) : $query;
    }

    /** @param array<string, list<string>> $groups @param array<string, string> $labels */
    private static function groupLabel(string $value, array $groups, array $labels): string
    {
        foreach ($groups as $key => $statuses) {
            if (in_array($value, $statuses, true)) return $labels[$key];
        }

        return $value;
    }

}
