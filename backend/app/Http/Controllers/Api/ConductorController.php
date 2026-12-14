<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AssetRegister;
use App\Support\UserDataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Kilometres of each line conductor type, per area or per CSC.
 *
 * A conductor type is an asset type whose parent is the "MV Line" group
 * (Copper, Weasel, Raccoon, Lynx, Zebra) or, with line=lv, the "LV Line"
 * group (Fly, ABC). The tree is read from asset_types.parent_type_id, so
 * a conductor added to the catalogue appears here without a code change.
 *
 * Read from AssetRegister, the base every Assets and Reports figure uses,
 * so these kilometres are the ones the custom report shows for the same
 * place and types. AssetRegister already counts each line once: ACTIVE
 * assets rows, plus power_lines rows that are not copies of one.
 *
 * Kilometres only. Every write path takes the unit from asset_types,
 * where these types are km; anything recorded in another unit is
 * reported apart under other_units rather than added in.
 *
 * The same figures as the database view in
 * database/sql/create_conductor_view.sql.
 */
class ConductorController extends Controller
{
    /** line=... => the group's type_code in asset_types. */
    private const LINES = [
        'mv' => 'LN_MV',
        'lv' => 'LN_LV',
    ];

    public function summary(Request $request)
    {
        $v = $request->validate([
            'level'   => ['nullable', Rule::in(['area', 'csc'])],
            'area_id' => ['nullable', 'string', 'max:12', Rule::exists('areas', 'area_id')],
            'csc_id'  => ['nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'line'    => ['nullable', Rule::in(array_keys(self::LINES))],
        ]);

        // Within an area or a CSC the useful breakdown is by CSC; across
        // the province it is by area.
        $level = $v['level'] ?? (($v['area_id'] ?? null) || ($v['csc_id'] ?? null) ? 'csc' : 'area');

        $line = DB::table('asset_types')
            ->where('type_code', self::LINES[$v['line'] ?? 'mv'])
            ->first(['asset_type_id', 'type_code', 'type_name']);
        abort_if(! $line, 404, 'That line group is not in the asset catalogue.');

        $types = DB::table('asset_types')
            ->where('parent_type_id', $line->asset_type_id)
            ->orderBy('display_order')
            ->orderBy('asset_type_id')
            ->get(['asset_type_id', 'type_code', 'type_name', 'unit_of_measure']);
        $typeIds = $types->pluck('asset_type_id')->all() ?: ['-'];

        $base = function () use ($typeIds, $v, $request) {
            $query = AssetRegister::query()
                ->whereIn('asset_type_id', $typeIds);
            UserDataScope::constrainPlace($query, $request->user(), 'area_id', 'csc_id');

            return $query
                ->when($v['area_id'] ?? null, fn ($q, $id) => $q->where('area_id', $id))
                ->when($v['csc_id'] ?? null, fn ($q, $id) => $q->where('csc_id', $id));
        };

        [$id, $code, $name] = $level === 'area'
            ? ['area_id', 'area_code', 'area_name']
            : ['csc_id', 'csc_code', 'csc_name'];
        $placeColumns = array_values(array_unique([$id, $code, $name, 'area_id', 'area_name']));

        $rows = $base()
            ->where('unit_of_measure', 'km')
            ->select(array_merge($placeColumns, ['asset_type_id']))
            ->selectRaw('SUM(quantity) AS km')
            ->selectRaw('COUNT(*) AS records')
            // One segment can carry several lines of one type; count it once.
            ->selectRaw("COUNT(DISTINCT CASE WHEN attached_to = 'Segment' THEN attached_ref END) AS segments")
            ->groupBy(array_merge($placeColumns, ['asset_type_id']))
            ->get();

        $places = $rows
            ->groupBy(fn ($r) => (string) ($r->{$id} ?? ''))
            ->map(function ($group, $key) use ($id, $code, $name) {
                $first = $group->first();

                return [
                    'place_id'   => $key === '' ? null : $key,
                    'place_code' => $first->{$code},
                    'place_name' => $first->{$name} ?? 'Not recorded',
                    'area_id'    => $first->area_id !== null ? (string) $first->area_id : null,
                    'area_name'  => $first->area_name,
                    'km'         => round((float) $group->sum('km'), 3),
                    'records'    => (int) $group->sum('records'),
                    'segments'   => (int) $group->sum('segments'),
                    // asset_type_id => km, only for types held here.
                    'by_type'    => $group
                        ->mapWithKeys(fn ($r) => [(string) $r->asset_type_id => round((float) $r->km, 3)])
                        ->all(),
                ];
            })
            ->sortByDesc('km')
            ->values();

        $byType = $rows->groupBy(fn ($r) => (string) $r->asset_type_id);

        // Every type of the line, held or not, in catalogue order: the
        // order is what keeps each type's colour the same in every chart.
        $typeTotals = $types->map(function ($t) use ($byType) {
            $held = $byType->get((string) $t->asset_type_id, collect());

            return [
                'asset_type_id'   => (string) $t->asset_type_id,
                'type_code'       => $t->type_code,
                'type_name'       => $t->type_name,
                'unit_of_measure' => 'km',
                'km'              => round((float) $held->sum('km'), 3),
                'records'         => (int) $held->sum('records'),
                'segments'        => (int) $held->sum('segments'),
            ];
        })->values();

        return response()->json([
            'line'    => ['code' => $line->type_code, 'name' => $line->type_name],
            'level'   => $level,
            'filters' => [
                'area_id' => $v['area_id'] ?? null,
                'csc_id'  => $v['csc_id'] ?? null,
            ],
            'types'   => $typeTotals,
            'places'  => $places,

            // Per unit, never one number. Only km is charted.
            'totals' => [[
                'unit_of_measure' => 'km',
                'quantity'        => round((float) $rows->sum('km'), 3),
                'records'         => (int) $rows->sum('records'),
            ]],
            'other_units' => $base()
                ->where('unit_of_measure', '<>', 'km')
                ->select('unit_of_measure')
                ->selectRaw('SUM(quantity) AS quantity')
                ->selectRaw('COUNT(*) AS records')
                ->groupBy('unit_of_measure')
                ->get(),
        ]);
    }
}
