<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\BrowseUnits;
use App\Filament\Resources\PropertySubmissions\PropertySubmissionResource;
use App\Filament\Support\Viewer;
use Filament\Widgets\Widget;

/** Two big call-to-action cards at the top of the tenant dashboard. */
class TenantQuickActions extends Widget
{
    protected static ?int $sort = -10;
    protected static bool $isLazy = false;
    protected string $view = 'filament.widgets.tenant-quick-actions';
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool { return Viewer::is('tenant'); }

    protected function getViewData(): array
    {
        return ['searchUrl' => BrowseUnits::getUrl(), 'addUrl' => PropertySubmissionResource::getUrl('create')];
    }
}
