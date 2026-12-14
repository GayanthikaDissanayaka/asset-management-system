<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Sends a map sheet file through the API, so the PDF viewer can read it
 * with the same login and CORS settings as every other API call.
 *
 * routes/api.php  (same group / middleware as the /network/map-images routes):
 *   use App\Http\Controllers\Api\SegmentMapFileController;
 *   Route::get('/network/map-images/{id}/file', [SegmentMapFileController::class, 'show']);
 */
class SegmentMapFileController extends Controller
{
    public function show(string $id)
    {
        $row = DB::table('segment_map_images')->where('map_image_id', $id)->first();
        abort_if(! $row, 404);

        // Change 'public' if SegmentMapImageController stores the files on another disk.
        $disk = Storage::disk('public');
        abort_unless($disk->exists($row->file_path), 404);

        return response($disk->get($row->file_path), 200, [
            'Content-Type'        => $row->mime_type,
            'Content-Disposition' => 'inline; filename="' . addslashes($row->original_name) . '"',
            'Cache-Control'       => 'private, max-age=3600',
        ]);
    }
}