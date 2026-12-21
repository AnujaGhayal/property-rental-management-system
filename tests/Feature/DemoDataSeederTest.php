<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_admin_gets_working_permissions_but_not_superadmin_only_ones(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@prms.test')->firstOrFail();

        $this->assertTrue($admin->can('properties.manage'));
        $this->assertTrue($admin->can('rentals.midterm'));
        $this->assertFalse($admin->can('settings.manage'));
        $this->assertFalse($admin->can('permissions.manage'));
        $this->actingAs($admin)->get('/portal/rentals')->assertOk();

        $staffAdmin = User::where('email', 'admin@gmail.com')->firstOrFail();
        $this->assertTrue($staffAdmin->can('properties.manage'));
        $this->assertFalse($staffAdmin->can('settings.manage'));
    }
}
