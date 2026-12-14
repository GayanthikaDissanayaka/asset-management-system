# Where the data goes

Every place this application writes to the database, and what it writes.

Read it as: **screen → endpoint → tables → columns**. Each write endpoint
carries the same map as a comment above its method, so the answer is also
in the code you are reading when you need it.

Nothing else writes. Everything not listed here is a `SELECT`.

---

## 1. Record assets against a CSC

| | |
|---|---|
| **Screen** | Assets page → **+ Add assets** |
| **File** | `frontend/src/pages/Assets/AddAssetsDialog.jsx` |
| **Endpoint** | `POST /api/network/assets/records` |
| **Handler** | `AssetExplorerController::storeRecords()` |
| **Who may** | roles allowed to write network data |

**One row per line of the form, in one transaction, in the table for the
line's category:**

| Category | Table | Key |
|---|---|---|
| Pole | `poles` | `pole_id` — `POL-00016` |
| Powerline | `power_lines` | `line_id` — `PWL-00030` |
| Generators | `generators` | `generator_id` — `GEN-00004` |
| anything else (Gantry, substations) | `assets` | `asset_id` — `AST-0074` |
| Switchgear | refused here — see section 2a | |

`poles`, `power_lines` and `generators` take the same values as `assets`
below where they have the column (no `asset_code`, `capacity_kva`; only
`power_lines` has `unit_of_measure`). They have no audit trigger, so the
handler writes their `audit_log` row itself.

Rows in those three tables carrying `asset_id` are copies of `assets` rows
made when the tables were created. `AssetRegister` reads only the rows
without `asset_id`, because the `assets` originals are still counted.

### `assets` — current state, edited later

| Column | Comes from |
|---|---|
| `asset_id` | **generated** by `IdSequence::next('assets')` — `AST-0072` |
| `asset_code` | **generated**: `{csc_code}-{type_code}-{next number}` (assets only) |
| `asset_type_id` | the line's Asset type dropdown |
| `csc_id` | the CSC dropdown (one CSC for the whole form) |
| `quantity` | the line's Quantity box |
| `unit_of_measure` | **the asset-type catalogue**, never the request |
| `capacity_kva` | the line's kVA box, where the type has one |
| `install_date`, `remarks` | the form footer, shared by every line |
| `condition_status` | the line's Condition dropdown, else `UNKNOWN` |
| `status` | fixed `ACTIVE` |
| `created_by`, `updated_by` | the signed-in user |
| `node_id`, `segment_id` | `NULL` — this route records holdings, not placement |

### `assets_used` — history, never edited

Same figures again, plus `batch_ref` (one random reference for the whole
submission) and `recorded_by`. `assets` answers *what is held now*;
`assets_used` answers *what was entered, when, by whom*. They are written
in one transaction so they cannot disagree.

> **Why `unit_of_measure` is not taken from the request:** poles are counted
> in `nos` and line is measured in `km`. If the browser could choose the
> unit, one mistaken request would put kilometres in a column every
> roll-up adds up as a count.

---

## 2. Record transformers

| | |
|---|---|
| **Screen** | Assets page → **+ Add assets** → a transformer type |
| **File** | `frontend/src/pages/Assets/AddAssetsDialog.jsx` |
| **Endpoint** | `POST /api/network/transformers` |
| **Handler** | `TransformerEntryController::store()` |

Transformers have their own register because each unit is an individual
thing with a serial number, not a quantity.

### `transformers` — one row per physical unit

| Column | Comes from |
|---|---|
| `old_sin_no`, `new_sin_no` | the line's SIN boxes (blank → `NULL`) |
| `transformer_no` | the line's Serial number box |
| `substation_name` | the line's Substation box |
| `transformer_type` | **derived** from the chosen asset type's `type_code` |
| `capacity_kva`, `manufacturer` | the line's boxes |
| `csc_id` | the CSC dropdown |
| `quantity` | fixed `1` — a row is one unit |
| `source_file` | fixed `dashboard-entry`, so entered rows can be told from imported ones |

### `assets_used`

The same entry in the history log, with `transformer_id` pointing at the
row just created and `asset_id` left `NULL`.

---

## 2a. Record switchgear

| | |
|---|---|
| **Screen** | Assets page → **+ Add assets** → a switchgear type |
| **File** | `frontend/src/pages/Assets/AddAssetsDialog.jsx` |
| **Endpoint** | `POST /api/network/switchgear` |
| **Handler** | `SwitchgearEntryController::store()` |

Like transformers, each switch is one unit known by the code on it. A
switch code already in the register is refused.

### `switchgear` — one row per physical unit

| Column | Comes from |
|---|---|
| `switchgear_id` | **generated** by `IdSequence::next('switchgear')` — `SWG-01356` |
| `switch_code` | the line's Switch code box |
| `switch_name` | the line's Name box (blank → `NULL`) |
| `nearest_substation` | the line's Nearest substation box (blank → `NULL`) |
| `asset_type_id` | the line's Asset type dropdown |
| `csc_id` | the CSC dropdown |
| `remarks` | the form footer |
| `status` | fixed `ACTIVE` |
| `source_file` | fixed `dashboard-entry` |

The table has no condition or install-date column, so those are not kept
for switchgear. One `audit_log` row per switch is written by the handler.

---

## 3. Record an HV segment

| | |
|---|---|
| **Screen** | HV Length → Network Register → **+ HV Length** |
| **File** | `frontend/src/pages/Dashboard/Components/AddSegmentDialog.jsx` |
| **Endpoint** | `POST /api/network/segments` |
| **Handler** | `NetworkController::storeSegment()` |

**Writes up to three tables in one transaction.**

### `segment_register` — one row per segment

