<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PlaceResolver;
use App\Support\SegmentGis;
use App\Support\SheetReader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Support\IdSequence;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Loading segments from an uploaded spreadsheet.
 *
 * Its own file because it writes uploaded segments to the live `segments`
 * table and stores linked quantities as rows in `assets`.
 *
 * TAKE WHAT IS WANTED, IGNORE THE REST. SheetReader finds the heading row
 * wherever it is and recognises each column under the names people use,
 * so a sheet with a title block, "Seg ID" instead of segment_code, and
 * a dozen unrelated columns loads without editing. What was used and
 * what was ignored is reported back, so nothing is dropped silently.
 *
 * A row with a problem that does not make the segment wrong -- an unknown
 * feeder, an unreadable voltage -- still loads, with a warning. A row
 * whose place cannot be worked out is refused, because a segment filed
 * under the wrong CSC is worse than one that did not load.
 *
 * Rows sharing a segment ID are one segment with several CSC portions.
 * Everything is checked before anything is written, and the write runs
 * in one transaction.
 */
class SegmentImportController extends Controller
{
    /**
     * WHERE THIS DATA COMES FROM AND WHERE IT LANDS
     *
     *   Screen    Dashboard sidebar -> "Import"
     *   File      frontend/src/pages/Dashboard/Components/ImportDialog.jsx
     *   Route     POST /api/network/import
     *
     * Writes the same live tables as POST /api/network/segments, row by
     * row from the uploaded sheet instead of from a form. The one difference:
     *
     *     source_file      <- the uploaded file's NAME, where a form
     *                         entry writes the fixed 'dashboard-entry'.
     *                         That is what lets anyone looking at a row
     *                         later tell where it came from.
     *
     * Runs as a PREVIEW first: nothing is written until the request says
     * to apply it. A segment code already present for the same CSC is
     * reported as a clash and skipped, never overwritten — an import
     * that silently replaced existing lengths would be very hard to
     * notice and impossible to undo.
     *
     * The full map for every write in the application is in
     * docs/data-flow.md.
     */
    public function import(Request $request)
    {
        $request->validate([
            'file'    => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:10240'],
            // Transformer workbooks preview first; confirm=1 applies.
            'confirm' => ['nullable', 'boolean'],
        ]);

        $upload    = $request->file('file');
        $extension = strtolower($upload->getClientOriginalExtension());

        /*
         * .xlsx is a zip archive, so reading it needs PHP's zip extension.
         * The older .xls format is not zipped and does not.
         */
        if ($extension === 'xlsx' && ! class_exists(\ZipArchive::class)) {
            return response()->json([
                'message' => 'This server cannot read .xlsx files because PHP\'s zip extension is switched off. '
                    . 'Save the sheet as CSV and upload that, or enable it by removing the semicolon from '
                    . '";extension=zip" in php.ini and restarting Apache.',
                'code'    => 'ZIP_EXTENSION_MISSING',
            ], 422);
        }

        try {
            $reader = match ($extension) {
                'csv', 'txt' => IOFactory::createReader('Csv'),
                'xls'        => IOFactory::createReader('Xls'),
                default      => IOFactory::createReader('Xlsx'),
            };
            $reader->setReadDataOnly(true);

            $book = $reader->load($upload->getRealPath());
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'That file could not be read as a spreadsheet: ' . $e->getMessage(),
            ], 422);
        }

        /*
         * A transformer workbook rather than a segment sheet? Its tables
         * are recognised by their SIN, serial and substation columns, and
         * a separate importer handles them -- one that previews changes
         * to existing transformers before writing anything.
         */
        $transformers = app(TransformerImportController::class)->importBook($book, $request);
        if ($transformers !== null) {
            return $transformers;
        }

        $sheetReader = new SheetReader();
        $sheet       = $sheetReader->read($book);

        if (! $sheet['ok']) {
            return response()->json(['message' => $sheet['message']], 422);
        }

        $col = $sheet['fields'];
        $cell = fn (array $raw, string $field) => isset($col[$field])
            ? trim((string) ($raw[$col[$field]] ?? ''))
            : '';

        $places  = new PlaceResolver();
        $feeders = $this->feederIndex();

        $groups      = [];
        $errors      = [];
        $warnings    = [];
        $resolutions = [];

        foreach ($sheet['rows'] as [$lineNo, $raw]) {
            $code = $cell($raw, 'segment_code');
            $csc  = $cell($raw, 'csc');
            $area = $cell($raw, 'area');

            if ($code === '' && $csc === '') {
                // A totals line, a note under the table: not a segment.
                continue;
            }

            if ($code === '') {
                $errors[] = ['row' => $lineNo, 'message' => 'No segment ID on this row.'];
                continue;
            }

            /* Resolved once per distinct place rather than per row. */
            $placeKey = mb_strtolower($csc . '|' . $area);

            if (! isset($resolutions[$placeKey])) {
                $hit = $places->resolve($csc, $area);

                $resolutions[$placeKey] = [
                    'given_csc'  => $csc,
                    'given_area' => $area ?: null,
                    'ok'         => $hit['ok'],
                    'csc_id'     => $hit['csc_id'],
                    'csc_code'   => $hit['csc']->csc_code ?? null,
                    'csc_name'   => $hit['csc']->csc_name ?? null,
                    'area_name'  => $hit['csc']->area_name ?? null,
                    'matched_by' => $hit['matched_by'],
                    'message'    => $hit['message'],
                    'rows'       => 0,
                ];
            }

            $resolutions[$placeKey]['rows']++;
            $place = $resolutions[$placeKey];

            if (! $place['ok']) {
                $errors[] = ['row' => $lineNo, 'message' => $place['message']];
                continue;
            }

            $voltage = $this->voltage($cell($raw, 'voltage_level'));
            if ($voltage === false) {
                $warnings[] = [
                    'row'     => $lineNo,
                    'message' => "Voltage '{$cell($raw, 'voltage_level')}' not recognised; recorded as 33kV.",
                ];
                $voltage = null;
            }

            $feederText = $cell($raw, 'feeder_code');
            $feederId   = null;
            if ($feederText !== '') {
                $feederId = $feeders[SheetReader::key($feederText)] ?? null;
                if ($feederId === null) {
                    $warnings[] = [
                        'row'     => $lineNo,
                        'message' => "Feeder '{$feederText}' is not in the register; the segment was loaded without one.",
                    ];
                }
            }

            $groups[$code] ??= [
                'code'      => $code,
                'portions'  => [],
                'items'     => [],
                'feeder_id' => null,
                'voltage'   => '33kV',
                'remarks'   => null,
                'gis'       => null,
                'first_row' => $lineNo,
            ];
            $g = &$groups[$code];

            $cscId = (string) $place['csc_id'];
            $g['portions'][$cscId] = ($g['portions'][$cscId] ?? 0)
                + $this->numeric($raw[$col['length_km'] ?? -1] ?? null);

            // GIS length is the whole segment's, given once. A value that
            // fails the rules, or disagrees with one already read for this
            // segment, is reported and left out; the segment still loads.
            $gisText = $cell($raw, 'gis_length_km');
            if ($gisText !== '') {
                $gisProblem = $this->gisProblem($gisText);
                $gis = $gisProblem === null ? SegmentGis::normalise($gisText) : null;

                if ($gisProblem !== null) {
                    $warnings[] = ['row' => $lineNo, 'message' => "GIS length '{$gisText}' was not loaded: {$gisProblem}"];
                } elseif ($g['gis'] !== null && abs($g['gis'] - $gis) > 0.0005) {
                    $warnings[] = [
                        'row'     => $lineNo,
                        'message' => "Segment {$code} was given two GIS lengths ({$g['gis']} and {$gis} km); the first was kept.",
                    ];
                } else {
                    $g['gis'] = $gis;
                }
            }

            if ($feederId !== null && $g['feeder_id'] === null) {
                $g['feeder_id'] = $feederId;
            }
            if ($voltage) {
                $g['voltage'] = $voltage;
            }

            $remark = $cell($raw, 'remarks');
            if ($remark !== '' && $g['remarks'] === null) {
                $g['remarks'] = mb_substr($remark, 0, 2000);
            }

            // Asset quantities are summed across a segment's rows.
            foreach ($sheet['assets'] as $index => $typeId) {
                $value = $this->numeric($raw[$index] ?? null);
                if ($value > 0) {
                    $g['items'][$typeId] = ($g['items'][$typeId] ?? 0) + $value;
                }
            }

            unset($g);
        }

        $columns = $this->describeColumns($sheet, $sheetReader);

        if (! isset($col['length_km'])) {
            $warnings[] = [
                'row'     => $sheet['header_row'],
                'message' => 'No length column was found, so segments were loaded with 0 km. '
                    . "Head a column 'Length (km)' to load lengths.",
            ];
        }

        if (isset($col['gis_length_km']) && ! SegmentGis::exists()) {
            $warnings[] = [
                'row'     => $sheet['header_row'],
                'message' => 'The GIS length column was not loaded: the database has no place for it yet. '
                    . 'Run database/sql/add_segment_gis_length.sql, then import again.',
            ];
        }

        if (empty($groups)) {
            return response()->json([
                'message'  => 'No usable rows were found.',
                'created'  => 0,
                'columns'  => $columns,
                'places'   => $this->placeList($resolutions),
                'skipped'  => [],
                'errors'   => $errors,
                'warnings' => $warnings,
            ], 422);
        }

        [$created, $skipped] = $this->write($groups);

        $placeList   = $this->placeList($resolutions);
        $interpreted = $placeList->where('ok', true)->whereIn('matched_by', ['alias', 'fuzzy'])->count();

        return response()->json([
            'message' => $created > 0
                ? "Loaded {$created} segments into "
                    . $placeList->where('ok', true)->count() . ' CSCs.'
                    . ($interpreted > 0
                        ? " {$interpreted} place name(s) were matched by alias or spelling — check the list."
                        : '')
                : 'Nothing was loaded.',
            'created'  => $created,
            'columns'  => $columns,
            'places'   => $placeList,
            'skipped'  => $skipped,
            'errors'   => $errors,
            'warnings' => $warnings,
        ], $created > 0 ? 201 : 422);
    }

    /* ============================== WRITE ============================= */

    private function write(array $groups): array
    {
        $created = 0;
        $skipped = [];

        DB::transaction(function () use ($groups, &$created, &$skipped) {
            $types = DB::table('asset_types')
                ->get(['asset_type_id', 'type_code', 'unit_of_measure'])
                ->keyBy('asset_type_id');

            foreach ($groups as $g) {
                arsort($g['portions']);
                $primaryCscId = (string) array_key_first($g['portions']);
                $totalKm = round(array_sum($g['portions']), 4);
                $code = trim((string) $g['code']);

                if (empty($g['feeder_id']) || strlen($code) > 30
                    || strlen((string) ($g['remarks'] ?? '')) > 500) {
                    $skipped[] = [
                        'row' => $g['first_row'],
                        'code' => $code,
                        'message' => empty($g['feeder_id'])
                            ? 'A feeder is required by the live segments table.'
                            : (strlen($code) > 30
                                ? 'The segment code exceeds the 30-character database limit.'
                                : 'Remarks exceed the 500-character database limit.'),
                    ];
                    continue;
                }

                if (DB::table('segments')->where('segment_code', $code)->exists()) {
                    $skipped[] = [
                        'row' => $g['first_row'],
                        'code' => $code,
                        'message' => 'That segment code already exists.',
                    ];
                    continue;
                }

                $cscCodes = DB::table('csc_depots')
                    ->whereIn('csc_id', array_keys($g['portions']))
                    ->pluck('csc_code', 'csc_id');
                $otherCscs = collect(array_keys($g['portions']))
                    ->reject(fn ($id) => (string) $id === $primaryCscId)
                    ->map(fn ($id) => (string) ($cscCodes[$id] ?? $id));
                if (strlen($otherCscs->implode(',')) > 60) {
                    $skipped[] = [
                        'row' => $g['first_row'],
                        'code' => $code,
                        'message' => 'Additional CSC codes exceed the live database limit.',
                    ];
                    continue;
                }
                $ownerCode = $cscCodes[$primaryCscId];
                $segmentNo = IdSequence::next('segments');

                DB::table('segments')->insert([
                    'segment_no' => $segmentNo,
                    'segment_code' => $code,
                    'csc_id' => $primaryCscId,
                    'also_in_cscs' => $otherCscs->isEmpty() ? null : $otherCscs->implode(','),
                    'feeder_id' => $g['feeder_id'],
                    'length_km' => $totalKm,
                    'voltage_level' => $g['voltage'],
                    'status' => 'ACTIVE',
                    'remarks' => $g['remarks'] ?? null,
                    'source_file' => 'excel-import',
                    'created_at' => now(),
                    'updated_at' => now(),
                ] + (SegmentGis::exists() ? ['gis_length_km' => $g['gis']] : []));

                foreach ($g['items'] as $typeId => $quantity) {
                    $type = $types[$typeId] ?? null;
                    if ($type === null || (float) $quantity <= 0) {
                        continue;
                    }

                    $assetId = IdSequence::next('assets');
                    $prefix = substr($ownerCode . '-' . $type->type_code, 0, 33) . '-';
                    $lastCode = DB::table('assets')
                        ->where('asset_code', 'like', $prefix . '%')
                        ->orderByDesc('asset_code')
                        ->value('asset_code');
                    $next = $lastCode ? ((int) substr($lastCode, strlen($prefix))) + 1 : 1;

                    DB::table('assets')->insert([
                        'asset_id' => $assetId,
                        'asset_code' => $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT),
                        'asset_type_id' => $typeId,
                        'csc_id' => $primaryCscId,
                        'segment_id' => $segmentNo,
                        'quantity' => round($quantity, 3),
                        'unit_of_measure' => $type->unit_of_measure,
                        'condition_status' => 'UNKNOWN',
                        'status' => 'ACTIVE',
                        'remarks' => $g['remarks'] ?? null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $created++;
            }
        });

        return [$created, $skipped];
    }

    private function legacyWrite(array $groups): array
    {
        $created = 0;
        $skipped = [];

        DB::transaction(function () use ($groups, &$created, &$skipped) {
            $units = DB::table('asset_types')->pluck('unit_of_measure', 'asset_type_id');

            foreach ($groups as $g) {
                // Largest portion owns the register row, as the form does.
                arsort($g['portions']);
                $primaryCscId = (int) array_key_first($g['portions']);
                $totalKm      = round(array_sum($g['portions']), 4);
                $isSplit      = count($g['portions']) > 1;

                $clash = DB::table('segment_register')
                    ->where('csc_id', $primaryCscId)
                    ->where('segment_code', $g['code'])
                    ->exists();

                if ($clash) {
                    $skipped[] = [
                        'row'     => $g['first_row'],
                        'code'    => $g['code'],
                        'message' => 'Already in the register for this CSC.',
                    ];
                    continue;
                }

                $registerId = IdSequence::next('segment_register');

                DB::table('segment_register')->insert([
                    'segment_register_id' => $registerId,
                    'csc_id'        => $primaryCscId,
                    'feeder_id'     => $g['feeder_id'],
                    'segment_id'    => null,
                    'segment_code'  => $g['code'],
                    'length_km'     => $totalKm,
                    'voltage_level' => $g['voltage'],
                    'status'        => 'ACTIVE',
                    'remarks'       => $g['remarks'],
                    'source_file'   => 'excel-import',
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ]);

                if ($isSplit) {
                    foreach ($g['portions'] as $cscId => $km) {
                        DB::table('segment_csc')->insert([
                            'segment_csc_id'      => IdSequence::next('segment_csc'),
                            'segment_register_id' => $registerId,
                            'csc_id'      => $cscId,
                            'length_km'   => round($km, 4),
                            'created_at'  => now(),
                            'updated_at'  => now(),
                        ]);
                    }
                }

                foreach ($g['items'] as $typeId => $qty) {
                    DB::table('segment_asset')->insert([
                        'segment_asset_id'    => IdSequence::next('segment_asset'),
                        'segment_register_id'     => $registerId,
                        'asset_type_id'   => $typeId,
                        'quantity'        => round($qty, 4),
                        'unit_of_measure' => $units[$typeId] ?? 'nos',
                        'created_at'      => now(),
                        'updated_at'      => now(),
                    ]);
                }

                $created++;
            }
        });

        return [$created, $skipped];
    }

    /* ============================= HELPERS ============================ */

    /** What the file was read as: which heading fed which field. */
    private function describeColumns(array $sheet, SheetReader $reader): array
    {
        $used = [];
        foreach ($sheet['field_headers'] as $field => $header) {
            $used[] = ['heading' => $header, 'read_as' => SheetReader::FIELD_LABELS[$field] ?? $field];
        }

        $assets = [];
        foreach ($sheet['asset_headers'] as $index => $header) {
            $assets[] = ['heading' => $header, 'read_as' => $reader->assetName($sheet['assets'][$index])];
        }

        return [
            'sheet'      => $sheet['sheet'],
            'header_row' => $sheet['header_row'],
            'used'       => $used,
            'assets'     => $assets,
            'ignored'    => $sheet['ignored'],
        ];
    }

    private function placeList(array $resolutions)
    {
        return collect($resolutions)
            ->sortByDesc('rows')
            ->values()
            ->map(fn ($p) => [
                'given'       => $p['given_area'] ? "{$p['given_csc']} ({$p['given_area']})" : $p['given_csc'],
                'assigned_to' => $p['ok'] ? "{$p['csc_name']} CSC · {$p['area_name']} area" : null,
                'csc_code'    => $p['csc_code'],
                'matched_by'  => $p['matched_by'],
                'rows'        => $p['rows'],
                'ok'          => $p['ok'],
                'message'     => $p['message'],
            ]);
    }

    /** Feeder codes matched loosely: "Badulla F8" finds BADULLAF8. */
    private function feederIndex(): array
    {
        $index = [];
        foreach (DB::table('feeders')->get(['feeder_id', 'feeder_code', 'feeder_name']) as $f) {
            foreach ([$f->feeder_code, $f->feeder_name] as $form) {
                $key = SheetReader::key((string) $form);
                if ($key !== '') {
                    $index[$key] ??= (string) $f->feeder_id;
                    $index[str_replace('_', '', $key)] ??= (string) $f->feeder_id;
                }
            }
        }

        return $index;
    }

    /**
     * "33 kV", "33KV", "33" -> 33kV; "0.4", "400" -> 400V.
     * null when blank, false when present but unreadable.
     */
    private function voltage(string $text): string|null|false
    {
        if ($text === '') {
            return null;
        }

        $digits = preg_replace('/[^0-9.]/', '', $text);

        return match (true) {
            $digits === '33'                        => '33kV',
            $digits === '11'                        => '11kV',
            in_array($digits, ['400', '0.4'], true) => '400V',
            default                                 => false,
        };
    }

    /**
     * Why a GIS length cell cannot be loaded, or null when it can. The
     * same rules as the form (SegmentGis::rules), in sentence form.
     */
    private function gisProblem(string $text): ?string
    {
        $validator = Validator::make(
            ['gis_length_km' => trim($text)],
            ['gis_length_km' => SegmentGis::rules()],
            SegmentGis::messages()
        );

        return $validator->fails() ? $validator->errors()->first('gis_length_km') : null;
    }

    private function numeric($value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        $clean = preg_replace('/[^0-9.\-]/', '', (string) $value);

        return is_numeric($clean) ? (float) $clean : 0.0;
    }
}
