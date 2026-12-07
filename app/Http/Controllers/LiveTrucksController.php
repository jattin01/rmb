<?php

namespace App\Http\Controllers;

use App\Helpers\ConstantHelper;
use App\Models\GroupCompany;
use App\Services\Wialon\LiveTrucks;
use Illuminate\Http\Request;

/**
 * Live Trucks: every mixer and pump of the company that has a Wialon unit, on one map, with the plants and the sites
 * of the orders on a trip. The page polls the JSON feed.
 */
class LiveTrucksController extends Controller
{
    /** The companies the user may see. */
    private function companies()
    {
        $ids = auth()->user()->access_rights->pluck('group_company_id');

        return GroupCompany::select('id', 'comp_name')->whereIn('id', $ids)->where('status', ConstantHelper::ACTIVE)->orderBy('comp_name')->get();
    }

    private function companyId(Request $request): ?int
    {
        $companies = $this->companies();
        $want = (int) $request->input('group_company_id');

        return $companies->contains('id', $want) ? $want : ($companies->first()->id ?? null);
    }

    public function index(Request $request)
    {
        $companyId = $this->companyId($request);
        abort_unless($companyId, 403);

        return view('components.live_trucks.index', [
            'companies' => $this->companies(), 'companyId' => $companyId,
            'data' => app(LiveTrucks::class)->forCompany($companyId),
        ]);
    }

    public function feed(Request $request)
    {
        $companyId = $this->companyId($request);
        abort_unless($companyId, 403);

        return response()->json(app(LiveTrucks::class)->forCompany($companyId));
    }
}
