<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\NetworkQueries;
use App\Support\PlaceResolver;
use App\Support\SegmentGis;
use App\Support\UserDataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Excel in and out.
 *
 * The register began life as spreadsheets — every one of the 1,325
 * imported segments still carries the workbook it came from in
 * source_file — so getting data back out as a workbook, and loading a new
 * one in, is how this register is actually worked with.
 *
 * The asset columns of the template are generated from asset_types rather
 * than hard-coded. Add a conductor to the catalogue and the next template
 * download has a column for it, and the importer accepts it, with no code
 * change here.
 *
 * Reporting numbers come from App\Support\NetworkQueries, which reads the
 * base tables directly. There are no database views behind this class.
 */
class SpreadsheetController extends Controller
{
    /* ============================== EXPORT ============================ */

    /**
     * The whole register as one workbook, a sheet per view.
     *
     * `?view=` narrows it to a single sheet for anyone who only wants one.
     */
    public function export(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'view' => ['nullable', 'string', 'in:areas,cscs,feeders,segments,assets,asset-by-csc,asset-types,assets-used,assets-used-by-csc'],
        ]);

        $book = $this->buildExportBook($validated['view'] ?? null, $request->user());

        $name = 'uva-network-register-' . now()->format('Y-m-d') . '.xlsx';

        return $this->download($book, $name);
    }

    /**
     * The single sheets the export can produce, and where each reads
     * from. Named once here so the download, the ?view= form and the
     * saved-report endpoint all offer exactly the same list.
     */
    private function exportSheets(User $user): array
    {
        return [
            'areas'        => ['Areas', fn () => $this->rowsFrom(NetworkQueries::lineLengthByArea($user), 'total_km')],
            'cscs'         => ['CSCs', fn () => $this->rowsFrom(NetworkQueries::lineLengthByCsc($user), 'total_km')],
            'feeders'      => ['Feeders', fn () => $this->rowsFrom(NetworkQueries::lineLengthByFeeder($user), 'total_km')],
            'segments'     => ['Segments', fn () => $this->segmentRows($user)],
            'assets'       => ['Assets', fn () => $this->rowsFrom(NetworkQueries::assetTotals($user), 'total_quantity')],
            'asset-by-csc' => ['Assets by CSC', fn () => $this->rowsFrom(NetworkQueries::assetByCsc($user), 'total_quantity')],

            // The full catalogue from asset_categories and asset_types,
            // so types holding nothing are in the file too.
            'asset-types'  => ['Asset types', fn () => $this->assetTypeRows($user)],

            /* The usage log. This is history, not current state: what was
               entered, where it went, when, and by whom. `assets` can
               only say what a place has now, because a corrected
               quantity overwrites the one it corrected. */
            'assets-used'        => ['Assets used', fn () => $this->usedRows($user)],
            'assets-used-by-csc' => ['Used by CSC', fn () => $this->rowsFrom(NetworkQueries::assetsUsedByCsc($user), 'total_quantity')],
        ];
    }

    /**
     * The export workbook, built once and used by both the download and
     * the save-to-reports-folder endpoint.
     *
     * Shared deliberately: a saved report that differed from the one the
     * browser downloaded would be the worst kind of bug, because both
     * look right on their own and only disagree when somebody compares
     * them months later.
     */
    private function buildExportBook(?string $view, User $user): Spreadsheet
    {
        $sheets = $this->exportSheets($user);

        if (! empty($view)) {
            $sheets = [$view => $sheets[$view]];
        }

        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);

        foreach ($sheets as [$title, $loader]) {
            $sheet = $book->createSheet();
            $sheet->setTitle($title);
            $this->writeTable($sheet, $loader());
        }

        $book->setActiveSheetIndex(0);

        return $book;
    }

    /**
     * The register as a written report rather than a data dump.
     *
     * Three levels, because that is how the register is read and signed
     * off: the province as a whole, then each area, then each CSC. Every
     * level answers the same question — what is installed here, how much
     * of it, and over how much line — so the three can be compared
     * without re-deriving anything.
     *
     * The raw sheets follow the report, so anyone who wants to pivot the
     * numbers themselves has them in the same file.
     */
    public function report(Request $request): StreamedResponse
    {
        return $this->download(
            $this->buildReportBook($request->user()),
            'uva-network-asset-report-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    /** The written report workbook. Shared by download and save. */
    private function buildReportBook(User $user): Spreadsheet
    {
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);

        $data = $this->gatherReportData($user);

        $this->buildProvinceSheet($book, $data);
        $this->buildAreaSheet($book, $data);
        $this->buildCscSheet($book, $data);

        // The underlying tables, after the narrative.
        foreach ([
            'Data · Areas'       => fn () => $this->rowsFrom(NetworkQueries::lineLengthByArea($user), 'total_km'),
            'Data · CSCs'        => fn () => $this->rowsFrom(NetworkQueries::lineLengthByCsc($user), 'total_km'),
            'Data · Feeders'     => fn () => $this->rowsFrom(NetworkQueries::lineLengthByFeeder($user), 'total_km'),
            'Data · Segments'    => fn () => $this->segmentRows($user),
            'Data · Assets'      => fn () => $this->rowsFrom(NetworkQueries::assetTotals($user), 'total_quantity'),
            'Data · Asset types' => fn () => $this->assetTypeRows($user),

            /* The usage log, as its own sheets. It answers a question
               none of the sheets above can: not what is held now, but
               what was entered, when, and by whom. */
            'Data · Assets used'  => fn () => $this->usedRows($user),
            'Data · Used by CSC'  => fn () => $this->rowsFrom(NetworkQueries::assetsUsedByCsc($user), 'total_quantity'),
        ] as $title => $loader) {
            $sheet = $book->createSheet();
            $sheet->setTitle($title);
            $this->writeTable($sheet, $loader());
        }

        $book->setActiveSheetIndex(0);

        return $book;
    }

    /**
     * A blank workbook shaped exactly as the importer expects, with the
     * codes to use listed on a second sheet so nobody has to guess them.
     */
    public function template(Request $request): StreamedResponse
    {
        $asCsv = $request->query('format') === 'csv';

        $book = new Spreadsheet();

        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Segments');

        $headers = array_merge(
            ['segment_code', 'csc_code', 'area', 'length_km', 'gis_length_km', 'feeder_code', 'voltage_level', 'remarks'],
            $this->assetColumnHeaders()
        );

        $sheet->fromArray($headers, null, 'A1');

        $this->styleHeader($sheet, count($headers));
        $sheet->freezePane('F2');

        /* CSV holds one sheet, so the notes and code list are dropped and
           only the fillable grid is returned. Worth offering, because a
           CSV can be loaded back without PHP's zip extension. */
        if ($asCsv) {
            return $this->downloadCsv($book, 'uva-segment-import-template.csv');
        }

        $notes = $book->createSheet();
        $notes->setTitle('How to use');
        $notes->fromArray([
            ['How this sheet is read'],
            [''],
            ['One row per CSC that a segment runs through.'],
            ['A segment inside a single CSC is one row.'],
            ['A segment crossing a boundary repeats the same segment_code on'],
            ['each row, with that row\'s csc_code and the kilometres inside it.'],
            ['Those portions are what area totals add up, so each area is'],
            ['credited only with the line inside it.'],
            [''],
            ['length_km is the P&E length in THAT row\'s CSC, not the whole segment.'],
            ['The whole length is worked out by adding the rows up.'],
            [''],
            ['gis_length_km is optional: the GIS length of the WHOLE segment,'],
            ['in km, up to 3 decimals. Give it once, on any one row of the'],
            ['segment, or leave it blank if it is not known yet.'],
            [''],
            ['Asset columns are quantities on the segment. The unit is in the'],
            ['column heading. Leave blank where there are none. When a segment'],
            ['spans several rows the asset columns are added together.'],
            [''],
            ['segment_code and the CSC are required. Everything else is'],
            ['optional. A segment_code already present for that CSC is'],
            ['skipped and reported, never overwritten.'],
            [''],
            ['NAMING THE PLACE'],
            [''],
            ['The CSC column takes the code (BDL-CSC01), the name (Badulla)'],
            ['or a known alias (Hali Ela, Bibile, Mahiyangana). Case, spaces'],
            ['and hyphens do not matter. The column may be headed csc_code,'],
            ['csc or depot.'],
            [''],
            ['The area column is optional and only used to tell two places'],
            ['apart if a name could mean either. If the area you give does'],
            ['not contain the CSC you named, the row is refused rather than'],
            ['filed under a guess -- a row put in the wrong place is worse'],
            ['than one that failed to load, because nobody goes looking.'],
            [''],
            ['An area on its own is not enough. An area has several CSCs and'],
            ['choosing one to stand for the rest would invent data.'],
            [''],
            ['After loading, the result lists every place name in the sheet'],
            ['and the CSC it was filed under. Check that list.'],
        ], null, 'A1');
        $notes->getColumnDimension('A')->setWidth(70);
        $notes->getStyle('A1')->getFont()->setBold(true);

        $refs = $book->createSheet();
        $refs->setTitle('Codes');

        /* The aliases are listed because they are accepted on import,
           and a spelling that works is no use to anybody who cannot see
           that it works. */
        $refRows = [[
            'CSC code', 'CSC name', 'Area',
            'Also accepted as', 'Feeder codes for this CSC',
        ]];

        $cscQuery = DB::table('csc_depots as d')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id');
        UserDataScope::constrainPlace($cscQuery, $request->user(), 'a.area_id', 'd.csc_id');
        $cscIds = (clone $cscQuery)->select('d.csc_id');
        $feedersByCsc = DB::table('feeders')
            ->whereIn('origin_csc_id', $cscIds)
            ->select('origin_csc_id', 'feeder_code')
            ->get()
            ->groupBy('origin_csc_id');

        /* The accepted spellings come from the resolver that does the
           matching, so the sheet cannot promise one it would refuse. */
        $resolver = new PlaceResolver();

        foreach (
            (clone $cscQuery)
                ->select('d.csc_id', 'd.csc_code', 'd.csc_name', 'a.area_name')
                ->orderBy('a.area_name')->orderBy('d.csc_name')->get() as $csc
        ) {
            $refRows[] = [
                $csc->csc_code,
                $csc->csc_name,
                $csc->area_name,
                implode(', ', $resolver->aliasesFor($csc->csc_code)),
                $feedersByCsc->get($csc->csc_id, collect())->pluck('feeder_code')->implode(', '),
            ];
        }

        $refs->fromArray($refRows, null, 'A1');
        $this->styleHeader($refs, 5);
        foreach (range('A', 'E') as $col) {
            $refs->getColumnDimension($col)->setAutoSize(true);
        }

        $book->setActiveSheetIndex(0);

        return $this->download($book, 'uva-segment-import-template.xlsx');
    }

    /* ============================= HELPERS ============================ */

    /* ======================== REPORT CONSTRUCTION ===================== */

    /** Every query the report needs, in one place, keyed for lookup. */
    private function gatherReportData(User $user): array
    {
        $assetRows = NetworkQueries::assetByCsc($user)->get();
        $cscs = DB::table('csc_depots')->select('csc_id');
        UserDataScope::constrainCsc($cscs, $user);
        $feeders = DB::table('feeders')->whereIn('origin_csc_id', $cscs);
        $segments = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->where('s.status', 'ACTIVE');
        UserDataScope::constrainPlace($segments, $user, 'd.area_id', 'd.csc_id');

        return [
            'areas'      => NetworkQueries::lineLengthByArea($user)->orderBy('area_name')->get(),
            'cscs'       => NetworkQueries::lineLengthByCsc($user)->orderBy('area_name')->orderBy('csc_name')->get(),
            'txByArea'   => NetworkQueries::transformerTotalsByArea($user)->get()->keyBy('area_id'),
            'txByCsc'    => NetworkQueries::transformerTotalsByCsc($user)->get()->keyBy('csc_id'),
            'assetTotal' => NetworkQueries::assetTotals($user)
                ->orderBy('category_name')->orderBy('type_name')->get(),
            'assetByCsc'  => $assetRows->groupBy('csc_id'),
            'assetByArea' => $this->rollUpAssets($assetRows, 'area_id'),
            'feederCount' => $feeders->count(),
            'segments' => $segments->count(),
        ];
    }

    /**
     * Sums CSC-level asset rows up to a coarser level.
     *
     * Grouped by type AND unit, never by type alone: the same column
     * carries kilometres of conductor and counts of poles, so collapsing
     * the unit would add lengths to counts.
     */
    private function rollUpAssets($rows, string $key)
    {
        return $rows->groupBy($key)->map(function ($group) {
            return $group
                ->groupBy(fn ($r) => $r->asset_type_id . '|' . $r->unit_of_measure)
                ->map(function ($same) {
                    $first = $same->first();
                    return (object) [
                        'category_name'   => $first->category_name,
                        'type_name'       => $first->type_name,
                        'unit_of_measure' => $first->unit_of_measure,
                        'placements'      => $same->sum('placements'),
                        'total_quantity'  => $same->sum('total_quantity'),
                    ];
                })
                ->sortBy([['category_name', 'asc'], ['type_name', 'asc']])
                ->values();
        });
    }

    private function buildProvinceSheet(Spreadsheet $book, array $data): void
    {
        $sheet = $book->createSheet();
        $sheet->setTitle('Province');

        $row = $this->reportHeading(
            $sheet,
            'CEB Uva Province — Network Asset Report',
            'Every asset recorded in the register, and the line it sits on.'
        );

        $totalKm  = $data['areas']->sum('total_km');
        $segments = $data['segments'];
        $tx       = $data['txByArea']->sum('transformer_records');
        $kva      = $data['txByArea']->sum('installed_kva');

        $row = $this->sectionHeading($sheet, $row, 'Province at a glance');
        $row = $this->factRows($sheet, $row, [
            ['Operational areas',        $data['areas']->count(),          '0'],
            ['Consumer service centres', $data['cscs']->count(),           '0'],
            ['Feeders',                  $data['feederCount'],             '0'],
            ['Segments recorded',        $segments,                        '#,##0'],
            ['Total P&E length (km)',    $totalKm,                         '#,##0.000'],
            ...$this->gisFacts(
                $data['areas']->sum('gis_km'),
                (int) $data['areas']->sum('gis_segment_count'),
                (int) $data['areas']->sum('segment_count')
            ),
            ['Transformers',             $tx,                              '#,##0'],
            ['Installed capacity (kVA)', $kva,                             '#,##0'],
        ]);

        $row++;
        $row = $this->sectionHeading($sheet, $row, 'Assets in use across the province');
        $this->assetTable($sheet, $row, $data['assetTotal'], true);

        $this->sizeReportColumns($sheet);
    }

    private function buildAreaSheet(Spreadsheet $book, array $data): void
    {
        $sheet = $book->createSheet();
        $sheet->setTitle('By Area');

        $row = $this->reportHeading(
            $sheet,
            'Assets by area',
            'Each segment length is recorded once under its owning CSC.'
        );

        foreach ($data['areas'] as $area) {
            $tx = $data['txByArea']->get($area->area_id);

            $row = $this->sectionHeading(
                $sheet,
                $row,
                "{$area->area_name} ({$area->area_code})"
            );

            $row = $this->factRows($sheet, $row, [
                ['CSCs',                     $area->csc_count,               '0'],
                ['Segments',                 $area->segment_count,           '#,##0'],
                ['Crossing a CSC boundary',  $area->crossing_count,          '0'],
                ['Feeders',                  $area->feeder_count,            '0'],
                ['P&E length (km)',          $area->total_km,                '#,##0.000'],
                ...$this->gisFacts($area->gis_km, (int) $area->gis_segment_count, (int) $area->segment_count),
                ['Transformers',             $tx->transformer_records ?? 0,  '#,##0'],
                ['Installed capacity (kVA)', $tx->installed_kva ?? 0,        '#,##0'],
            ]);

            $assets = $data['assetByArea']->get($area->area_id, collect());
            $row = $this->assetTable($sheet, $row, $assets, false);
            $row += 2;
        }

        $this->sizeReportColumns($sheet);
    }

    private function buildCscSheet(Spreadsheet $book, array $data): void
    {
        $sheet = $book->createSheet();
        $sheet->setTitle('By CSC');

        $row = $this->reportHeading(
            $sheet,
            'Assets by consumer service centre',
            'A CSC holding several segments shows the count beside its total.'
        );

        foreach ($data['cscs'] as $csc) {
            $tx = $data['txByCsc']->get($csc->csc_id);

            $row = $this->sectionHeading(
                $sheet,
                $row,
                "{$csc->csc_name} ({$csc->csc_code}) — {$csc->area_name} area"
            );

            $row = $this->factRows($sheet, $row, [
                ['Segments',                 $csc->segment_count,            '#,##0'],
                ['Crossing a CSC boundary',  $csc->crossing_count,           '0'],
                ['P&E length (km)',          $csc->total_km,                 '#,##0.000'],
                ...$this->gisFacts($csc->gis_km, (int) $csc->gis_segment_count, (int) $csc->segment_count),
                ['Longest segment (km)',     $csc->longest_km,               '#,##0.000'],
                ['Transformers',             $tx->transformer_records ?? 0,  '#,##0'],
                ['Installed capacity (kVA)', $tx->installed_kva ?? 0,        '#,##0'],
            ]);

            $assets = $data['assetByCsc']->get($csc->csc_id, collect())
                ->sortBy([['category_name', 'asc'], ['type_name', 'asc']])
                ->values();

            $row = $this->assetTable($sheet, $row, $assets, false);
            $row += 2;
        }

        $this->sizeReportColumns($sheet);
    }

    /* ---------------------- report styling helpers -------------------- */

    private function reportHeading($sheet, string $title, string $subtitle): int
    {
        $sheet->setCellValue('A1', $title);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16)
            ->getColor()->setARGB('FF6B002C');

        $sheet->setCellValue('A2', $subtitle);
        $sheet->getStyle('A2')->getFont()->setItalic(true)->setSize(10)
            ->getColor()->setARGB('FF7E7178');

        $sheet->setCellValue('A3', 'Generated ' . now()->format('j F Y, H:i'));
        $sheet->getStyle('A3')->getFont()->setSize(9)
            ->getColor()->setARGB('FF7E7178');

        return 5;
    }

    private function sectionHeading($sheet, int $row, string $text): int
    {
        $sheet->setCellValue("A{$row}", $text);
        $style = $sheet->getStyle("A{$row}:G{$row}");
        $style->getFont()->setBold(true)->setSize(11)
            ->getColor()->setARGB('FFFFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FF6B002C');
        $sheet->getRowDimension($row)->setRowHeight(19);

        return $row + 1;
    }

    /**
     * GIS length as report facts. "–" rather than 0 where no segment has
     * one, and the coverage spelled out, because a GIS total over a few
     * segments is not comparable with the P&E total over all of them.
     */
    private function gisFacts($gisKm, int $withGis, int $segments): array
    {
        return [
            ['GIS length (km)', $withGis > 0 ? (float) $gisKm : null, '#,##0.000'],
            ['Segments with a GIS length', number_format($withGis) . ' of ' . number_format($segments), '@'],
        ];
    }

    /**
     * Label in column A, figure in column B, one pair per row. A null
     * figure is written as "–" (nothing recorded), not as 0; text is
     * written as it is.
     */
    private function factRows($sheet, int $row, array $facts): int
    {
        foreach ($facts as [$label, $value, $format]) {
            $sheet->setCellValue("A{$row}", $label);
            $sheet->setCellValue(
                "B{$row}",
                $value === null ? '–' : (is_string($value) ? $value : (float) $value)
            );
            $sheet->getStyle("B{$row}")->getNumberFormat()->setFormatCode($format);
            $sheet->getStyle("B{$row}")->getFont()->setBold(true);
            $sheet->getStyle("A{$row}")->getFont()->getColor()->setARGB('FF52514E');
            $row++;
        }

        return $row;
    }

    /**
     * "How many assets are used here", as a table.
     *
     * Quantity is not totalled at the foot. The column holds kilometres
     * of conductor beside counts of poles, and a single sum down it would
     * be adding the two together.
     */
    private function assetTable($sheet, int $row, $assets, bool $wide): int
    {
        $headers = $wide
            ? ['Category', 'Asset', 'Unit', 'Quantity', 'Records', 'CSCs', 'Areas']
            : ['Category', 'Asset', 'Unit', 'Quantity', 'Records'];

        $sheet->fromArray($headers, null, "A{$row}");
        $last = chr(ord('A') + count($headers) - 1);
        $style = $sheet->getStyle("A{$row}:{$last}{$row}");
        $style->getFont()->setBold(true)->setSize(9)
            ->getColor()->setARGB('FF52514E');
        $style->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFF4EDF0');
        $row++;

        if ($assets->isEmpty()) {
            $sheet->setCellValue("A{$row}", 'Nothing recorded here yet.');
            $sheet->getStyle("A{$row}")->getFont()->setItalic(true)
                ->getColor()->setARGB('FF7E7178');
            return $row + 1;
        }

        foreach ($assets as $a) {
            $values = [
                $a->category_name,
                $a->type_name,
                $a->unit_of_measure,
                (float) $a->total_quantity,
                (int) $a->placements,
            ];
            if ($wide) {
                $values[] = (int) ($a->csc_count ?? 0);
                $values[] = (int) ($a->area_count ?? 0);
            }

            $sheet->fromArray($values, null, "A{$row}");
            $sheet->getStyle("D{$row}")->getNumberFormat()
                ->setFormatCode($a->unit_of_measure === 'nos' ? '#,##0' : '#,##0.000');
            $row++;
        }

        return $row;
    }

    private function sizeReportColumns($sheet): void
    {
        $sheet->getColumnDimension('A')->setWidth(34);
        $sheet->getColumnDimension('B')->setWidth(32);
        foreach (['C', 'D', 'E', 'F', 'G'] as $col) {
            $sheet->getColumnDimension($col)->setWidth(13);
        }
    }

    /* ============================= HELPERS ============================ */

    /**
     * Rows of a reporting query, largest first.
     *
     * Takes a query builder from NetworkQueries (which reads the base
     * tables) rather than the name of a database view.
     */
    private function rowsFrom($query, string $orderBy): array
    {
        return $query->orderByDesc($orderBy)->get()
            ->map(fn ($r) => (array) $r)->all();
    }

    private function segmentRows(User $user): array
    {
        $visibleCscs = DB::table('csc_depots as d')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id');
        UserDataScope::constrainPlace($visibleCscs, $user, 'a.area_id', 'd.csc_id');
        $visibleCscs = $visibleCscs->get(['d.csc_id', 'd.csc_code'])
            ->flatMap(fn ($csc) => [
                (string) $csc->csc_id => $csc->csc_code,
                (string) $csc->csc_code => $csc->csc_code,
            ]);

        $query = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->leftJoin('feeders as f', 'f.feeder_id', '=', 's.feeder_id');
        UserDataScope::constrainPlace($query, $user, 'a.area_id', 'd.csc_id');

        return $query
            ->select([
                's.segment_code', 'd.csc_code', 'd.csc_name', 'a.area_name',
                'f.feeder_code', 's.voltage_level', 's.length_km', SegmentGis::column('s'),
                's.status', 's.source_file', 's.remarks', 's.segment_no as segment_register_id',
                's.also_in_cscs',
            ])
            ->orderByDesc('s.created_at')
            ->get()
            ->map(function ($r) use ($visibleCscs) {
                $row = (array) $r;
                unset($row['segment_register_id']);
                $other = collect(explode(',', (string) $row['also_in_cscs']))
                    ->map(fn ($code) => trim($code))
                    ->filter()
                    ->map(fn ($code) => $visibleCscs[$code] ?? null)
                    ->filter()
                    ->unique();
                $row['crosses_cscs'] = $other->count() + 1;
                $row['csc_split'] = collect(["{$row['csc_code']}: {$row['length_km']}"])
                    ->concat($other)
                    ->implode(' | ');
                unset($row['also_in_cscs']);
                return $row;
            })
            ->all();
    }

    /** Column headings for every asset type, unit included. */
    private function assetColumnHeaders(): array
    {
        return DB::table('asset_types')
            ->orderBy('asset_type_id')
            ->get()
            ->map(fn ($t) => "{$t->type_name} ({$t->unit_of_measure})")
            ->all();
    }

    /**
     * The first of several acceptable headings that the sheet actually
     * has, or null.
     *
     * Sheets in the wild head the same column "CSC", "Depot" or
     * "csc_code", and insisting on one spelling is how an importer ends
     * up rejecting the files it was written to load.
     */
    /* ========================= SAVED REPORTS ========================== */

    /**
     * Where generated reports are kept on disk.
     *
     * A folder inside the project rather than storage/app, so it shows up
     * in the editor's file tree beside everything else and can be opened,
     * mailed or committed without going hunting for it.
     */
    private function reportsPath(User $user, string $file = ''): string
    {
        $dir = realpath(base_path('..')) . DIRECTORY_SEPARATOR . 'reports'
            . DIRECTORY_SEPARATOR . rawurlencode($user->user_id);

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return $file === '' ? $dir : $dir . DIRECTORY_SEPARATOR . $file;
    }

    /**
     * Builds a report and keeps a copy in the project's reports/ folder.
     *
     * The download endpoints stream a file to the browser and keep
     * nothing. That is fine for "let me look at this now", and useless
     * for "what did the register say at the end of last month" -- the
     * answer to that has to have been written down at the time, because
     * the register has moved on since.
     *
     * So this writes the file, and `savedReports` lists what has been
     * written. The filename carries the date and time for the same
     * reason: two reports built the same day are different documents.
     */
    public function saveReport(Request $request)
    {
        $validated = $request->validate([
            'view'  => ['nullable', 'string', 'in:report,areas,cscs,feeders,segments,assets,asset-by-csc,asset-types,assets-used,assets-used-by-csc'],
            'label' => ['nullable', 'string', 'max:60'],
        ]);

        $view = $validated['view'] ?? 'report';
        $user = $request->user();

        // Rebuilt through the same code paths the downloads use, so a
        // saved file and a downloaded one can never differ.
        $book = $view === 'report'
            ? $this->buildReportBook($user)
            : $this->buildExportBook($view, $user);

        $label = trim($validated['label'] ?? '');
        $slug  = $label !== ''
            ? '-' . strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $label))
            : '';

        $name = sprintf(
            'uva-%s-%s%s.xlsx',
            $view,
            now()->format('Y-m-d-His'),
            trim($slug, '-') === '' ? '' : $slug
        );

        $path = $this->reportsPath($user, $name);

        (new Xlsx($book))->save($path);

        return response()->json([
            'message'  => "Saved privately in your reports folder as {$name}.",
            'file'     => $name,
            'bytes'    => filesize($path),
            'saved_at' => now()->toDateTimeString(),
        ], 201);
    }

    /** Everything written to reports/, newest first. */
    public function savedReports(Request $request)
    {
        $dir = $this->reportsPath($request->user());

        $files = collect(glob($dir . DIRECTORY_SEPARATOR . '*.xlsx') ?: [])
            ->map(fn ($p) => [
                'file'     => basename($p),
                'bytes'    => filesize($p),
                'saved_at' => date('Y-m-d H:i:s', filemtime($p)),
                'stamp'    => filemtime($p),
            ])
            ->sortByDesc('stamp')
            ->values()
            ->map(fn ($f) => collect($f)->except('stamp')->all());

        return response()->json([
            'folder' => 'your private reports folder',
            'count'  => $files->count(),
            'files'  => $files,
        ]);
    }

    /**
     * Downloads one previously saved report.
     *
     * The name is matched against the directory listing rather than
     * joined onto a path: a filename arriving from the browser must
     * never be able to walk out of reports/ and read something else.
     */
    public function downloadSaved(Request $request)
    {
        $validated = $request->validate([
            'file' => ['required', 'string', 'max:200'],
        ]);

        $dir   = $this->reportsPath($request->user());
        $known = collect(glob($dir . DIRECTORY_SEPARATOR . '*.xlsx') ?: [])
            ->keyBy(fn ($p) => basename($p));

        $path = $known[$validated['file']] ?? null;

        if (! $path) {
            return response()->json([
                'message' => 'That report is not in the reports folder.',
            ], 404);
        }

        return response()->download($path);
    }

    /** Current asset holdings in a recent-first order; no history table exists. */
    private function usedRows(User $user): array
    {
        return NetworkQueries::assetsUsed($user)
            ->orderByDesc('recorded_at')
            ->orderByDesc('asset_usage_id')
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    /**
     * Every type the catalogue defines, with what is held against it.
     *
     * Driven from asset_categories and asset_types rather than from the
     * holdings, so a type with nothing recorded still appears -- that a
     * type has no records is itself worth seeing in a report.
     */
    private function assetTypeRows(User $user): array
    {
        $held = NetworkQueries::assetRegister($user)
            ->select('asset_type_id')
            ->selectRaw('COUNT(*) AS records')
            ->selectRaw('SUM(quantity) AS quantity')
            ->selectRaw('COUNT(DISTINCT csc_id) AS csc_count')
            ->groupBy('asset_type_id')
            ->get()
            ->keyBy('asset_type_id');

        return DB::table('asset_types as t')
            ->join('asset_categories as c', 'c.category_id', '=', 't.category_id')
            ->select([
                'c.category_name', 't.type_code', 't.type_name',
                't.unit_of_measure', 't.is_active',
            ])
            ->addSelect('t.asset_type_id')
            ->orderBy('c.display_order')
            ->orderBy('t.display_order')
            ->get()
            ->map(function ($t) use ($held) {
                $h = $held[$t->asset_type_id] ?? null;

                return [
                    'category_name'   => $t->category_name,
                    'type_code'       => $t->type_code,
                    'type_name'       => $t->type_name,
                    'unit_of_measure' => $t->unit_of_measure,
                    'quantity_held'   => (float) ($h->quantity ?? 0),
                    'records'         => (int) ($h->records ?? 0),
                    'csc_count'       => (int) ($h->csc_count ?? 0),
                    'is_active'       => $t->is_active ? 'yes' : 'no',
                ];
            })
            ->all();
    }


    /**
     * Column keys whose heading in a workbook differs from the key: the
     * length is the P&E length, and the GIS figures say what they cover.
     */
    private const HEADINGS = [
        'total_km'          => 'pe_length_km',
        'length_km'         => 'pe_length_km',
        'gis_km'            => 'gis_length_km',
        'gis_segment_count' => 'segments_with_gis_length',
        'gis_pe_km'         => 'pe_length_km_of_those_segments',
    ];

    private function writeTable($sheet, array $rows): void
    {
        if (empty($rows)) {
            $sheet->setCellValue('A1', 'No rows.');
            return;
        }

        $headers = array_map(fn ($key) => self::HEADINGS[$key] ?? $key, array_keys($rows[0]));
        $sheet->fromArray($headers, null, 'A1');
        $sheet->fromArray(array_map('array_values', $rows), null, 'A2');

        $this->styleHeader($sheet, count($headers));
        $sheet->freezePane('A2');

        $lastColumn = $sheet->getHighestColumn();
        foreach (range('A', $lastColumn) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function styleHeader($sheet, int $columnCount): void
    {
        $last = $sheet->getCell([$columnCount, 1])->getColumn();
        $style = $sheet->getStyle("A1:{$last}1");
        $style->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FF6B002C');
        $style->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(20);
    }

    private function downloadCsv(Spreadsheet $book, string $filename): StreamedResponse
    {
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Csv($book);
        $writer->setUseBOM(true); // so Excel opens it as UTF-8

        return response()->streamDownload(function () use ($writer, $book) {
            $writer->save('php://output');
            $book->disconnectWorksheets();
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function download(Spreadsheet $book, string $filename): StreamedResponse
    {
        $writer = new Xlsx($book);

        return response()->streamDownload(function () use ($writer, $book) {
            $writer->save('php://output');
            $book->disconnectWorksheets();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}