<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\LiveOrderSchedule;
use App\Models\Pump;
use App\Models\TransitMixer;
use App\Services\Resources\ResourcePlan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The resources sheet of RMB applied as a plan: a dry run first, then the change with the old values kept.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/ResourcePlanTest.php
 */
class ResourcePlanTest extends TestCase
{
    use DatabaseTransactions;

    private function truck(string $name, float $cap = 8, string $status = 'Active', int $company = 1): TransitMixer
    {
        $t = new TransitMixer(['group_company_id' => $company, 'truck_name' => $name, 'truck_capacity' => $cap, 'registration_no' => $name, 'loading_time' => 15]);
        $t->status = $status;
        $t->save();

        return $t;
    }

    private function pump(string $name, float $cap = 42): Pump
    {
        $p = new Pump(['group_company_id' => 1, 'pump_name' => $name, 'pump_capacity' => $cap, 'type' => 'Boom Pump']);
        $p->status = 'Active';
        $p->save();

        return $p;
    }

    private function fresh(string $class, int $id)
    {
        return $class::withoutGlobalScopes()->find($id);
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $t = $this->truck('ZZ-OLD');
        $file = tempnam(sys_get_temp_dir(), 'plan');
        file_put_contents($file, json_encode(['items' => [['type' => 'truck', 'action' => 'rename', 'id' => $t->id, 'name' => 'ZZ-NEW', 'capacity' => 12]]]));

        $this->artisan('rmb:resources', ['file' => $file])->expectsOutputToContain('Dry run: nothing was changed')->assertExitCode(0);

        $row = $this->fresh(TransitMixer::class, $t->id);
        $this->assertSame('ZZ-OLD', $row->truck_name);
        $this->assertEquals(8, $row->truck_capacity);
    }

    public function test_rename_capacity_status_move_add_and_delete_are_applied_and_the_old_values_kept(): void
    {
        $a = $this->truck('ZZ-A', 8, 'Inactive');
        $b = $this->truck('ZZ-B', 10);
        $c = $this->truck('ZZ-C', 8);
        $p = $this->pump('ZZ-P', 36);
        $items = [
            ['type' => 'truck', 'action' => 'rename', 'id' => $a->id, 'name' => 'ZZ-A2', 'capacity' => 12, 'status' => 'Active'],
            ['type' => 'truck', 'action' => 'update', 'id' => $b->id, 'capacity' => 9, 'status' => 'Active'],
            ['type' => 'truck', 'action' => 'move', 'id' => $c->id, 'name' => 'ZZ-C2', 'capacity' => 12, 'status' => 'Active', 'company' => 2],
            ['type' => 'pump', 'action' => 'rename', 'id' => $p->id, 'name' => 'ZZ-CP', 'capacity' => 49],
            ['type' => 'truck', 'action' => 'add', 'name' => 'ZZ-NEW1', 'capacity' => 12, 'company' => 1],
            ['type' => 'pump', 'action' => 'add', 'name' => 'ZZ-HRCP', 'capacity' => 56, 'company' => 1],
        ];

        $svc = app(ResourcePlan::class);
        $this->assertSame(0, $svc->check($items)['problems']);
        $res = $svc->apply($items);

        $this->assertSame(6, $res['applied']);
        $a = $this->fresh(TransitMixer::class, $a->id);
        $this->assertSame(['ZZ-A2', 12.0, 'Active'], [$a->truck_name, (float) $a->truck_capacity, $a->status]);
        $b = $this->fresh(TransitMixer::class, $b->id);
        $this->assertSame(['ZZ-B', 9.0, 'Active'], [$b->truck_name, (float) $b->truck_capacity, $b->status], 'update keeps the name');
        $c = $this->fresh(TransitMixer::class, $c->id);
        $this->assertSame(['ZZ-C2', 2], [$c->truck_name, (int) $c->group_company_id], 'moved to the other company');
        $p = $this->fresh(Pump::class, $p->id);
        $this->assertSame(['ZZ-CP', 49.0], [$p->pump_name, (float) $p->pump_capacity]);
        $new = TransitMixer::withoutGlobalScopes()->where('truck_name', 'ZZ-NEW1')->first();
        $this->assertSame([12.0, 'Active', 1], [(float) $new->truck_capacity, $new->status, (int) $new->group_company_id]);
        $newPump = Pump::withoutGlobalScopes()->where('pump_name', 'ZZ-HRCP')->first();
        $this->assertSame([56.0, 'Active'], [(float) $newPump->pump_capacity, $newPump->status]);
        $this->assertSame('ZZ-A', $res['backup'][0]['before']['truck_name'], 'the old values are kept');
        $this->assertSame('Inactive', $res['backup'][0]['before']['status']);

        // A delete is a soft delete: the row stays, hidden.
        $res = $svc->apply([['type' => 'truck', 'action' => 'delete', 'id' => $new->id]]);
        $this->assertSame(1, $res['applied']);
        $this->assertNull(TransitMixer::withoutGlobalScopes()->whereNull('deleted_at')->find($new->id));
        $this->assertNotNull(TransitMixer::withoutGlobalScopes()->withTrashed()->find($new->id));
    }

