# API endpoints (v1)

All routes are prefixed with `/api` and require `auth:sanctum` unless noted.

## Hierarchy (read-only)
- `GET /areas` — list all areas, with depots
- `GET /areas/{id}`
- `GET /depots` — list all depots, with area
- `GET /depots/{id}` — with feeders + assets
- `GET /feeders` — list all feeders, with depot
- `GET /feeders/{id}` — with assets + line segments
- `GET /asset-categories` — with asset types
- `GET /asset-types` — with category

## Asset register
- `GET /assets?depot_id=&asset_type_id=&status=` — filterable, paginated
- `POST /assets` — create
- `GET /assets/{id}` — with type, depot, feeder, maintenance logs
- `PUT /assets/{id}` — update
- `DELETE /assets/{id}`

## Dashboard record management
- `POST /network/areas` — add an area with `province_id`, `area_code`, and `area_name`; `area_no` is assigned automatically
- `POST /network/cscs` — add a CSC with `area_id`, `csc_code`, `csc_name`, and optional `page_no`
- `POST /network/transformers` — add an individual transformer
- `PUT /network/transformers/{transformer}` — edit transformer details and status
- `DELETE /network/transformers/{transformer}` — retire a transformer without deleting its record
- `GET /feeders` — list feeder records
- `POST /network/feeders` — add a feeder
- `PUT /network/feeders/{feeder}` — edit feeder details and status
- `DELETE /network/feeders/{feeder}` — retire a feeder without deleting linked segments

All write routes require ADMIN, AREA_ENGINEER, or ENGINEER. Retired records
remain available for history; editing a retired record can restore it.
Area and CSC creation routes also require ADMIN, AREA_ENGINEER, or ENGINEER.

## Maintenance
- `POST /maintenance-logs` — log an install/repair/inspect/replace action
- `GET /assets/{id}/logs` — history for one asset

## Line patrolling
- `GET /network/form-options` — feeder options used to select a line
- `GET /network/segments?feeder_id=` — segments for the selected feeder
- `GET /network/map-images` and `GET /network/segment-map-points?segment_no=` — stored PDF maps and segment map markers
- `GET /network/line-patrol/segments/{segment}/assets` — assets assigned to the segment or its endpoint nodes; accepts an optional `search`
- `GET /network/line-patrol/segments/{segment}/patrols?source=&source_id=` — recent history for one attached asset
- `POST /network/line-patrol/segments/{segment}/patrols` — record condition, date, and notes for an asset with a saved map position
- `PUT /network/line-patrol/segments/{segment}/positions` and `DELETE /network/line-patrol/segments/{segment}/positions/{source}/{sourceId}` — manage asset positions on an uploaded PDF (ADMIN, AREA_ENGINEER, or ENGINEER)

## Dashboard (roll-ups)
- `GET /dashboard/depot-summary` — full category/type breakdown per depot
- `GET /dashboard/depot-totals` — one number per depot
- `GET /dashboard/area-totals` — one number per area
- `GET /dashboard/province-total` — single province-wide total
- `GET /dashboard/line-lengths` — conductor length totals, depot-wise
- `GET /dashboard/last-activity` — most recent action per asset (handover tracking)