| Column | Comes from |
|---|---|
| `segment_register_id` | **generated** by `IdSequence::next('segment_register')` — `SRG-01328` |
| `segment_code` | the Segment code box — **unique per CSC** |
| `csc_id` | **derived**: the CSC holding the largest share of the length |
| `feeder_id` | the Feeder dropdown |
| `length_km` | **derived**: the sum of every CSC portion entered |
| `voltage_level` | the Voltage dropdown, else `33kV` |
| `status` | the Status dropdown, else `ACTIVE` |
| `source_file` | fixed `dashboard-entry` |

### `segment_csc` — only when the segment crosses a boundary

One row per CSC with the kilometres inside that CSC. A segment wholly
inside one CSC gets **no** rows here: `v_segment_csc_share` falls back to
the register row, so writing one portion would duplicate it.

This is what makes area and province totals reconcile — a run crossing
from one area into another contributes only its own part to each.

### `segment_asset` — what the segment carries

One row per line of the form: `asset_type_id`, `quantity`, and
`unit_of_measure` **read from the asset-type catalogue**, as above.

---

## 4. Import a spreadsheet of segments

| | |
|---|---|
| **Screen** | Dashboard sidebar → **Import** |
| **File** | `frontend/src/pages/Dashboard/Components/ImportDialog.jsx` |
| **Endpoint** | `POST /api/network/import` |
| **Handler** | `SegmentImportController::import()` |

Writes the **same three tables** as §3, row by row, with `source_file`
set to the uploaded file's name instead of `dashboard-entry`.

Runs as a preview first: nothing is written until the request says to
apply it. A segment code that already exists for the same CSC is
reported as a clash and skipped, not overwritten.

---

## 5. Save a report into the project

| | |
|---|---|
| **Screen** | Reports page → **Save to project** |
| **File** | `frontend/src/pages/Reports/ReportsPage.jsx` |
| **Endpoint** | `POST /api/network/reports/save` |
| **Handler** | `SpreadsheetController::saveReport()` |

Writes an Excel **file** to a per-user folder under `reports/`. Each signed-in
reader can list and download only their own saved reports; the generated files
are excluded from version control.

---

## 6. Accounts

| Screen | Endpoint | Writes |
|---|---|---|
| Public registration | `POST /api/auth/register` | Adds a pending Guest account |
| Registration options | `GET /api/auth/registration-options` | Reads areas and requestable roles |
| Sign in | `POST /api/auth/login` | Session |
| Set new password | `POST /api/auth/change-password` | `users.password_hash`, `users.must_change_password` |
| Sign out | `POST /api/auth/logout` | Ends current session |
| Admin user management | `POST /api/admin/users` | Creates users with one-time temporary credentials |
| Reset password | `POST /api/admin/users/{userId}/reset-password` | Sets a new temporary password and requires change |
| Approvals dialog | `POST /api/admin/users/{user}/approve` · `/decline` | Updates user status and scope |
| Notification bell | `POST /api/notifications/{id}/read` · `/read-all` | `notifications.read_at` |

Self-registered accounts are limited to the public summary until an Admin
approves the requested role and assigns scope. They cannot select their active
role or scope. Admin user creation and password resets remain Admin-only;
temporary passwords are returned once and only their hashes are stored.

## 7. Record a line patrol

| | |
|---|---|
| **Screen** | Dashboard → **Line Patrolling** |
| **File** | `frontend/src/pages/LinePetrol/LinePetrol.jsx` |
| **Endpoints** | `GET /api/network/segments`, `GET /api/network/map-images`, `/api/network/line-patrol/...` |
| **Who may** | any signed-in user may record a patrol; ADMIN, AREA_ENGINEER, and ENGINEER may add or remove diagram positions |

The screen loads the selected feeder's real segments, reuses their uploaded
PDFs and segment markers, and lists assets assigned to the segment or its
endpoint nodes. Asset positions are stored in
`line_patrol_asset_positions`; a patrol can be recorded only after the asset
has a diagram position. Patrol condition, date, notes, and the signed-in
recorder are appended to `line_patrol_records`. A patrol does not overwrite
the asset register's current condition.

The additive schema is in
`backend/database/migrations/2026_10_05_000002_create_line_patrol_tables.php`.
If the database was imported from SQL and the historical migrations are still
pending, run this migration alone from `backend/`:

```sh
php artisan migrate --path=database/migrations/2026_10_05_000002_create_line_patrol_tables.php
```

## 8. Manage transformers and feeders from the dashboard

| Screen | Endpoints | Effect |
|---|---|---|
| Dashboard → Transformers tile → **Manage transformers** | `POST` / `PUT` / `DELETE /api/network/transformers...` | Add or edit an individual transformer; Delete marks it `RETIRED` |
| Dashboard → Feeders tab → **Manage feeders** | `GET /api/feeders`; `POST` / `PUT` / `DELETE /api/network/feeders...` | Add or edit feeder details; Delete marks it `RETIRED` |

Both records stay in the database so linked segments and history are
preserved. A retired transformer no longer contributes to active
transformer totals; a retired feeder remains linked to existing segments
but is omitted from feeder choices for new segment entries. These writes
are restricted to ADMIN, AREA_ENGINEER, and ENGINEER and are recorded in
`audit_log`.

---

## The rule the write paths follow

**The browser sends what the user typed. It never sends what the
database can work out for itself.**

Primary keys are part of that. They are codes now (`SRG-01328`), and
`IdSequence` allocates every one inside the same transaction as the
insert — a request cannot choose its own key.

Units of measure, asset codes, `source_file`, the owning CSC of a
crossing segment, totals and timestamps are all decided on the server —
from the catalogue, from the other values in the request, or from the
signed-in user. A request cannot set them even by trying.

That is why a bad or hostile request can produce a wrong *entry*, but not
a row that breaks the roll-ups everyone reads.
