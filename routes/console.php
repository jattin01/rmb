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

/*
| ERP (RMB, read-only): customers, projects and mixes of RMBG and RMBR are read in full and linked to ours when it is clear
| (App\Services\Erp\ErpSync). Runs from the scheduler only when Settings > ERP has reading switched on; run by hand with
| --force to read while it is off.
*/
Artisan::command('erp:sync {resource?* : customers, projects or mixes (all when empty)} {--force : Read even when reading is switched off}', function () {
    $settings = \App\Models\ErpSetting::current();
    if (! $settings->exists || ! $settings->hasKey()) {
        $this->info('The ERP key is not saved in Settings > ERP.');

        return 0;
    }
    if (! $settings->enabled && ! $this->option('force')) {
        $this->info('Reading from the ERP is switched off in Settings > ERP.');

        return 0;
    }
    $only = (array) $this->argument('resource');
    $bad = array_diff($only, array_keys(\App\Services\Erp\ErpSync::RESOURCES));
    if ($bad) {
        $this->error('Unknown resource: ' . implode(', ', $bad));

        return 1;
    }
    $r = (new \App\Services\Erp\ErpSync(\App\Services\Erp\ErpClient::forSettings($settings)))->run($settings, $only ?: null);
    $this->line($r['message']);

    return $r['ok'] ? 0 : 1;
})->purpose('Read the ERP customers, projects and mixes and link them to ours');

/*
| ERP acceptance: the 20 checks of section 15 of RMB's integration document, against the ERP in Settings > ERP (or the mock).
| Read-only. --no-network skips DNS, TCP 443 and TLS; --rate also sends 65 requests in a minute to see the 429.
*/
Artisan::command('erp:check {--no-network : Skip the DNS, TCP and TLS checks} {--rate : Also check the rate limit (65 requests in a minute)} {--mock : Run against the mock ERP (no key needed, not in production)}', function () {
    if ($this->option('mock')) {
        if (app()->environment('production')) {
            $this->error('Not in production.');

            return 1;
        }
        $rows = (new \App\Services\Erp\ErpAcceptance(\App\Services\Erp\ErpMock::client(), \App\Services\Erp\ErpMock::URL))->run(false, (bool) $this->option('rate'));
    } else {
        $settings = \App\Models\ErpSetting::current();
        if (! $settings->hasKey()) {
            $this->error('The ERP key is not saved in Settings > ERP.');

            return 1;
        }
        $rows = (new \App\Services\Erp\ErpAcceptance(\App\Services\Erp\ErpClient::forSettings($settings), $settings->baseUrl()))->run(! $this->option('no-network'), (bool) $this->option('rate'));
    }
    $this->table(['No', 'Test', 'Expected', 'Result', 'What was seen'], array_map(fn ($r) => [$r['no'], $r['test'], $r['expected'], $r['status'], $r['detail']], $rows));
    $failed = collect($rows)->where('status', 'FAIL')->count();
    $this->line(collect($rows)->where('status', 'PASS')->count() . ' passed, ' . $failed . ' failed, ' . collect($rows)->where('status', 'SKIP')->count() . ' skipped.');

    return $failed ? 1 : 0;
})->purpose('Run the 20 acceptance checks of the RMB ERP integration document');

/*
| ERP, for looking at the screens without the real key: fills erp_records from the mock ERP (a copy of RMB's API with made-up
| records) inside this process, so no web address or .env change is needed. Then open Settings > ERP, choose the companies and
| the stations, and read again. Not in production, and not while a real ERP key is saved (the records would be mixed).
| --clear removes the records.
*/
Artisan::command('erp:mock-sync {--clear : Remove the ERP records instead}', function () {
    if (app()->environment('production')) {
        $this->error('Not in production.');

        return 1;
    }
    if (\App\Models\ErpSetting::current()->exists && filled(\App\Models\ErpSetting::current()->api_key)) {
        $this->error('A real ERP key is saved in Settings > ERP: the mock records would be mixed with real ones.');

        return 1;
    }
    if ($this->option('clear')) {
        $n = \App\Models\ErpRecord::count();
        \App\Models\ErpRecord::query()->delete();
        $this->info("{$n} ERP record(s) removed.");

        return 0;
    }
    config(['erp.base_url' => 'https://erp.mock', 'erp.api_key' => 'mock-key', 'erp.mock.key' => 'mock-key', 'erp.requests_per_minute' => 1000]);
    \Illuminate\Support\Facades\Http::fake(function (\Illuminate\Http\Client\Request $request) {
        $parts = parse_url($request->url());
        parse_str($parts['query'] ?? '', $query);
        $resource = basename($parts['path']);
        $inner = \Illuminate\Http\Request::create('/x', 'GET', $query, [], [], ['HTTP_X_API_KEY' => $request->header('X-API-Key')[0] ?? '']);
        $response = app(\App\Http\Controllers\Erp\ErpMockController::class)->index($inner, $resource);

        return \Illuminate\Support\Facades\Http::response($response->getContent(), $response->getStatusCode());
    });
    $settings = new \App\Models\ErpSetting(['enabled' => true]);
    $r = (new \App\Services\Erp\ErpSync(\App\Services\Erp\ErpClient::forSettings($settings)))->run($settings);
    $this->line($r['message']);
    $this->info('Now open Settings > ERP: choose the company of RMBG and RMBR and of each station, then run this command again to link.');

    return $r['ok'] ? 0 : 1;
})->purpose('Fill the ERP records from the mock ERP (local look at the screens, no key needed)');

