<?php

namespace Tests\Feature;

use App\Models\TransitMixer;
use App\Models\User;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use App\Services\Wialon\VehicleSync;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Settings > GPS (Wialon): save the token (encrypted, never shown), test, read vehicles, resolve a unit by hand.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/WialonSettingsPageTest.php
 */
class WialonSettingsPageTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private int $company = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wialon.auto_stages_enabled' => true]);
        $this->admin = User::find(1);
        if (! $this->admin || ! $this->admin->access_rights->contains('group_company_id', $this->company)) {
            $this->markTestSkipped('Needs user 1 with access to company 1 in the local database copy.');
        }
        // The local copy holds the real Wialon settings and units; each test starts from an empty set (rolled back).
        \App\Models\WialonUnit::query()->delete();
        \App\Models\WialonSetting::query()->delete();
        \App\Models\LiveVehiclePosition::query()->delete();
    }

    private function mixers(int $n): array
    {
        $groups = TransitMixer::withoutGlobalScopes()->where('group_company_id', $this->company)->whereNull('deleted_at')->get()
            ->groupBy(fn ($m) => VehicleSync::nameKey($m->truck_name));
        $u = $groups->filter(fn ($g, $k) => $k !== '' && $g->count() === 1 && preg_match('/^TM-\d+$/', $k))->map->first()->values();
        if ($u->count() < $n) {
            $this->markTestSkipped("Needs $n mixers named TM-<number>.");
        }

        return $u->take($n)->all();
    }

    private function fakeWialon(array $units): void
    {
        Http::fake(fn ($r) => match ($r['svc']) {
            'token/login'       => Http::response(['eid' => 's', 'user' => ['nm' => 'rmb-gps']]),
            'core/search_items' => Http::response(['items' => $units]),
            default             => Http::response(['error' => 0]),
        });
    }

    public function test_the_page_opens_and_the_token_is_saved_encrypted_and_never_shown(): void
    {
        $this->actingAs($this->admin)->get(route('settings.wialon'))->assertOk()->assertSee('GPS (Wialon)');
        $this->actingAs($this->admin)->get(route('settings.home'))->assertOk()->assertSee('GPS (Wialon)');

        $this->actingAs($this->admin)->put(route('settings.wialon.update'), ['group_company_id' => $this->company, 'token' => 'secret-token-123', 'enabled' => 1,
            'silent_minutes' => 7, 'codes' => ['TM' => 'mixer', 'CP' => 'pump', 'PU' => 'ignore']])->assertRedirect();

        $raw = DB::table('wialon_settings')->where('group_company_id', $this->company)->value('token');
        $this->assertNotSame('secret-token-123', $raw, 'the token is stored encrypted');
        $row = WialonSetting::forCompany($this->company);
        $this->assertSame('secret-token-123', $row->token);
        $this->assertTrue($row->enabled);
        $this->assertSame(7, $row->silent_minutes);
        $this->assertSame(['TM' => 'mixer', 'CP' => 'pump'], $row->codeMap());

        $this->actingAs($this->admin)->get(route('settings.wialon'))->assertOk()->assertDontSee('secret-token-123');

        // An empty token field keeps the saved token.
        $this->actingAs($this->admin)->put(route('settings.wialon.update'), ['group_company_id' => $this->company, 'token' => '', 'silent_minutes' => 5])->assertRedirect();
        $this->assertSame('secret-token-123', WialonSetting::forCompany($this->company)->token);
        $this->assertFalse(WialonSetting::forCompany($this->company)->enabled);
    }

    public function test_the_stages_from_gps_switch_and_the_default_radii_are_saved(): void
    {
        $base = ['group_company_id' => $this->company, 'token' => 'tok', 'silent_minutes' => 5];
        $this->actingAs($this->admin)->put(route('settings.wialon.update'), $base + ['auto_stages' => 1, 'plant_radius_m' => 350, 'site_radius_m' => 150])->assertRedirect();
        $s = WialonSetting::forCompany($this->company);
        $this->assertTrue($s->auto_stages);
        $this->assertSame(350, (int) $s->plant_radius_m);
        $this->assertSame(150, (int) $s->site_radius_m);
        $this->actingAs($this->admin)->get(route('settings.wialon', ['group_company_id' => $this->company]))->assertOk()->assertSee('Change stages from the GPS position');

        // Off, and a radius left empty means "use the default".
        $this->actingAs($this->admin)->put(route('settings.wialon.update'), $base + ['plant_radius_m' => '', 'site_radius_m' => ''])->assertRedirect();
        $s = WialonSetting::forCompany($this->company);
        $this->assertFalse($s->auto_stages);
        $this->assertNull($s->plant_radius_m);

        // A radius that is too small is refused.
        $this->actingAs($this->admin)->put(route('settings.wialon.update'), $base + ['plant_radius_m' => 5])->assertSessionHasErrors('plant_radius_m');
    }

    public function test_a_long_units_list_uses_the_apps_pagination_in_a_short_window(): void
    {
        for ($i = 1; $i <= 1200; $i++) {
            WialonUnit::create(['group_company_id' => $this->company, 'wialon_id' => 7000 + $i, 'name' => 'ZZ ' . $i, 'name_key' => 'ZZ-' . $i, 'code' => 'ZZ']);
        }
        $html = $this->actingAs($this->admin)->get(route('settings.wialon', ['group_company_id' => $this->company, 'page' => 12]))->assertOk()->getContent();
        preg_match('/<nav aria-label="Page navigation example">(.*?)<\/nav>/s', $html, $m);
        $this->assertNotEmpty($m, 'the pagination is drawn');
        $this->assertStringNotContainsString('<svg', $m[1], 'the default pagination view draws huge svg arrows');
        $this->assertLessThanOrEqual(11, substr_count($m[1], 'page-item'), 'a window of pages with dots, not every page number');
    }

    public function test_the_default_geofence_radii_are_saved(): void
    {
        $base = ['group_company_id' => $this->company, 'token' => 'tok', 'silent_minutes' => 5];
        $this->actingAs($this->admin)->put(route('settings.wialon.update'), $base + ['plant_radius_m' => 350, 'site_radius_m' => 150])->assertRedirect();
        $s = WialonSetting::forCompany($this->company);
        $this->assertSame(350, (int) $s->plant_radius_m);
        $this->assertSame(150, (int) $s->site_radius_m);
        $this->actingAs($this->admin)->get(route('settings.wialon', ['group_company_id' => $this->company]))->assertOk()->assertSee('Default plant radius (metres)')->assertSee('Default site radius (metres)');

        $this->actingAs($this->admin)->put(route('settings.wialon.update'), $base + ['plant_radius_m' => '', 'site_radius_m' => ''])->assertRedirect();
        $this->assertNull(WialonSetting::forCompany($this->company)->plant_radius_m);
        $this->actingAs($this->admin)->put(route('settings.wialon.update'), $base + ['plant_radius_m' => 5])->assertSessionHasErrors('plant_radius_m');
    }

    public function test_connection_test_and_reading_the_vehicles(): void
    {
        [$a, $b] = $this->mixers(2);
        WialonSetting::create(['group_company_id' => $this->company, 'token' => 't', 'enabled' => true]);
        $this->fakeWialon([['id' => 7001, 'nm' => $a->truck_name], ['id' => 7002, 'nm' => $b->truck_name], ['id' => 7003, 'nm' => 'TM-987654']]);

        // (The page's messages go through php-flasher, which takes them out of the session; the results are checked instead.)
        $this->actingAs($this->admin)->post(route('settings.wialon.test'), ['group_company_id' => $this->company])->assertRedirect();
        Http::assertSent(fn ($r) => $r['svc'] === 'token/login' && $r['params'] === json_encode(['token' => 't', 'fl' => 1]));
        Http::assertSent(fn ($r) => $r['svc'] === 'core/logout');
        $this->actingAs($this->admin)->post(route('settings.wialon.sync'), ['group_company_id' => $this->company])->assertRedirect();
        $this->assertTrue((bool) WialonSetting::forCompany($this->company)->last_sync_ok);

        $this->assertSame(2, WialonUnit::forCompany($this->company)->whereNotNull('vehicle_id')->count());
        $this->assertSame('no_match', WialonUnit::forCompany($this->company)->where('wialon_id', 7003)->value('issue'));
        $this->actingAs($this->admin)->get(route('settings.wialon', ['show' => 'issues']))->assertOk()
            ->assertSee('TM-987654')->assertSee('No mixer or pump has this name');
    }

    public function test_a_unit_is_linked_and_unlinked_by_hand_and_an_unlinked_unit_stays_unlinked(): void
    {
        [$a, $b] = $this->mixers(2);
        WialonSetting::create(['group_company_id' => $this->company, 'token' => 't', 'enabled' => true]);
        $units = [['id' => 7101, 'nm' => $a->truck_name], ['id' => 7102, 'nm' => 'TM-987654']];
        $this->fakeWialon($units);
        $this->actingAs($this->admin)->post(route('settings.wialon.sync'), ['group_company_id' => $this->company]);
        $unit = fn (int $id) => WialonUnit::forCompany($this->company)->where('wialon_id', $id)->first();

        // A flagged unit is linked by hand to a free mixer.
        $this->actingAs($this->admin)->post(route('settings.wialon.link', $unit(7102)->id), ['vehicle' => "mixer:{$b->id}"])->assertRedirect();
        $this->assertSame([$b->id, 'manual', null], [$unit(7102)->vehicle_id, $unit(7102)->link_source, $unit(7102)->issue]);

        // A mixer already linked to another unit is refused.
        $this->actingAs($this->admin)->post(route('settings.wialon.link', $unit(7102)->id), ['vehicle' => "mixer:{$a->id}"])->assertRedirect();
        $this->assertSame($b->id, $unit(7102)->vehicle_id);

        // Unlink the auto-linked unit: a later read does not link it again.
        $this->actingAs($this->admin)->delete(route('settings.wialon.unlink', $unit(7101)->id))->assertRedirect();
        $this->assertNull($unit(7101)->vehicle_id);
        $this->actingAs($this->admin)->post(route('settings.wialon.sync'), ['group_company_id' => $this->company]);
        $this->assertNull($unit(7101)->vehicle_id);
        $this->assertSame('unlinked', $unit(7101)->link_source);
        $this->assertSame($b->id, $unit(7102)->vehicle_id, 'a manual link is kept');
    }

    public function test_a_user_cannot_touch_a_unit_of_a_company_they_do_not_manage(): void
    {
        $other = DB::table('group_companies')->where('id', '!=', $this->company)->value('id');
        if (! $other || $this->admin->access_rights->contains('group_company_id', $other)) {
            $this->markTestSkipped('Needs a company user 1 has no access to.');
        }
        $unit = WialonUnit::create(['group_company_id' => $other, 'wialon_id' => 7201, 'name' => 'TM-1']);

        $this->actingAs($this->admin)->delete(route('settings.wialon.unlink', $unit->id))->assertNotFound();
    }

    public function test_the_automatic_stage_options_are_hidden_while_the_env_switch_is_off(): void
    {
        config(['wialon.auto_stages_enabled' => false]);
        $this->actingAs($this->admin)->get(route('settings.wialon'))->assertOk()
            ->assertSee('Geofences')->assertSee('plant_radius_m', false)->assertSee('site_radius_m', false)
            ->assertDontSee('Change stages from the GPS position')->assertDontSee('Stages that are not updated')
            ->assertDontSee('name="auto_stages"', false)->assertDontSee('name="stage_forward"', false);

        config(['wialon.auto_stages_enabled' => true]);
        $this->actingAs($this->admin)->get(route('settings.wialon'))->assertOk()
            ->assertSee('Change stages from the GPS position')->assertSee('Stages that are not updated');
    }

    public function test_the_automatic_stage_settings_are_not_saved_while_the_env_switch_is_off(): void
    {
        \App\Models\WialonSetting::create(['group_company_id' => $this->company, 'token' => 't', 'enabled' => true, 'auto_stages' => false, 'stage_forward' => false]);
        config(['wialon.auto_stages_enabled' => false]);
        $this->actingAs($this->admin)->put(route('settings.wialon.update'), ['group_company_id' => $this->company, 'enabled' => 1, 'silent_minutes' => 5,
            'auto_stages' => 1, 'stage_forward' => 1, 'tolerance' => ['qc' => 3], 'forecast_auto' => 'count', 'plant_radius_m' => 350, 'site_radius_m' => 250])->assertRedirect();

        $s = \App\Models\WialonSetting::forCompany($this->company);
        $this->assertFalse((bool) $s->auto_stages);
        $this->assertFalse((bool) $s->stage_forward);
        $this->assertNotSame('count', $s->forecast_auto);
        $this->assertSame(350, (int) $s->plant_radius_m, 'the geofence radii are still saved');
        $this->assertSame(250, (int) $s->site_radius_m);
    }
}