    public function test_a_name_in_use_a_name_twice_and_an_unknown_id_are_problems_and_are_skipped(): void
    {
        $a = $this->truck('ZZ-A');
        $b = $this->truck('ZZ-B');
        $items = [
            ['type' => 'truck', 'action' => 'rename', 'id' => $a->id, 'name' => 'zz b'],           // taken by ZZ-B (same name key)
            ['type' => 'truck', 'action' => 'add', 'name' => 'ZZ-X', 'capacity' => 9, 'company' => 1],
            ['type' => 'truck', 'action' => 'add', 'name' => 'ZZ-X', 'capacity' => 9, 'company' => 1], // twice in the plan
            ['type' => 'truck', 'action' => 'delete', 'id' => 999999999],
        ];
        $check = app(ResourcePlan::class)->check($items);
        $this->assertSame(4, $check['problems']);
        $this->assertStringContainsString('already used', $check['rows'][0]['problem']);
        $this->assertStringContainsString('two items', $check['rows'][1]['problem']);
        $this->assertSame('not found', $check['rows'][3]['problem']);

        $res = app(ResourcePlan::class)->apply($items);
        $this->assertSame([0, 4], [$res['applied'], $res['skipped']]);
        $this->assertSame('ZZ-A', $this->fresh(TransitMixer::class, $a->id)->truck_name);
    }

    public function test_names_can_move_on_inside_the_plan(): void
    {
        $a = $this->truck('ZZ-A');
        $b = $this->truck('ZZ-B');
        $items = [
            ['type' => 'truck', 'action' => 'rename', 'id' => $a->id, 'name' => 'ZZ-B'],   // ZZ-B leaves in the next item
            ['type' => 'truck', 'action' => 'rename', 'id' => $b->id, 'name' => 'ZZ-C'],
        ];
        $this->assertSame(0, app(ResourcePlan::class)->check($items)['problems']);
        $this->assertSame(2, app(ResourcePlan::class)->apply($items)['applied']);
        $this->assertSame('ZZ-B', $this->fresh(TransitMixer::class, $a->id)->truck_name);
        $this->assertSame('ZZ-C', $this->fresh(TransitMixer::class, $b->id)->truck_name);
    }

    public function test_a_vehicle_with_a_trip_not_finished_is_not_renamed_unless_forced(): void
    {
        $t = $this->truck('ZZ-LIVE');
        $trip = LiveOrderSchedule::where('status', 'Active')->first();
        if (! $trip) {
            $this->markTestSkipped('Needs a live trip in the local database copy.');
        }
        $trip->forceFill(['transit_mixer' => 'ZZ-LIVE', 'transit_mixer_id' => $t->id, 'actual_return_end' => null, 'planned_return_end' => ScheduleClock::now()->addHour()])->save();
        $items = [['type' => 'truck', 'action' => 'rename', 'id' => $t->id, 'name' => 'ZZ-LIVE2']];

        $this->assertStringContainsString('trip that is not finished', app(ResourcePlan::class)->check($items)['rows'][0]['problem']);
        $this->assertSame(0, app(ResourcePlan::class)->apply($items)['applied']);
        $this->assertSame(1, app(ResourcePlan::class)->apply($items, true)['applied']);
        $this->assertSame('ZZ-LIVE2', $this->fresh(TransitMixer::class, $t->id)->truck_name);
    }

    public function test_the_same_vehicle_in_two_items_is_a_problem_and_is_skipped(): void
    {
        $a = $this->truck('ZZ-A');
        $items = [
            ['type' => 'truck', 'action' => 'delete', 'id' => $a->id],
            ['type' => 'truck', 'action' => 'delete', 'id' => $a->id],
        ];
        $check = app(ResourcePlan::class)->check($items);
        $this->assertSame(1, $check['problems']);
        $this->assertStringContainsString('two items', $check['rows'][1]['problem']);

        $res = app(ResourcePlan::class)->apply($items);
        $this->assertSame([1, 1], [$res['applied'], $res['skipped']]);
    }

    public function test_a_pump_type_can_be_changed(): void
    {
        $p = $this->pump('ZZ-MSP', 36);
        $p->forceFill(['type' => 'Mobile Pump'])->save();
        $items = [['type' => 'pump', 'action' => 'update', 'id' => $p->id, 'pump_type' => 'Boom Pump']];

        $res = app(ResourcePlan::class)->apply($items);

        $this->assertSame(1, $res['applied']);
        $this->assertSame('Boom Pump', $this->fresh(Pump::class, $p->id)->type);
        $this->assertSame('Mobile Pump', $res['backup'][0]['before']['type'], 'the old type is kept');
    }

    public function test_a_unit_name_is_unique_in_the_whole_system_even_in_another_company(): void
    {
        $this->truck('ZZ-TAKEN', 8, 'Active', 2);
        $b = $this->truck('ZZ-B');
        $items = [['type' => 'truck', 'action' => 'rename', 'id' => $b->id, 'name' => 'zz taken']];

        $check = app(ResourcePlan::class)->check($items);

        $this->assertSame(1, $check['problems']);
        $this->assertStringContainsString('already used', $check['rows'][0]['problem']);
        $this->assertSame('ZZ-B', $this->fresh(TransitMixer::class, $b->id)->truck_name);
    }
}