/*
| ERP: a read-only look at what the ERP really gives (counts per company, status values, stations of the fleet, contacts, what matches
| ours, whether only changed records can be read). Run it once the key is saved. Writes nothing here, sends nothing to the ERP.
*/
Artisan::command('erp:explore {--mock : Look at the mock ERP (no key needed, not in production)}', function () {
    if ($this->option('mock')) {
        if (app()->environment('production')) {
            $this->error('Not in production.');

            return 1;
        }
        $client = \App\Services\Erp\ErpMock::client();
    } else {
        $settings = \App\Models\ErpSetting::current();
        if (! $settings->hasKey()) {
            $this->error('The ERP key is not saved in Settings > ERP.');

            return 1;
        }
        $client = \App\Services\Erp\ErpClient::forSettings($settings);
    }
    try {
        $sections = (new \App\Services\Erp\ErpExplore($client))->run();
    } catch (\App\Services\Erp\ErpException $e) {
        $this->error($e->getMessage());

        return 1;
    }
    foreach ($sections as $title => $lines) {
        $this->newLine();
        $this->info($title);
        foreach ($lines as $line) {
            $this->line('  ' . $line);
        }
    }

    return 0;
})->purpose('Show what the ERP really gives: counts, status values, stations, contacts, matches, changed-records support');

Artisan::command('driver:notify', function () {
    $written = app(\App\Services\DriverApp\DriverNotifier::class)->run();
    $this->info($written . ' driver notification(s) written.');
})->purpose('Tell the drivers and pump operators in the driver app about the trips given, changed or taken away');

Artisan::command('customer:notify', function () {
    $written = app(\App\Services\CustomerApp\CustomerNotifier::class)->run();
    $this->info($written . ' customer notification(s) written.');
})->purpose('Tell the customers in the customer app about their orders: scheduled, truck on the way, arrived, pouring, delayed, delivered');

Artisan::command('forecast:notify', function () {
    $notifier = app(\App\Services\Stages\ForecastNotifier::class);
    $told = 0;
    foreach ($notifier->candidateOrders() as $order) {
        try {
            $told += $notifier->lateOrder($order);
        } catch (\Throwable $e) {
            logger()->warning('Forecast late check failed for order ' . $order->id . ': ' . $e->getMessage());
        }
    }
    $this->info($told . ' notification(s) written.');
})->purpose('Tell the Production Manager about the trips that are late and need a decision');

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

Artisan::command('rmb:resources {file : JSON file with the plan} {--apply : Really change the data (without it nothing is changed)} {--force : Also change a vehicle that has a trip not finished}', function () {
    $plan = json_decode((string) file_get_contents($this->argument('file')), true);
    if (! is_array($plan) || ! isset($plan['items'])) {
        $this->error('The file has no "items".');

        return 1;
    }
    $svc = app(\App\Services\Resources\ResourcePlan::class);
    $check = $svc->check($plan['items'], (bool) $this->option('force'));
    $this->table(['#', 'Type', 'Action', 'Id', 'Before', 'After', 'Problem'], array_map(fn ($r) => [$r['n'], $r['type'], $r['action'], $r['id'], $r['before'], $r['after'], $r['problem']], $check['rows']));
    $this->info(count($check['rows']) . ' item(s), ' . $check['problems'] . ' with a problem (those are skipped).');
    if (! $this->option('apply')) {
        $this->comment('Dry run: nothing was changed. Run again with --apply to change the data.');

        return 0;
    }
    $res = $svc->apply($plan['items'], (bool) $this->option('force'));
    $backup = storage_path('app/resources_backup_' . now()->format('Ymd_His') . '.json');
    file_put_contents($backup, json_encode($res['backup'], JSON_PRETTY_PRINT));
    $this->info("Applied {$res['applied']}, skipped {$res['skipped']}. The old values are in {$backup}.");

    return 0;
})->purpose('Apply the resources sheet (rename, capacity, active, move, add, delete mixers and pumps); a dry run unless --apply');
