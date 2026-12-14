<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SegmentMapPointController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['segment_no' => ['required', 'string', 'max:30']]);

        $rows = DB::table('segment_map_points')
            ->where('segment_no', $request->query('segment_no'))
            ->orderBy('point_id')
            ->get();

        return response()->json($rows);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'segment_no'   => ['required', 'string', 'max:30'],
            'map_image_id' => ['required', 'string', 'max:64'],
            'page_no'      => ['nullable', 'integer', 'min:1', 'max:500'],
            'x_pct'        => ['required', 'numeric', 'between:0,100'],
            'y_pct'        => ['required', 'numeric', 'between:0,100'],
            'label'        => ['nullable', 'string', 'max:100'],
        ]);

        // MAIN rows live in segments, SUB rows in sub_segments.
        if (DB::table('segments')->where('segment_no', $data['segment_no'])->exists()) {
            $type = 'MAIN';
        } elseif (DB::table('sub_segments')->where('segment_no', $data['segment_no'])->exists()) {
            $type = 'SUB';
        } else {
            return response()->json(['message' => 'Unknown segment number.'], 422);
        }

        $id = DB::table('segment_map_points')->insertGetId([
            'segment_no'   => $data['segment_no'],
            'segment_type' => $type,
            'map_image_id' => $data['map_image_id'],
            'page_no'      => $data['page_no'] ?? 1,
            'x_pct'        => $data['x_pct'],
            'y_pct'        => $data['y_pct'],
            'label'        => $data['label'] ?? null,
            'created_by'   => substr((string) optional($request->user())->getKey(), 0, 12) ?: null,
        ], 'point_id');

        return response()->json(DB::table('segment_map_points')->where('point_id', $id)->first(), 201);
    }

    public function destroy(int $point): JsonResponse
    {
        DB::table('segment_map_points')->where('point_id', $point)->delete();

        return response()->json(['message' => 'Marker removed.']);
    }
}