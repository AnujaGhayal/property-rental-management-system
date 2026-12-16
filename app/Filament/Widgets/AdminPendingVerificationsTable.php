<?php

namespace App\Filament\Widgets;

use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Filament\Support\Viewer;
use App\Models\ApprovalRequest;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class AdminPendingVerificationsTable extends TableWidget
{
    protected static ?int $sort = 2;
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool { return Viewer::is('admin'); }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Pending landlord & property verifications')
            ->query(fn () => ApprovalRequest::query()->with(['requester', 'subject'])
                ->whereIn('type', [ApprovalType::LandlordVerification->value, ApprovalType::PropertyVerification->value])
                ->where('status', ApprovalStatus::Pending->value)->where('approver_id', auth()->id())->latest('id'))
            ->columns([
                TextColumn::make('type')->badge(),
                TextColumn::make('request_message')->label('Summary')->limit(70)->wrap(),
                TextColumn::make('requester.name')->label('Submitted by')->placeholder('—'),
                TextColumn::make('expires_at')->label('Expires')->dateTime('d M Y'),
            ])
            ->recordActions([
                Action::make('review')->label('Review & decide')->icon('heroicon-o-shield-check')->url(fn (ApprovalRequest $r) => route('approvals.show', $r)),
            ])
            ->emptyStateHeading('Nothing is waiting for verification')
            ->paginated([5, 10])->defaultPaginationPageOption(5);
    }
}
