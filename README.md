# CEB Uva Province — Network Asset Management System

Frontend: React + Bootstrap · Backend: PHP/Laravel · DB: MySQL/phpMyAdmin
Local env: Apache/XAMPP · GIS: ArcGIS Pro + ArcGIS Maps SDK for JS · Charts: Chart.js

## Setup

### 1. Database
1. Start MySQL (via XAMPP).
2. In phpMyAdmin, import `database/ceb_uva_ams.sql`. This is the canonical
   schema and data dump; it creates the tables, dashboard views, five areas,
   seventeen service centres, and asset catalogue.

### 2. Backend (Laravel)
```
cd backend
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate        # adds scoped-auth columns and role permissions
php artisan db:seed        # creates role permissions and a one-time bootstrap Admin if needed
php artisan serve
```
The canonical SQL import must be done first; the legacy migrations do not
reconstruct the operational schema. The bootstrap Admin password is printed
once by the seeder and must be changed on first login. See
[`docs/auth-setup.md`](./docs/auth-setup.md) for production settings, test
accounts, role permissions, and the complete setup sequence.

### 3. Frontend (React)
```
cd frontend
npm install
npm start
```

## Structure
See `docs/project_structure.md` for the full folder layout and build order,
and `docs/api-spec.md` for the REST endpoints.

## Notes
- `assets.segment_no` is a human-readable field code (matches your as-built
  diagram references) kept alongside the numeric `asset_id` primary key.
- Dashboard totals (`vw_depot_totals`, `vw_area_totals`, `vw_province_total`)
  are SQL views — the depot -> area -> province roll-up happens in the
  database, not in PHP or React.
