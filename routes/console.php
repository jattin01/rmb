<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


/*
| Wialon GPS (read-only). wialon:sync reads each company's vehicle list and links the units to the
| mixers / pumps by name; wialon:positions stores the positions of the vehicles on live trips and
| shows them live. Both run from the scheduler.
*/
Artisan::command('wialon:sync {--company= : Only this company id}', function () {
    $rows = \App\Models\WialonSetting::where('enabled', true)->when($this->option('company'), fn ($q, $id) => $q->where('group_company_id', $id))->get();
    foreach ($rows as $settings) {
        if (! $settings->isReady()) {
            continue;
        }
        $r = app(\App\Services\Wialon\VehicleSync::class)->syncAndRecord($settings);
        $this->line("Company {$settings->group_company_id}: " . ($r['ok'] ? "{$r['units']} units, {$r['linked']} linked, {$r['unmatched']} to link, {$r['flagged']} flagged." : $r['message']));
    }
    if ($rows->isEmpty()) {
        $this->info('No company has Wialon switched on.');
    }
})->purpose('Read the Wialon vehicle list and link units to mixers and pumps by name');

Artisan::command('wialon:forward {--company= : Only this company id}', function () {
    if (! config('wialon.auto_stages_enabled')) {
        $this->info('Automatic stages are switched off (WIALON_AUTO_STAGES).');

        return;
    }
    $rows = \App\Models\WialonSetting::where('stage_forward', true)->when($this->option('company'), fn ($q, $id) => $q->where('group_company_id', $id))->get();
    foreach ($rows as $settings) {
        $n = app(\App\Services\Stages\StageForwarder::class)->run($settings);
        $this->line("Company {$settings->group_company_id}: {$n} stage(s) moved on by themselves.");
    }
    if ($rows->isEmpty()) {
        $this->info('No company moves stages on by itself.');
    }
})->purpose('Move on the stages nobody updated, for the companies that chose it');

Artisan::command('wialon:positions {--company= : Only this company id}', function () {
    $rows = \App\Models\WialonSetting::where('enabled', true)->when($this->option('company'), fn ($q, $id) => $q->where('group_company_id', $id))->get();
    foreach ($rows as $settings) {
        if (! $settings->isReady()) {
            continue;
        }
        try {
            $r = app(\App\Services\Wialon\PositionPoller::class)->run($settings);
            $this->line("Company {$settings->group_company_id}: {$r['points']} new position(s) on {$r['trips']} live trip(s), {$r['units']} unit position(s) updated.");
        } catch (\App\Services\Wialon\WialonException $e) {
            $this->warn("Company {$settings->group_company_id}: {$e->getMessage()}");
        }
    }
    if ($rows->isEmpty()) {
        $this->info('No company has Wialon switched on.');
    }
})->purpose('Store and show the positions of the vehicles on live trips');
