<?php

namespace Tests\Feature;

use App\Lib\Validations\Driver as DriverValidation;
use App\Lib\Validations\TransitMixer as TruckValidation;
use App\Models\Driver;
use App\Models\TransitMixer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * A unit name, a driver on a truck and a driver's phone are unique in the whole system, whatever the company.
 * Runs on the local copy of the database inside a transaction that is rolled back.
 */
class UniqueRulesTest extends TestCase
{
    use DatabaseTransactions;

    private function truck(string $name, int $company, ?int $driver = null): TransitMixer
    {
        $t = new TransitMixer(['group_company_id' => $company, 'truck_name' => $name, 'truck_capacity' => 8, 'registration_no' => $name, 'loading_time' => 15]);
        $t->status = 'Active';
        $t->driver_id = $driver;
        $t->save();

        return $t;
    }

    private function form(array $over = []): array
    {
        return array_merge(['truck_name' => 'ZZ-NEW', 'group_company_id' => 1, 'plate_no' => 'ZZ-NEW-PLATE', 'driver_code' => Driver::withoutGlobalScopes()->value('id'), 'capacity' => 8], $over);
    }

    private function errors(array $data): array
    {
        return (new TruckValidation(new Request($data)))->store()->errors()->keys();
    }

    public function test_a_truck_name_used_in_another_company_is_refused(): void
    {
        $this->truck('ZZ-TAKEN', 2);

        $this->assertContains('truck_name', $this->errors($this->form(['truck_name' => 'ZZ-TAKEN', 'group_company_id' => 1])));
        $this->assertNotContains('truck_name', $this->errors($this->form(['truck_name' => 'ZZ-FREE'])));
    }

    public function test_a_deleted_truck_does_not_hold_its_name_and_a_truck_keeps_its_own_name(): void
    {
        $gone = $this->truck('ZZ-GONE', 1);
        $gone->delete();
        $kept = $this->truck('ZZ-KEPT', 1);

        $this->assertNotContains('truck_name', $this->errors($this->form(['truck_name' => 'ZZ-GONE'])));
        $this->assertNotContains('truck_name', $this->errors($this->form(['truck_name' => 'ZZ-KEPT', 'mixerId' => $kept->id])));
    }

    public function test_a_driver_can_be_on_one_truck_only(): void
    {
        $driver = Driver::withoutGlobalScopes()->whereNotIn('id', TransitMixer::withoutGlobalScopes()->whereNotNull('driver_id')->pluck('driver_id'))->value('id');
        $this->assertNotNull($driver, 'Needs a driver that has no truck in the local database copy.');
        $mine = $this->truck('ZZ-MINE', 1, $driver);

        $this->assertContains('driver_code', $this->errors($this->form(['driver_code' => $driver])));
        $this->assertNotContains('driver_code', $this->errors($this->form(['driver_code' => $driver, 'mixerId' => $mine->id])), 'the truck of the driver can be saved again');
        $mine->delete();
        $this->assertNotContains('driver_code', $this->errors($this->form(['driver_code' => $driver])), 'a deleted truck frees its driver');
    }

    public function test_a_driver_phone_used_in_another_company_is_refused(): void
    {
        $d = Driver::withoutGlobalScopes()->whereNull('deleted_at')->first();
        $phone = $d->phone;
        $other = $d->group_company_id == 1 ? 2 : 1;
        $request = new Request(['phone' => $phone, 'group_company_id' => $other]);

        $rules = (new \ReflectionMethod(DriverValidation::class, 'store'));
        $v = $rules->invoke(new DriverValidation($request));

        $this->assertContains('phone', $v->errors()->keys());
    }
}
