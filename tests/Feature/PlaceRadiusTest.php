<?php

namespace Tests\Feature;

use App\Models\CompanyLocation;
use App\Models\CustomerProjectSite;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The radius of a plant (company location) and of a project site is saved from their forms; empty means the default.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/PlaceRadiusTest.php
 */
class PlaceRadiusTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::find(1);
        if (! $this->admin) {
            $this->markTestSkipped('Needs user 1 in the local database copy.');
        }
    }

    private function siteFields(CustomerProjectSite $site): array
    {
        return ['siteId' => $site->id, 'project_id' => $site->cust_project_id, 'company_location_id' => $site->company_location_id, 'site_name' => $site->name,
            'site_address' => $site->address ?: 'Address', 'latitude' => $site->latitude ?: '25.2', 'longitude' => $site->longitude ?: '55.3', 'site_status' => $site->status];
    }

    public function test_a_project_site_saves_its_radius_and_empty_means_the_default(): void
    {
        $site = CustomerProjectSite::withoutGlobalScopes()->whereNotNull('latitude')->where('latitude', '!=', '')->whereNotNull('company_location_id')->first();
        if (! $site) {
            $this->markTestSkipped('Needs a project site with a location.');
        }
        $this->actingAs($this->admin)->postJson(route('customers.store_site_address'), $this->siteFields($site) + ['radius_m' => 250])->assertOk();
        $this->assertSame(250, (int) CustomerProjectSite::withoutGlobalScopes()->find($site->id)->radius_m);

        $this->actingAs($this->admin)->postJson(route('customers.store_site_address'), $this->siteFields($site) + ['radius_m' => ''])->assertOk();
        $this->assertNull(CustomerProjectSite::withoutGlobalScopes()->find($site->id)->radius_m);

        $this->actingAs($this->admin)->postJson(route('customers.store_site_address'), $this->siteFields($site) + ['radius_m' => 5])->assertStatus(422);
        $this->assertNull(CustomerProjectSite::withoutGlobalScopes()->find($site->id)->radius_m);
    }

    public function test_a_plant_saves_its_radius_and_empty_means_the_default(): void
    {
        $plant = CompanyLocation::withoutGlobalScopes()->whereNotNull('latitude')->first();
        if (! $plant) {
            $this->markTestSkipped('Needs a company location.');
        }
        $fields = ['locationId' => $plant->id, 'group_company_id' => $plant->group_company_id, 'location_code' => $plant->location, 'name' => $plant->site_name ?: 'Plant',
            'contact_person' => $plant->contact_person ?: 'Contact', 'mobile' => $plant->phone ?: '0500000000', 'email' => $plant->email ?: 'plant@example.com',
            'country' => $plant->country ?: 'UAE', 'province' => $plant->province ?: 'Dubai', 'address' => $plant->address ?: 'Address',
            'latitude' => $plant->latitude, 'longitude' => $plant->longitude, 'status' => 'Active'];

        $this->actingAs($this->admin)->postJson(route('settings.companyLocations.store'), $fields + ['radius_m' => 400])->assertOk();
        $this->assertSame(400, (int) CompanyLocation::withoutGlobalScopes()->find($plant->id)->radius_m);

        $this->actingAs($this->admin)->postJson(route('settings.companyLocations.store'), $fields + ['radius_m' => ''])->assertOk();
        $this->assertNull(CompanyLocation::withoutGlobalScopes()->find($plant->id)->radius_m);

        $this->actingAs($this->admin)->postJson(route('settings.companyLocations.store'), $fields + ['radius_m' => 9999])->assertStatus(422);
    }

    public function test_the_forms_show_the_radius_field(): void
    {
        $plant = CompanyLocation::withoutGlobalScopes()->first();
        $this->actingAs($this->admin)->get(route('settings.companyLocations.edit', ['id' => $plant?->id]))->assertOk()->assertSee('Plant radius (metres)');
        $this->actingAs($this->admin)->get(route('settings.customerProjectSites.index'))->assertOk()->assertSee('Site radius (metres)');
    }
}
