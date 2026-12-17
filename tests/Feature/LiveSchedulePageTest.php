<?php

namespace Tests\Feature;

use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Live Schedule page with actual times that are far from the planned ones (GPS and Dispatch write actual times).
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/LiveSchedulePageTest.php
 */
class LiveSchedulePageTest extends TestCase
{
    use DatabaseTransactions;

    private const STAGES = ['loading', 'qc', 'travel', 'insp', 'pouring', 'cleaning', 'return'];

    private User $admin;
    private LiveOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::find(1);
        $this->order = LiveOrder::where('group_company_id', 1)->whereHas('schedule', fn ($q) => $q->where('status', 'Active'), '>=', 2)->first() ?? new LiveOrder();
        if (! $this->admin || ! $this->order->exists) {
            $this->markTestSkipped('Needs user 1 and a live order of company 1 with 2 trips in the local database copy.');
        }
        // The page joins trips to batching plants by name; the copy has names that match no plant.
        $plant = DB::table('batching_plants')->where('group_company_id', 1)->value('plant_name');
        DB::table('live_order_schedules')->where('group_company_id', 1)->update(['batching_plant' => $plant]);
    }

    private function page(): \Illuminate\Testing\TestResponse
    {
        $date = substr((string) $this->order->delivery_date, 0, 10);

        return $this->actingAs($this->admin)->get(route('web.order.live.schedule', ['company_id' => 1, 'schedule_date' => $date]));
    }

    public function test_the_page_draws_with_planned_times_only(): void
    {
        $this->page()->assertOk()->assertSee($this->order->order_no);
    }

    /** @return array<string, array{int}> */
    public static function distances(): array
    {
        return ['40 days early' => [-40], '40 days late' => [40], '3 hours late' => [0]];
    }

    /** @dataProvider distances */
    public function test_actual_times_far_from_planned_do_not_exhaust_memory(int $days): void
    {
        $trip = LiveOrderSchedule::where('order_id', $this->order->id)->where('status', 'Active')->orderBy('trip')->first();
        $fields = ['actual_deviation' => $days ? $days * 1440 : 180];
        foreach (self::STAGES as $stage) {
            $planned = Carbon::parse($trip->{"planned_{$stage}_start"});
            $start = $days ? $planned->copy()->addDays($days) : $planned->copy()->addHours(3);
            $fields["actual_{$stage}_start"] = $start;
            $fields["actual_{$stage}_end"] = $start->copy()->addMinutes(20);
            $fields["actual_{$stage}_time"] = $days ? abs($days) * 1440 : 180;
            $fields["expected_{$stage}_start"] = $start;
            $fields["expected_{$stage}_end"] = $start->copy()->addMinutes(20);
        }
        $trip->forceFill($fields)->save();

        gc_collect_cycles();
        // What the page itself adds (about 56 MB), not what the tests before it left in the process: a full run already
        // carries about 70 MB, so a limit on the whole peak fails as soon as any other test grows. The runaway this
        // guards against is hundreds of MB.
        $before = memory_get_usage(true);
        memory_reset_peak_usage();
        $this->page()->assertOk();
        $grown = memory_get_peak_usage(true) - $before;

        $this->assertLessThan(96 * 1048576, $grown, 'the page must not grow with the distance between actual and planned');
    }
}
