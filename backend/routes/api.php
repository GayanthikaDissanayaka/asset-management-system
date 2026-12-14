<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AreaController;
use App\Http\Controllers\Api\DepotController;
use App\Http\Controllers\Api\FeederController;
use App\Http\Controllers\Api\AssetCategoryController;
use App\Http\Controllers\Api\AssetTypeController;
use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\MaintenanceLogController;
use App\Http\Controllers\Api\LinePatrolController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\AssetExplorerController;
use App\Http\Controllers\Api\NetworkController;
use App\Http\Controllers\Api\NetworkLocationController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\ChangeHistoryController;
use App\Http\Controllers\Api\SegmentEditController;
use App\Http\Controllers\Api\SegmentMapImageController;
use App\Http\Controllers\Api\SegmentImportController;
use App\Http\Controllers\Api\TransformerEntryController;
use App\Http\Controllers\Api\SwitchgearEntryController;
use App\Http\Controllers\Api\ConductorController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\SpreadsheetController;
use App\Http\Controllers\Api\SegmentMapPointController;
use App\Http\Controllers\Api\SegmentMapFileController;
use App\Http\Controllers\Api\SegmentController;

// Headline counts for the welcome page, before anyone has signed in.
Route::get('public/stats', [DashboardController::class, 'publicStats'])
    ->middleware('throttle:60,1');

// Authentication
Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::post('forgot-password', [AuthController::class, 'sendPasswordResetLink'])
        ->middleware('throttle:5,1');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:5,1');
    Route::get('registration-options', [AuthController::class, 'registrationOptions'])
        ->middleware('throttle:60,1');
    Route::post('register', [AuthController::class, 'register'])
        ->middleware('throttle:5,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me'])->middleware('account.ready');
        Route::post('logout', [AuthController::class, 'logout'])->middleware('account.ready');
        Route::post('change-password', [AuthController::class, 'changePassword'])
            ->middleware('account.ready');
    });
});

Route::prefix('admin')
    ->middleware(['auth:sanctum', 'account.ready', 'role:ADMIN'])
    ->group(function () {
        Route::get('users', [AdminController::class, 'users']);
        Route::post('users', [AdminController::class, 'createUsers']);
        Route::patch('users/{userId}', [AdminController::class, 'updateUser'])
            ->where('userId', '[A-Za-z0-9_-]+');
        Route::post('users/{userId}/reset-password', [AdminController::class, 'resetUserPassword'])
            ->where('userId', '[A-Za-z0-9_-]+');
        Route::delete('users/{userId}', [AdminController::class, 'deleteUser'])
            ->where('userId', '[A-Za-z0-9_-]+');
        Route::get('audit-log', [AdminController::class, 'auditLog']);
        Route::get('pending-users', [AdminController::class, 'pendingUsers']);
        Route::get('grantable-roles', [AdminController::class, 'grantableRoles']);
        Route::post('users/{user}/approve', [AdminController::class, 'approve']);
        Route::post('users/{user}/decline', [AdminController::class, 'decline']);
    });

