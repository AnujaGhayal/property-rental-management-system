<?php

namespace App\Filament\Pages;

use App\Filament\Support\Viewer;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Contracts\Support\Htmlable;

/** Role-adaptive dashboard: the widgets themselves decide (canView) which role sees them. */
class Dashboard extends BaseDashboard
{
    public function getTitle(): string|Htmlable
    {
        return match (true) {
            Viewer::is('superadmin') => 'Superadmin dashboard',
            Viewer::is('admin') => 'Admin dashboard',
            Viewer::is('landlord') => 'Landlord dashboard',
            Viewer::is('tenant') => 'My rental dashboard',
            default => 'Dashboard',
        };
    }

    public function getColumns(): int|array
    {
        return ['default' => 1, 'md' => 2, 'xl' => 4];
    }
}
