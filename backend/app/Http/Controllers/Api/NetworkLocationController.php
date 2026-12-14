<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\IdSequence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NetworkLocationController extends Controller
{
    public function storeArea(Request $request)
    {
        $data = $request->validate([
            'province_id' => ['required', 'string', 'max:12', Rule::exists('provinces', 'province_id')],
            'area_code' => ['required', 'string', 'max:10', Rule::unique('areas', 'area_code')],
            'area_name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('areas', 'area_name')->where(
                    fn ($query) => $query->where('province_id', $request->input('province_id'))
                ),
            ],
        ]);
        $data['area_code'] = strtoupper(trim($data['area_code']));
        $data['area_name'] = trim($data['area_name']);

        $area = DB::transaction(function () use ($data) {
            DB::table('provinces')
                ->where('province_id', $data['province_id'])
                ->lockForUpdate()
                ->first();

            $areaNo = (int) DB::table('areas')
                ->where('province_id', $data['province_id'])
                ->max('area_no') + 1;

            if ($areaNo > 255) {
                throw ValidationException::withMessages([
                    'area_name' => 'This province has reached the maximum number of areas.',
                ]);
            }

            $areaId = IdSequence::next('areas');
            DB::table('areas')->insert([
                'area_id' => $areaId,
                'province_id' => $data['province_id'],
                'area_no' => $areaNo,
                'area_code' => $data['area_code'],
                'area_name' => $data['area_name'],
            ]);

            return [
                'area_id' => $areaId,
                'province_id' => $data['province_id'],
                'area_no' => $areaNo,
                'area_code' => $data['area_code'],
                'area_name' => $data['area_name'],
            ];
        });

        return response()->json([
            'message' => "{$area['area_name']} area added.",
            'area' => $area,
        ], 201);
    }

    public function storeCsc(Request $request)
    {
        $data = $request->validate([
            'area_id' => ['required', 'string', 'max:12', Rule::exists('areas', 'area_id')],
            'csc_code' => ['required', 'string', 'max:15', Rule::unique('csc_depots', 'csc_code')],
            'csc_name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('csc_depots', 'csc_name')->where(
                    fn ($query) => $query->where('area_id', $request->input('area_id'))
                ),
            ],
            'page_no' => ['nullable', 'string', 'max:10'],
        ]);
        $data['csc_code'] = strtoupper(trim($data['csc_code']));
        $data['csc_name'] = trim($data['csc_name']);

        $csc = DB::transaction(function () use ($data) {
            $cscId = IdSequence::next('csc_depots');
            $csc = [
                'csc_id' => $cscId,
                'area_id' => $data['area_id'],
                'csc_code' => $data['csc_code'],
                'csc_name' => $data['csc_name'],
                'depot_type' => 'CSC',
                'page_no' => isset($data['page_no']) ? trim($data['page_no']) : null,
            ];
            DB::table('csc_depots')->insert($csc);

            return $csc;
        });

        return response()->json([
            'message' => "{$csc['csc_name']} CSC added.",
            'csc' => $csc,
        ], 201);
    }
}