Route::middleware([
    'auth:sanctum',
    'account.ready',
    'data.scope',
    'permission:records.read',
])->group(function () {

    Route::get('search', [SearchController::class, 'index']);

    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead'])
        ->where('notification', '[A-Za-z]{2,5}-\d+');   // NTF-00001

    // Hierarchy (read-mostly reference data)
    Route::apiResource('areas', AreaController::class)->only(['index', 'show']);
    Route::apiResource('depots', DepotController::class)->only(['index', 'show']);
    Route::apiResource('feeders', FeederController::class)->only(['index', 'show']);
    Route::apiResource('asset-categories', AssetCategoryController::class)->only(['index', 'show']);
    Route::apiResource('asset-types', AssetTypeController::class)->only(['index', 'show']);

    // Asset register
    Route::apiResource('assets', AssetController::class);

    // Maintenance / activity log
    Route::post('maintenance-logs', [MaintenanceLogController::class, 'store']);
    Route::get('assets/{asset}/logs', [MaintenanceLogController::class, 'forAsset']);

    // Dashboard roll-ups (depot -> area -> province)
    Route::prefix('dashboard')->group(function () {
        // Everything the dashboard needs on first paint, in one response.
        // The individual routes below still work and still return the
        // same shapes; this only saves the page six round trips.
        Route::get('bootstrap', [DashboardController::class, 'bootstrap']);

        Route::get('depot-summary', [DashboardController::class, 'depotAssetSummary']);
        Route::get('depot-totals', [DashboardController::class, 'depotTotals']);
        Route::get('area-totals', [DashboardController::class, 'areaTotals']);
        Route::get('province-total', [DashboardController::class, 'provinceTotal']);
        // Transformer roll-ups — the complete province dataset
        Route::get('transformer-area-totals', [DashboardController::class, 'transformerAreaTotals']);
        Route::get('transformer-depot-totals', [DashboardController::class, 'transformerDepotTotals']);
        Route::get('transformer-capacity-mix', [DashboardController::class, 'transformerCapacityMix']);

        Route::get('line-lengths', [DashboardController::class, 'depotLineLengths']);
        Route::get('last-activity', [DashboardController::class, 'assetLastActivity']);
    });

    /* What changed, who changed it, what it was before. Read-only: the
       entries are written by the database's own triggers and by
       SegmentEditController. Any signed-in user may read it -- a record
       only the person who might hide something can see is not a record. */
    Route::prefix('history')->middleware('permission:history.read')->group(function () {
        Route::get('/', [ChangeHistoryController::class, 'index']);
        Route::get('{audit}', [ChangeHistoryController::class, 'show'])
            ->where('audit', 'AUD-\d+');
    });

    Route::prefix('network')->group(function () {
        Route::get('length/by-area', [NetworkController::class, 'lineLengthByArea']);
        Route::get('length/by-csc', [NetworkController::class, 'lineLengthByCsc']);
        Route::get('length/by-feeder', [NetworkController::class, 'lineLengthByFeeder']);

        // HV length, grouped and filtered on demand
        Route::get('hv-length', [NetworkController::class, 'hvLength']);
        Route::get('voltage-levels', [NetworkController::class, 'voltageLevels']);

        Route::get('segments', [NetworkController::class, 'segments']);

        /* Segment reads from SegmentController. The fixed paths MUST come
           before segments/{code}, otherwise "options" is taken as a code. */
        Route::get('segments/options',   [SegmentController::class, 'options']);
        Route::get('segments/search',    [SegmentController::class, 'search']);
        Route::get('segments/next-code', [SegmentController::class, 'nextCode']);
        Route::get('segments/lengths',   [SegmentController::class, 'lengths']);
        Route::get('segments/{code}',    [SegmentController::class, 'show'])
            ->where('code', '[A-Za-z]{2}SM[0-9]{3}');

        Route::get('map-images', [SegmentMapImageController::class, 'index']);
        // The map sheet itself, sent through the API so the PDF viewer can read it.
        Route::get('map-images/{id}/file', [SegmentMapFileController::class, 'show'])
            ->whereNumber('id');
        // Where each segment sits on a map sheet.
        Route::get('segment-map-points', [SegmentMapPointController::class, 'index']);
        // Find a transformer, switch, feeder or segment, and what it is on.
        Route::get('line-patrol/search', [LinePatrolController::class, 'search']);
        Route::get('line-patrol/lookup/{kind}/{id}', [LinePatrolController::class, 'lookup'])
            ->where('kind', 'transformer|switchgear|feeder|segment')
            ->where('id', '[A-Za-z0-9_-]+');
        Route::get('line-patrol/segments/{segment}/assets', [LinePatrolController::class, 'assets'])
            ->where('segment', '[A-Za-z0-9_-]+');
        Route::get('line-patrol/segments/{segment}/patrols', [LinePatrolController::class, 'patrols'])
            ->where('segment', '[A-Za-z0-9_-]+');
        Route::post('line-patrol/segments/{segment}/patrols', [LinePatrolController::class, 'record'])
            ->where('segment', '[A-Za-z0-9_-]+');
        Route::get('form-options', [NetworkController::class, 'formOptions']);

        // Every asset the province holds, and where it is assigned
        Route::get('assets/totals', [NetworkController::class, 'assetTotals']);
        Route::get('assets/by-csc', [NetworkController::class, 'assetsByCsc']);

        Route::get('assets/summary', [AssetExplorerController::class, 'summary']);
        Route::get('assets/catalog', [AssetExplorerController::class, 'catalog']);
        Route::get('assets/breakdown', [AssetExplorerController::class, 'breakdown']);
        Route::get('assets/records', [AssetExplorerController::class, 'records']);
        Route::get('assets/options', [AssetExplorerController::class, 'options']);

        Route::get('assets/types', [AssetExplorerController::class, 'typeCatalogue']);

        // Kilometres of each conductor type per area or CSC.
        Route::get('conductors/summary', [ConductorController::class, 'summary']);

        // A report built from the reader's own filters and breakdown.
        // ?format=xlsx returns the same rows as a workbook.
        Route::get('assets/report', [AssetExplorerController::class, 'report'])
            ->middleware('permission:reports.export');

        // The usage log: what was entered, where and by whom. History,
        // not current state — see database/add_assets_used.sql.
        Route::get('assets/used', [AssetExplorerController::class, 'used'])
            ->middleware('permission:reports.read');

        // Find one transformer by id, SIN number, works number or the
        // substation it serves, then read it in full.
        Route::get('transformers/search', [AssetExplorerController::class, 'searchTransformers']);
        // The units in a place, with serial numbers, for the Transformers tile.
        Route::get('transformers', [AssetExplorerController::class, 'listTransformers']);
        Route::get('transformers/{transformer}', [AssetExplorerController::class, 'showTransformer'])
            ->where('transformer', '[A-Za-z]{2,5}-\d+');   // TRF-02113

        // Excel out
        Route::get('report', [SpreadsheetController::class, 'report'])
            ->middleware('permission:reports.export');
        Route::get('export', [SpreadsheetController::class, 'export'])
            ->middleware('permission:reports.export');
        Route::get('import-template', [SpreadsheetController::class, 'template'])
            ->middleware('permission:records.create');

        Route::get('reports/saved', [SpreadsheetController::class, 'savedReports'])
            ->middleware('permission:reports.export');
        Route::get('reports/download', [SpreadsheetController::class, 'downloadSaved'])
            ->middleware('permission:reports.export');

        Route::middleware(['role:ADMIN,CE,EE,ES'])
            ->group(function () {
                Route::post('segments', [NetworkController::class, 'storeSegment'])
                    ->middleware('permission:records.create');

                // Add a main or a sub segment (SegmentController).
                Route::post('segments/main', [SegmentController::class, 'storeMain'])
                    ->middleware('permission:records.create');
                Route::post('segments/sub',  [SegmentController::class, 'storeSub'])
                    ->middleware('permission:records.create');

                Route::post('map-images', [SegmentMapImageController::class, 'store'])
                    ->middleware('permission:records.create');
                Route::delete('map-images/{image}', [SegmentMapImageController::class, 'destroy'])
                    ->whereNumber('image')->middleware('permission:records.delete');
                Route::post('segment-map-points', [SegmentMapPointController::class, 'store'])
                    ->middleware('permission:records.create');
                Route::delete('segment-map-points/{point}', [SegmentMapPointController::class, 'destroy'])
                    ->whereNumber('point')->middleware('permission:records.delete');
                Route::put('line-patrol/segments/{segment}/positions', [LinePatrolController::class, 'savePosition'])
                    ->where('segment', '[A-Za-z0-9_-]+');
                Route::delete('line-patrol/segments/{segment}/positions/{source}/{sourceId}', [LinePatrolController::class, 'deletePosition'])
                    ->where('segment', '[A-Za-z0-9_-]+')
                    ->where('source', 'assets|transformers|switchgear')
                    ->where('sourceId', '[A-Za-z0-9_-]+');

                /* Changing and removing an existing segment. Its own
                   controller because it writes, and because a delete
                   cascades through four child tables and has to be
                   recorded in audit_log before it does. */
                Route::patch('segments/{segment}', [SegmentEditController::class, 'update'])
                    ->where('segment', '[A-Za-z0-9_-]+')->middleware('permission:records.update');
                Route::delete('segments/{segment}', [SegmentEditController::class, 'destroy'])
                    ->where('segment', '[A-Za-z0-9_-]+')->middleware('permission:records.delete');

                // Loading a spreadsheet of segments. Its own controller
                // because it writes to the register.
                Route::post('import', [SegmentImportController::class, 'import'])
                    ->middleware('permission:records.create');


                Route::post('assets/records', [AssetExplorerController::class, 'storeRecords'])
                    ->middleware('permission:records.create');

                Route::post('transformers', [TransformerEntryController::class, 'store'])
                    ->middleware('permission:records.create');
                Route::post('switchgear', [SwitchgearEntryController::class, 'store'])
                    ->middleware('permission:records.create');
                Route::put('transformers/{transformer}', [TransformerEntryController::class, 'update'])
                    ->where('transformer', '[A-Za-z]{2,5}-\d+')->middleware('permission:records.update');
                Route::delete('transformers/{transformer}', [TransformerEntryController::class, 'retire'])
                    ->where('transformer', '[A-Za-z]{2,5}-\d+')->middleware('permission:records.delete');
                Route::post('feeders', [FeederController::class, 'store'])
                    ->middleware('permission:records.create');
                Route::put('feeders/{feeder}', [FeederController::class, 'update'])
                    ->where('feeder', '[A-Za-z]{2,5}-\d+')->middleware('permission:records.update');
                Route::delete('feeders/{feeder}', [FeederController::class, 'retire'])
                    ->where('feeder', '[A-Za-z]{2,5}-\d+')->middleware('permission:records.delete');

                Route::post('reports/save', [SpreadsheetController::class, 'saveReport'])
                    ->middleware('permission:reports.export');
            });
    });

Route::middleware(['auth:sanctum', 'account.ready', 'role:ADMIN', 'permission:records.create'])
    ->group(function () {
        Route::post('areas', [NetworkLocationController::class, 'storeArea']);
        Route::post('cscs', [NetworkLocationController::class, 'storeCsc']);
    });
});