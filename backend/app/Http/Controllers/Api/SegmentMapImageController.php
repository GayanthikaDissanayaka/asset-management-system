<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SegmentMapImageController extends Controller
{
    private const MAX_IMAGES = 17;
    private const MAX_FILE_KB = 5120;

    public function index(Request $request)
    {
        return response()->json(
            DB::table('segment_map_images')
                ->orderBy('map_image_id')
                ->get()
                ->map(fn ($image) => $this->present($image, $request))
        );
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:' . self::MAX_IMAGES],
            'images.*' => [
                'required',
                'file',
                'mimetypes:image/jpeg,image/png,image/webp,application/pdf',
                'max:' . self::MAX_FILE_KB,
            ],
        ]);

        $storedPaths = [];
        try {
            $created = DB::transaction(function () use ($validated, $request, &$storedPaths) {
                $currentCount = DB::table('segment_map_images')
                    ->lockForUpdate()
                    ->count();

                if ($currentCount + count($validated['images']) > self::MAX_IMAGES) {
                    throw ValidationException::withMessages([
                        'images' => ['You can store up to 17 map images. Delete an image before adding another.'],
                    ]);
                }

                $rows = [];
                foreach ($validated['images'] as $file) {
                    $extension = match ($file->getMimeType()) {
                        'image/jpeg' => 'jpg',
                        'image/png' => 'png',
                        'image/webp' => 'webp',
                        'application/pdf' => 'pdf',
                        default => throw ValidationException::withMessages([
                            'images' => ['Only JPG, PNG, WebP, and PDF map files are allowed.'],
                        ]),
                    };

                    $path = $file->storePubliclyAs(
                        'segment-maps',
                        Str::uuid() . '.' . $extension,
                        'public'
                    );

                    if ($path === false) {
                        throw new RuntimeException('The map image could not be saved to storage.');
                    }

                    $storedPaths[] = $path;
                    $id = DB::table('segment_map_images')->insertGetId([
                        'file_path' => $path,
                        'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                        'mime_type' => $file->getMimeType(),
                        'file_size' => $file->getSize(),
                        'uploaded_by' => $request->user()?->getAuthIdentifier(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $rows[] = DB::table('segment_map_images')
                        ->where('map_image_id', $id)
                        ->first();
                }

                return $rows;
            });
        } catch (Throwable $exception) {
            foreach ($storedPaths as $path) {
                Storage::disk('public')->delete($path);
            }

            throw $exception;
        }

        return response()->json(
            collect($created)->map(fn ($image) => $this->present($image, $request)),
            201
        );
    }

    public function destroy(string $image)
    {
        $record = DB::table('segment_map_images')
            ->where('map_image_id', $image)
            ->first();

        if (!$record) {
            return response()->json(['message' => 'Map image not found.'], 404);
        }

        $disk = Storage::disk('public');
        if ($disk->exists($record->file_path) && !$disk->delete($record->file_path)) {
            throw new RuntimeException('The map image file could not be deleted.');
        }

        DB::table('segment_map_images')
            ->where('map_image_id', $image)
            ->delete();

        return response()->json(['message' => 'Map image deleted.']);
    }

    private function present(object $image, Request $request): array
    {
        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $image->file_path)));

        return [
            'id' => (int) $image->map_image_id,
            'name' => $image->original_name,
            'mime_type' => $image->mime_type,
            'size' => (int) $image->file_size,
            'url' => rtrim($request->getSchemeAndHttpHost(), '/') . '/storage/' . $encodedPath,
            'created_at' => $image->created_at,
        ];
    }
}
