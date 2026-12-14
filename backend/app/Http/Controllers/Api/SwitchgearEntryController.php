<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\IdSequence;
use App\Support\PlaceHoldings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Adding switchgear through the application, one unit per switch code.
 *
 * Like TransformerEntryController, and for the same reason: a switch is
 * an individual piece of plant known in the field by the code on it, and
 * the province already keeps them one row each in `switchgear`.
 * Recording "5 DDLOs" as a count would put them where the switchgear
 * register and the lookups never look.
 *
 * SWITCH CODES MUST BE NEW. A code already in the register is refused
 * and the existing switch is named.
 */
class SwitchgearEntryController extends Controller
{
    /**
     * WHERE THIS DATA COMES FROM AND WHERE IT LANDS
     *
     *   Screen    Assets -> "+ Add assets", with a switchgear type chosen
     *   File      frontend/src/pages/Assets/AddAssetsDialog.jsx
     *   Route     POST /api/network/switchgear
     *
     *   switchgear           one row per PHYSICAL UNIT
     *     switch_code        <- the line's Switch code box
     *     switch_name        <- the line's Name box (blank -> NULL)
     *     nearest_substation <- the line's Nearest substation box (blank -> NULL)
     *     asset_type_id      <- the line's Asset type dropdown
     *     csc_id             <- the CSC dropdown
     *     remarks            <- the form footer, shared by every line
     *     status             <- fixed ACTIVE
     *     source_file        <- fixed 'dashboard-entry'
     *
     * The table has no condition or install date column, so the form's
     * values for those are not stored for switchgear.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'csc_id'  => ['required', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'remarks' => ['nullable', 'string', 'max:500'],

            'switchgear'                      => ['required', 'array', 'min:1', 'max:20'],
            'switchgear.*.asset_type_id'      => ['required', 'string', 'max:12', Rule::exists('asset_types', 'asset_type_id')],
            'switchgear.*.switch_code'        => ['required', 'string', 'max:30'],
            'switchgear.*.switch_name'        => ['nullable', 'string', 'max:200'],
            'switchgear.*.nearest_substation' => ['nullable', 'string', 'max:120'],
        ], [
            'switchgear.*.switch_code.required' => 'Every switch needs its switch code.',
        ]);

        $types = DB::table('asset_types as t')
            ->join('asset_categories as c', 'c.category_id', '=', 't.category_id')
            ->where('c.category_code', 'SWITCHGEAR')
            ->get(['t.asset_type_id', 't.type_name'])
            ->keyBy('asset_type_id');

        $items = collect($data['switchgear'])->map(fn ($s) => [
            'asset_type_id'      => (string) $s['asset_type_id'],
            'switch_code'        => trim($s['switch_code']),
            'switch_name'        => trim($s['switch_name'] ?? '') ?: null,
            'nearest_substation' => trim($s['nearest_substation'] ?? '') ?: null,
        ]);

        foreach ($items as $i => $item) {
            if (! isset($types[$item['asset_type_id']])) {
                return $this->refuse('Line ' . ($i + 1) . ' is not a switchgear type.');
            }
        }

        /* ------------------------------------- switch codes must be new */

        $codes = $items->map(fn ($s) => mb_strtoupper($s['switch_code']));
        if ($codes->duplicates()->isNotEmpty()) {
            return $this->refuse('The same switch code is entered twice: ' . $items[$codes->duplicates()->keys()->first()]['switch_code'] . '.');
        }

        // switch_code is unique under a case-insensitive collation, so
        // this finds "bdl-ar-003" when "BDL-AR-003" is recorded.
        $hit = DB::table('switchgear')
            ->whereIn('switch_code', $items->pluck('switch_code'))
            ->first(['switchgear_id', 'switch_code', 'nearest_substation']);

        if ($hit) {
            $where = $hit->nearest_substation ? ", near {$hit->nearest_substation}" : '';
            return $this->refuse("Switch code {$hit->switch_code} is already recorded{$where} (record {$hit->switchgear_id}).");
        }

        $place  = PlaceHoldings::place((string) $data['csc_id']);
        $userId = $request->user()?->getKey();

        $saved = DB::transaction(function () use ($items, $types, $place, $data, $userId) {
            $written = [];

            foreach ($items as $item) {
                $id = IdSequence::next('switchgear');

                $row = [
                    'switchgear_id' => $id,
                    'csc_id'        => $place->csc_id,
                    'status'        => 'ACTIVE',
                    'remarks'       => $data['remarks'] ?? null,
                    'source_file'   => 'dashboard-entry',
                ] + $item;

                DB::table('switchgear')->insert($row);

                // switchgear has no audit trigger, so the History screen
                // is told here.
                DB::table('audit_log')->insert([
                    'table_name' => 'switchgear',
                    'record_id'  => $id,
                    'action'     => 'INSERT',
                    'changed_by' => $userId,
                    'new_values' => json_encode($row),
                ]);

                $written[] = [
                    'switchgear_id'      => $id,
                    'asset_type_id'      => $item['asset_type_id'],
                    'type_name'          => $types[$item['asset_type_id']]->type_name,
                    'category_name'      => 'Switchgear',
                    'quantity'           => 1.0,
                    'unit_of_measure'    => 'nos',
                    'switch_code'        => $item['switch_code'],
                    'nearest_substation' => $item['nearest_substation'],
                ];
            }

            return $written;
        });

        return response()->json([
            'message' => count($saved) === 1
                ? "Switch {$saved[0]['switch_code']} saved to {$place->csc_name} CSC."
                : count($saved) . " switches saved to {$place->csc_name} CSC.",

            'place' => [
                'csc_id'        => (string) $place->csc_id,
                'csc_code'      => $place->csc_code,
                'csc_name'      => $place->csc_name,
                'area_id'       => (string) $place->area_id,
                'area_name'     => $place->area_name,
                'province_name' => $place->province_name,
            ],

            'added'        => $saved,
            'added_totals' => [['unit_of_measure' => 'nos', 'quantity' => (float) count($saved)]],

            'place_totals'     => PlaceHoldings::totals((string) $place->csc_id),
            'place_categories' => PlaceHoldings::categories((string) $place->csc_id),
        ], 201);
    }

    private function refuse(string $message)
    {
        return response()->json(['message' => $message], 422);
    }
}
