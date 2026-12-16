<?php

namespace Tests\Feature\Filament;

use App\Models\Rental;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Filament\Concerns\AssignmentAFixtures;
use Tests\TestCase;

class PortalSmokeATest extends TestCase
{
    use RefreshDatabase, AssignmentAFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPeople();
    }

    public function test_every_page_loads_for_superadmin(): void
    {
        $p = $this->property($this->landlord);
        $b = $this->building($p);
        $u = $this->unit($p, $b);
        $this->actingAs($this->super); 
        foreach (['users', 'users/create', 'users/'.$this->landlord->id, 'users/'.$this->landlord->id.'/edit', 'users/'.$this->tenant->id.'/edit',
            'properties', 'properties/create', "properties/{$p->id}", "properties/{$p->id}/edit", 'buildings', 'buildings/create', "buildings/{$b->id}/edit",
            'units', 'units/create', "units/{$u->id}/edit", 'rentals', 'rentals/create', 'audit-logs', 'agreement-templates', 'agreement-templates/create', 'settings', 'permissions', 'reports'] as $path) {
            $r = $this->get("/portal/".$path); $this->assertSame(200, $r->status(), $path);
        }
    }
}
