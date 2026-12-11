<?php

namespace App\Http\Controllers;

use App\Models\Zone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ZoneController extends Controller
{
    public function index(): Response
    {
        $zones = Zone::query()
            ->orderBy('delivery_day')
            ->orderBy('zone_name')
            ->get();

        return Inertia::render('admin/zones', [
            'zones' => $zones,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'zone_name' => ['required', 'string', 'max:255', Rule::unique('iomdms.zones', 'zone_name')],
            'delivery_day' => ['required', 'integer', 'between:1,7'],
        ]);

        Zone::create($validated);

        return back();
    }

    public function update(Request $request, Zone $zone): RedirectResponse
    {
        $validated = $request->validate([
            'zone_name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('iomdms.zones', 'zone_name')->ignore($zone->zone_id, 'zone_id'),
            ],
            'delivery_day' => ['required', 'integer', 'between:1,7'],
        ]);

        $zone->update($validated);

        return back();
    }

    public function destroy(Zone $zone): RedirectResponse
    {
        $zone->delete();

        return back();
    }
}
