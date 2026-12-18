<?php

namespace Tests\Feature;

use App\Helpers\OrderHelper;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every planned and actual time is the Dubai wall clock, so "today", "this week" and "the last 30 days" are Dubai's too. The app
 * timezone is UTC, which is 4 hours behind: from 20:00 UTC (midnight in Dubai) the UTC date is still yesterday.
 *   php artisan test tests/Feature/DubaiClockTest.php
 */
class DubaiClockTest extends TestCase
{
    private const FILES = [
        'app/Http/Controllers/API/DriverController.php',
        'app/Http/Controllers/DashboardController.php',
        'app/Helpers/OrderHelper.php',
        'app/Http/Controllers/API/LiveOrderController.php',
        'app/Http/Controllers/CustomerProjectController.php',
    ];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_these_files_do_not_read_the_utc_clock_for_the_day_or_the_time(): void
    {
        foreach (self::FILES as $file) {
            $source = file_get_contents(base_path($file));
            $this->assertStringNotContainsString('Carbon::now()', $source, "{$file} must use ScheduleClock::now()");
            $this->assertStringNotContainsString('Carbon::today()', $source, "{$file} must use ScheduleClock::now()->startOfDay()");
            $this->assertStringNotContainsString('AppHelpersScheduleClock', $source, 'a class name that lost its backslashes');
        }
    }

    public function test_the_customers_orders_of_today_are_looked_up_by_the_dubai_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 21:00:00', 'UTC'));   // 01:00 on 19 December in Dubai
        $bindings = [];
        DB::listen(function ($query) use (&$bindings) {
            if (str_contains($query->sql, 'delivery_date')) {
                $bindings = array_merge($bindings, array_map('strval', $query->bindings));
            }
        });

        OrderHelper::getCustomerOngoingOrders(1, 1, []);
        OrderHelper::getSortedCustomerUpcomingOrders(1, 1, []);

        $dates = array_values(array_filter($bindings, fn ($b) => preg_match('/^2026-12-\d\d/', $b)));
        $this->assertNotEmpty($dates, 'the queries ask for a date');
        foreach ($dates as $date) {
            $this->assertStringStartsWith('2026-12-19', $date, 'the Dubai date, not the UTC date');
        }
    }
}
