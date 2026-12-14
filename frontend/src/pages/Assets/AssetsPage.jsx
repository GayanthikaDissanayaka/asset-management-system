import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom';

import axiosClient from '../../api/axiosClient';
import DataTable from '../../components/Components/DataTable';
import { num, formatNumber } from '../../components/Components/data';
import { useCurrentUser, canWriteNetwork } from '../../components/Components/session';
import GlobalSearch from '../../components/Components/GlobalSearch';

import TransformerDialog from '../Transformers/TransformerDialog';
import ConductorSummary from '../Reports/ConductorSummary';
import AddAssetsDialog from './AddAssetsDialog';

import edlMark from '../Auth/edl-mark.png';

import '../Dashboard/Dashbord.css';
import './assets.css';

/*
 * The headline figures, and the table behind each.
 *
 * A tile is deliberately one number with one line under it — that is all
 * a page should ask someone to read before they have chosen what they
 * came for. Selecting it switches the panel below to the table that
 * number came from, which is the whole shape of this page: a short
 * summary first, working detail on request.
 */
const TOTAL_TILES = [
  {
    kind: 'records',
    label: 'Asset records',
    accent: 'accent-1',
    value: (s) => formatNumber(s?.records),
    hint: (s, filtered) =>
      filtered ? 'Matching the filters' : 'Across the whole province',
  },
  {
    kind: 'counted',
    label: 'Counted items',
    accent: 'accent-2',
    value: (s) => (
      <>
        {formatNumber(s?.counted_units)} <em className="ax-unit">nos</em>
      </>
    ),
    hint: () => 'Transformers, switches, poles and plant',
  },
  {
    kind: 'line',
    label: 'Line recorded',
    accent: 'accent-3',
    value: (s) => (
      <>
        {formatNumber(s?.line_km, 3)} <em className="ax-unit">km</em>
      </>
    ),
    hint: () => 'Conductor and line, kept apart',
  },
  {
    kind: 'transformers',
    label: 'Transformers',
    accent: 'accent-4',
    value: (s) => formatNumber(s?.transformers),
    hint: (s) => `${formatNumber(s?.switchgear)} switchgear beside them`,
  },
  {
    kind: 'spread',
    label: 'Spread',
    accent: 'accent-5',
    value: (s) => (
      <>
        {formatNumber(s?.csc_count)} <em className="ax-unit">CSCs</em>
      </>
    ),
    hint: (s) =>
      `in ${formatNumber(s?.area_count)} areas · ${formatNumber(
        s?.type_count
      )} asset types`,
  },
];

const RECORD_DETAIL_COLUMNS = [
  { key: 'asset_code', label: 'Asset' },
  { key: 'type_name', label: 'Type' },
  { key: 'category_name', label: 'Main asset' },
  {
    key: 'quantity',
    label: 'Quantity',
    numeric: true,
    render: (row) => (
      <>
        {formatNumber(row.quantity, row.unit_of_measure === 'km' ? 3 : 0)}{' '}
        <em className="ax-unit">{row.unit_of_measure}</em>
      </>
    ),
  },
  { key: 'csc_name', label: 'CSC' },
  { key: 'source', label: 'Source' },
  { key: 'recorded_at', label: 'Recorded' },
];

const COUNTED_DETAIL_COLUMNS = [
  { key: 'category_name', label: 'Component' },
  { key: 'quantity', label: 'Items', numeric: true, total: 'sum' },
  { key: 'records', label: 'Records', numeric: true, total: 'sum' },
];

const SPREAD_DETAIL_COLUMNS = [
  { key: 'group_name', label: 'CSC' },
  { key: 'group_code', label: 'Code' },
  { key: 'records', label: 'Records', numeric: true, total: 'sum' },
  { key: 'type_count', label: 'Types', numeric: true },
  { key: 'counted_qty', label: 'Counted items', numeric: true, total: 'sum' },
  { key: 'line_km', label: 'Line km', numeric: true, decimals: 3, total: 'sum' },
];

const DETAIL_TITLES = {
  records: 'Asset records',
  counted: 'Counted items',
  transformers: 'Transformers',
  spread: 'Service centre spread',
};

const EMPTY_FILTERS = {
  provinceId: '',
  areaId: '',
  cscId: '',
  categoryId: '',
  assetTypeId: '',
  conductorType: '',
  condition: '',
  search: '',
};

const PAGE_CSS = `
/* ==========================================================
   Assets page  (AssetsPage.jsx)  --  clearer layout and style

   Loaded AFTER assets.css, so these rules win. Everything is
   scoped to .ax-page, so no other page is affected.
   ========================================================== */

.dashboard-page.ax-page {
  --ax-ink: #1f1218;
  --ax-muted: #6b5560;
  --ax-line: #ebe1e6;
  --ax-tint: #f8eef2;
  --ax-maroon: #6b002c;
  --ax-maroon-dark: #54001f;
  --ax-card: #ffffff;
  --ax-radius: 14px;
  --ax-shadow: 0 1px 2px rgba(31, 18, 24, 0.04), 0 2px 8px rgba(31, 18, 24, 0.04);
  --ax-shadow-lift: 0 10px 28px rgba(31, 18, 24, 0.11);
  --ax-focus: 0 0 0 3px rgba(107, 0, 44, 0.16);

  /* One even step between every section; the sections set no margins. */
  gap: 16px;
}

/* Every card on the page shares one surface: border, radius, shadow. */
.ax-page .dashboard-card,
.ax-page .ax-bar,
.ax-page .ax-filters,
.ax-page .ax-overview > .rp-cd {
  border: 1px solid var(--ax-line);
  border-radius: var(--ax-radius);
  box-shadow: var(--ax-shadow);
}

/* ---------------------------------------------------------
   Header: one quiet style for navigation, yellow for the
   one action that adds something
   --------------------------------------------------------- */

.ax-page .dashboard-header {
  padding: 12px 16px;
  border-radius: 16px;
}

.ax-page .dashboard-titles h1 {
  font-size: 20px;
  font-weight: 700;
  letter-spacing: -0.015em;
}

.ax-page .dashboard-titles p { font-size: 12px; }

.ax-page .dashboard-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.ax-page .dashboard-actions .approvals-button,
.ax-page .dashboard-actions .refresh-button,
.ax-page .ax-add-button {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-height: 38px;
  padding: 0 15px;
  font: inherit;
  font-size: 13px;
  font-weight: 600;
  white-space: nowrap;
  border-radius: 10px;
  cursor: pointer;
  transition: background 0.15s, border-color 0.15s, box-shadow 0.15s, filter 0.15s;
}

.ax-page .dashboard-actions .approvals-button,
.ax-page .dashboard-actions .refresh-button {
  color: #fff;
  background: rgba(255, 255, 255, 0.1);
  border: 1px solid rgba(255, 255, 255, 0.28);
  filter: none;
}

.ax-page .dashboard-actions .approvals-button:hover,
.ax-page .dashboard-actions .refresh-button:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.2);
  border-color: rgba(255, 255, 255, 0.55);
}

.ax-page .ax-add-button {
  font-weight: 700;
  color: var(--dash-maroon-deep);
  background: var(--dash-yellow);
  border: 1px solid var(--dash-yellow-deep);
  box-shadow: 0 2px 10px rgba(0, 0, 0, 0.18);
}

.ax-page .ax-add-button:hover:not(:disabled) {
  filter: brightness(1.05);
  box-shadow: 0 4px 14px rgba(0, 0, 0, 0.22);
}

.ax-page .ax-add-button:disabled {
  color: rgba(255, 255, 255, 0.7);
  background: transparent;
  border: 1px dashed rgba(255, 255, 255, 0.4);
  box-shadow: none;
  cursor: not-allowed;
}

/* ---------------------------------------------------------
   Global search
   --------------------------------------------------------- */

.ax-page .ax-global-search {
  display: flex;
  flex-wrap: nowrap;
  align-items: center;
  gap: 0.75rem;
  padding: 10px 16px;
}

.ax-page .ax-global-search .gs {
  flex: 1 1 0;
  width: 100%;
  min-width: 0;
  max-width: none;
  margin: 0;
}

.ax-page .ax-global-search .ax-add-button {
  flex: 0 0 auto;
}

.ax-page .ax-global-search .gs-field {
  background: #fff;
  border-color: #d8c9cf;
}

.ax-page .ax-global-search .gs-icon,
.ax-page .ax-global-search .gs-input {
  color: var(--ax-ink);
}

.ax-page .ax-global-search .gs-input::placeholder {
  color: var(--ax-muted);
}

.ax-page .rp-cd-title h2 {
  font-size: 15px;
  font-weight: 700;
  letter-spacing: -0.01em;
  color: var(--ax-ink);
}

/* ---------------------------------------------------------
   Filters: one tidy card, a grid of equal fields,
   and a footer row for Download / Clear
   --------------------------------------------------------- */

.ax-page .ax-filters {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
  gap: 0.9rem 1rem;
  align-items: end;
  margin: 1rem 0;
  padding: 1.1rem 1.25rem;
  background: var(--ax-card);
  border: 1px solid var(--ax-line);
  border-radius: 14px;
  box-shadow: 0 1px 2px rgba(31, 18, 24, 0.04);
}

.ax-page .ax-filter {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
  min-width: 0;
}

.ax-page .ax-filter > span {
  font-size: 0.7rem;
  font-weight: 700;
  letter-spacing: 0.05em;
  text-transform: uppercase;
  color: var(--ax-muted);
}

.ax-page .ax-filter select,
.ax-page .ax-filter input {
  width: 100%;
  min-height: 40px;
  box-sizing: border-box;
  padding: 0.5rem 0.7rem;
  font: inherit;
  font-size: 0.9rem;
  color: var(--ax-ink);
  background: #fff;
  border: 1px solid #d8c9cf;
  border-radius: 10px;
}

.ax-page .ax-filter select:focus,
.ax-page .ax-filter input:focus {
  outline: none;
  border-color: var(--ax-maroon);
  box-shadow: 0 0 0 3px rgba(107, 0, 44, 0.14);
}

/* The search box gets more room than a dropdown. */
.ax-page .ax-filter-grow {
  grid-column: span 2;
}

/* Download controls sit on their own row, set apart by a thin line. */
.ax-page .ax-filter-download {
  grid-column: span 2;
  padding-top: 0.9rem;
  border-top: 1px solid var(--ax-line);
}

.ax-page .ax-filter-actions {
  flex-direction: row;
  align-items: center;
  gap: 0.6rem;
  padding-top: 0.9rem;
  border-top: 1px solid var(--ax-line);
}

.ax-page .ax-filter-actions button {
  min-height: 40px;
}

/* The line saying which type is being shown. */
.ax-page .ax-active-filter {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  margin: 0 0 1rem;
  padding: 0.6rem 1rem;
  font-size: 0.9rem;
  color: var(--ax-ink);
  background: var(--ax-tint);
  border: 1px solid #ecd3dd;
  border-left: 4px solid var(--ax-maroon);
  border-radius: 10px;
}

/* ---------------------------------------------------------
   Summary cards: five clear tiles, each with a colour bar
   --------------------------------------------------------- */

.ax-page .summary-cards.ax-totals {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 0.75rem;
  margin: 0;
}

/* Keep the summary row compact; details are shown only after a tile is
   selected. */
.ax-page .ax-overview {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-items: start;
  gap: 1rem;
  margin: 0;
}

.ax-page .ax-overview > .rp-cd { margin: 0; }

/* One tile style for all five: a white surface, the figure in ink, and
   the dashboard's thin colour edge (Dashbord.css, .summary-card::before)
   telling the tiles apart. The thick 5px bars that used to sit here made
   the row read as five unrelated widgets. */
.ax-page .summary-cards.ax-totals .summary-card {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  min-width: 0;
  gap: 0.4rem;
  padding: 1rem 1.15rem 1.05rem;
  font: inherit;
  text-align: left;
  color: var(--ax-ink);
  background: var(--ax-card);
  border: 1px solid var(--ax-line);
  border-radius: var(--ax-radius);
  box-shadow: var(--ax-shadow);
  cursor: pointer;
  transition: box-shadow 0.15s ease, transform 0.15s ease, border-color 0.15s ease;
}

.ax-page .summary-cards.ax-totals .summary-card:hover {
  border-color: rgba(107, 0, 44, 0.28);
  box-shadow: var(--ax-shadow-lift);
  transform: translateY(-1px);
}

.ax-page .summary-cards.ax-totals .summary-card:focus-visible {
  outline: none;
  border-color: var(--ax-maroon);
  box-shadow: var(--ax-focus);
}

.ax-page .summary-cards.ax-totals .summary-card.is-selected {
  border-color: var(--ax-maroon);
  box-shadow: 0 0 0 2px rgba(107, 0, 44, 0.1), var(--ax-shadow);
}

.ax-page .summary-card .summary-label {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  width: 100%;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--ax-muted);
}

/* Always shown: a touch screen has no hover to reveal it. */
.ax-page .summary-card .summary-more {
  margin-left: auto;
  font-size: 0.72rem;
  font-weight: 600;
  letter-spacing: 0;
  text-transform: none;
  color: var(--ax-muted);
  opacity: 1;
  transition: color 0.15s ease;
}

.ax-page .summary-card:hover .summary-more,
.ax-page .summary-card:focus-visible .summary-more {
  color: var(--ax-maroon);
}

.ax-page .summary-card .summary-value {
  font-size: 1.75rem;
  font-weight: 750;
  line-height: 1.15;
  letter-spacing: -0.02em;
  font-variant-numeric: tabular-nums;
  color: var(--ax-ink);
}

.ax-page .summary-card .ax-unit {
  margin-left: 2px;
  font-size: 0.85rem;
  font-style: normal;
  font-weight: 600;
  letter-spacing: 0;
  color: var(--ax-muted);
}

.ax-page .summary-card .summary-hint {
  font-size: 0.82rem;
  line-height: 1.4;
  color: var(--ax-muted);
}

/* ---------------------------------------------------------
   Main panel: segmented tabs, summary text, tables
   --------------------------------------------------------- */

.ax-page .ax-main {
  padding: 1.1rem 1.25rem 1.25rem;
  background: var(--ax-card);
  border: 1px solid var(--ax-line);
  border-radius: 14px;
  box-shadow: 0 1px 2px rgba(31, 18, 24, 0.04);
}

.ax-page .register-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem 1rem;
  margin-bottom: 0.9rem;
}

.ax-page .register-toolbar-right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.75rem;
}

.ax-page .register-tabs {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 0.25rem;
  padding: 0.25rem;
  background: #f3e9ed;
  border-radius: 12px;
}

.ax-page .register-tab {
  padding: 0.45rem 0.95rem;
  font: inherit;
  font-size: 0.88rem;
  font-weight: 600;
  color: var(--ax-muted);
  background: transparent;
  border: 0;
  border-radius: 9px;
  cursor: pointer;
}

.ax-page .register-tab:hover {
  color: var(--ax-ink);
}

.ax-page .register-tab.is-active {
  color: var(--ax-maroon);
  background: #fff;
  box-shadow: 0 1px 3px rgba(31, 18, 24, 0.16);
}

.ax-page .register-summary {
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--ax-muted);
}

/* The explanatory line under the tabs: a calm note, not body text. */
.ax-page .ax-view-hint {
  margin: 0 0 1rem;
  padding: 0.7rem 1rem;
  font-size: 0.86rem;
  line-height: 1.5;
  color: var(--ax-muted);
  background: #faf6f8;
  border-left: 3px solid #e3c9d4;
  border-radius: 8px;
}

/* ---------------------------------------------------------
   Tables
   --------------------------------------------------------- */

.ax-page .depot-table {
  width: 100%;
  border-collapse: collapse;
}

.ax-page .depot-table thead th {
  padding: 0.65rem 0.8rem;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.05em;
  text-transform: uppercase;
  color: var(--ax-muted);
  background: #faf6f8;
  border-bottom: 1px solid var(--ax-line);
}

.ax-page .depot-table tbody td {
  padding: 0.7rem 0.8rem;
  font-size: 0.92rem;
  vertical-align: middle;
  color: var(--ax-ink);
  border-bottom: 1px solid #f1e8ec;
}

.ax-page .depot-table tbody tr:hover td {
  background: var(--ax-tint);
}

.ax-page .depot-name {
  display: block;
  font-weight: 700;
  color: var(--ax-ink);
}

.ax-page .depot-code {
  display: block;
  margin-top: 0.1rem;
  font-size: 0.78rem;
  color: var(--ax-muted);
}

.ax-page .numeric {
  font-variant-numeric: tabular-nums;
}

/* ---------------------------------------------------------
   Pager
   --------------------------------------------------------- */

.ax-page .ax-pager {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 1rem;
  margin-top: 1rem;
  font-size: 0.88rem;
  color: var(--ax-muted);
}

/* The same paging beside the record count, above the table. */
.ax-page .ax-pager-inline {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
}

.ax-page .ax-more-types {
  margin: 0.6rem 0 0;
}

/* ---------------------------------------------------------
   Smaller screens
   --------------------------------------------------------- */

@media (max-width: 720px) {
  .ax-page .ax-filters {
    grid-template-columns: 1fr;
    padding: 1rem;
  }

  .ax-page .ax-filter-grow,
  .ax-page .ax-filter-download {
    grid-column: auto;
  }

  .ax-page .summary-cards.ax-totals {
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 0.4rem;
  }

  .ax-page .summary-cards.ax-totals .summary-card {
    padding: 0.6rem 0.45rem;
  }

  .ax-page .summary-card .summary-more {
    display: none;
  }

  .ax-page .summary-card .summary-value {
    font-size: clamp(0.9rem, 3.8vw, 1.25rem);
  }

  .ax-page .summary-card .summary-hint {
    font-size: 0.68rem;
    line-height: 1.25;
  }

  .ax-page .register-tabs {
    width: 100%;
  }

  .ax-page .register-tab {
    flex: 1 1 auto;
    text-align: center;
  }
}

@media (max-width: 540px) {
  .ax-page .ax-global-search {
    flex-wrap: wrap;
  }

  .ax-page .ax-global-search .gs {
    flex: 1 1 100%;
  }

  .ax-page .ax-global-search .ax-add-button {
    margin-left: auto;
  }
}

@media (max-width: 420px) {
  .ax-page .summary-cards.ax-totals {
    gap: 0.25rem;
  }

  .ax-page .summary-cards.ax-totals .summary-card {
    padding: 0.45rem 0.25rem;
  }

  .ax-page .summary-card .summary-label {
    font-size: 0.55rem;
    letter-spacing: 0.02em;
  }

  .ax-page .summary-card .summary-value {
    font-size: clamp(0.72rem, 3.5vw, 0.9rem);
  }

  .ax-page .summary-card .summary-hint {
    font-size: 0.58rem;
  }
}

/* ==========================================================
   Asset hierarchy  (AssetHierarchy.jsx)
   Main asset cards  >  asset type rows  >  conductor rows
   ========================================================== */

.ah {
  --ah-ink: #1f1218;
  --ah-muted: #6b5560;
  --ah-line: #e8dde2;
  --ah-tint: #f8eef2;
  --ah-maroon: #6b002c;
  display: flex;
  flex-direction: column;
  gap: 0.7rem;
}

.ah-tools {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}

/* ---------- main asset card ---------- */

.ah-cat {
  background: #fff;
  border: 1px solid var(--ah-line);
  border-radius: 14px;
  box-shadow: 0 1px 2px rgba(31, 18, 24, 0.04);
  overflow: hidden;
}

.ah-cat.is-open {
  border-color: #dcc3cd;
}

.ah-cat-head {
  display: flex;
  align-items: center;
  gap: 0.8rem;
  width: 100%;
  padding: 0.95rem 1.1rem;
  font: inherit;
  text-align: left;
  color: var(--ah-ink);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.ah-cat-head:hover {
  background: #fbf6f8;
}

.ah-chev {
  display: inline-block;
  width: 1rem;
  font-size: 1.4rem;
  line-height: 1;
  color: var(--ah-muted);
  transition: transform 0.15s ease;
}

.ah-chev-sm {
  font-size: 1.1rem;
  margin-right: 0.35rem;
}

.ah-cat.is-open > .ah-cat-head .ah-chev,
.ah-type.is-open > .ah-type-row .ah-chev {
  transform: rotate(90deg);
}

.ah-cat-title {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.ah-cat-title strong {
  font-size: 1.02rem;
  font-weight: 700;
}

.ah-cat-title small {
  font-size: 0.8rem;
  color: var(--ah-muted);
}

.ah-cat-total {
  font-size: 1.25rem;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.ah-cat-total em,
.ah-type-val em {
  font-size: 0.8rem;
  font-style: normal;
  font-weight: 600;
  color: var(--ah-muted);
}

.ah-plus {
  color: var(--ah-muted);
  font-weight: 600;
}

/* ---------- asset type rows ---------- */

.ah-types {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  margin: 0;
  padding: 0 1.1rem 1rem 2.6rem;
  list-style: none;
}

.ah-type-row {
  display: grid;
  grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr) auto 2.6rem;
  align-items: center;
  gap: 0.9rem;
  width: 100%;
  padding: 0.6rem 0.75rem;
  font: inherit;
  font-size: 0.92rem;
  text-align: left;
  color: var(--ah-ink);
  background: #faf6f8;
  border: 1px solid transparent;
  border-radius: 10px;
  cursor: pointer;
}

.ah-type-row:hover {
  background: var(--ah-tint);
}

.ah-type.is-selected > .ah-type-row {
  background: var(--ah-tint);
  border-color: #dcb3c4;
}

.ah-type.is-muted .ah-type-name,
.ah-type.is-muted .ah-type-val {
  color: var(--ah-muted);
}

/* "Show 41 more types with nothing recorded" */
.ah-more {
  padding: 0.35rem 0 0;
}

.ah-type-name {
  display: flex;
  align-items: center;
  min-width: 0;
  font-weight: 600;
}

.ah-type-name small {
  display: block;
  font-size: 0.74rem;
  font-weight: 400;
  color: var(--ah-muted);
}

.ah-type-val {
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  text-align: right;
  white-space: nowrap;
}

.ah-type-pct {
  font-size: 0.8rem;
  color: var(--ah-muted);
  text-align: right;
}

/* ---------- share bar ---------- */

.ah-bar {
  display: block;
  height: 6px;
  background: rgba(107, 0, 44, 0.14);
  border-radius: 3px;
  overflow: hidden;
}

.ah-bar i {
  display: block;
  height: 100%;
  background: var(--ah-maroon);
  border-radius: 3px;
}

/* ---------- conductors (MV) ---------- */

.ah-kids {
  margin: 0.4rem 0 0.4rem 1.4rem;
  padding: 0.2rem 0 0.2rem 1rem;
  border-left: 2px solid #ecd3dd;
}

.ah-stack {
  display: flex;
  height: 10px;
  margin: 0.3rem 0 0.7rem;
  border-radius: 5px;
  overflow: hidden;
  background: #f3e9ed;
}

.ah-stack span {
  display: block;
  height: 100%;
}

.ah-conductors {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  margin: 0 0 0.6rem;
  padding: 0;
  list-style: none;
}

.ah-conductor {
  display: grid;
  grid-template-columns: 0.8rem minmax(0, 1fr) auto 2.6rem;
  align-items: center;
  gap: 0.75rem;
  width: 100%;
  padding: 0.45rem 0.6rem;
  font: inherit;
  font-size: 0.9rem;
  text-align: left;
  color: var(--ah-ink);
  background: transparent;
  border: 1px solid transparent;
  border-radius: 8px;
  cursor: pointer;
}

.ah-conductor:hover {
  background: var(--ah-tint);
}

.ah-conductor.is-selected {
  background: var(--ah-tint);
  border-color: #dcb3c4;
}

.ah-dot {
  width: 0.75rem;
  height: 0.75rem;
  border-radius: 3px;
}

.ah-conductor-name {
  font-weight: 600;
}

.ah-all {
  margin-top: 0.2rem;
}

/* ---------- narrow screens ---------- */

@media (max-width: 640px) {
  .ah-types {
    padding-left: 1.1rem;
  }

  .ah-type-row {
    grid-template-columns: minmax(0, 1fr) auto 2.4rem;
  }

  .ah-type-row .ah-bar {
    display: none;
  }

  .ah-cat-total {
    font-size: 1.05rem;
  }
}

/* ==========================================================
   Search bar, filter chips, tab counts, loading state
   ========================================================== */

.ax-page .ax-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.75rem;
  margin: 0;
  padding: 0.75rem;
  background: var(--ax-card);
}

.ax-page .ax-toggle {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  min-height: 42px;
  padding: 0.5rem 1rem;
  font: inherit;
  font-size: 0.9rem;
  font-weight: 600;
  color: var(--ax-ink);
  background: #fff;
  border: 1px solid #d8c9cf;
  border-radius: 10px;
  cursor: pointer;
}

.ax-page .ax-toggle:hover,
.ax-page .ax-toggle.is-open {
  background: var(--ax-tint);
  border-color: #dcb3c4;
}

.ax-page .ax-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 1.3rem;
  height: 1.3rem;
  padding: 0 0.3rem;
  font-size: 0.72rem;
  font-weight: 700;
  color: #fff;
  background: var(--ax-maroon);
  border-radius: 999px;
}

.ax-page .ax-export {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.ax-page .ax-export select {
  min-height: 42px;
  max-width: 230px;
  padding: 0.5rem 0.7rem;
  font: inherit;
  font-size: 0.88rem;
  color: var(--ax-ink);
  background: #fff;
  border: 1px solid #d8c9cf;
  border-radius: 10px;
}

.ax-page .ax-export button {
  min-height: 42px;
  padding: 0 16px;
  font-size: 0.88rem;
  white-space: nowrap;
  border-radius: 10px;
}

/* active filters */
.ax-page .ax-chips {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  margin: 0.75rem 0 0;
}

.ax-page .ax-chips-label {
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.05em;
  text-transform: uppercase;
  color: var(--ax-muted);
}

.ax-page .ax-chip {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.3rem 0.45rem 0.3rem 0.8rem;
  font: inherit;
  font-size: 0.82rem;
  color: var(--ax-ink);
  background: var(--ax-tint);
  border: 1px solid #ecd3dd;
  border-radius: 999px;
  cursor: pointer;
}

.ax-page .ax-chip span {
  color: var(--ax-muted);
}

.ax-page .ax-chip i {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 1.15rem;
  height: 1.15rem;
  font-style: normal;
  line-height: 1;
  color: var(--ax-maroon);
  background: #fff;
  border-radius: 50%;
}

.ax-page .ax-chip:hover {
  background: #f1dde5;
}

/* the opened filter panel */
.ax-page .ax-bar-wrap .ax-filters {
  margin: 0.75rem 0 0;
}

.ax-page .ax-filter-group {
  grid-column: 1 / -1;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--ax-maroon);
}

.ax-page .ax-filter-group:not(:first-child) {
  margin-top: 0.4rem;
  padding-top: 0.8rem;
  border-top: 1px solid var(--ax-line);
}

/* number beside each tab name */
.ax-page .register-tab-count {
  margin-left: 0.45rem;
  padding: 0.05rem 0.5rem;
  font-size: 0.72rem;
  font-weight: 700;
  color: var(--ax-muted);
  background: #ead9e0;
  border-radius: 999px;
}

.ax-page .register-tab.is-active .register-tab-count {
  color: #fff;
  background: var(--ax-maroon);
}

/* tiles while the first load is running */
.ax-page .summary-card.is-loading .summary-value,
.ax-page .summary-card.is-loading .summary-hint {
  color: transparent;
  background: linear-gradient(90deg, #f1e8ec, #f8f2f5, #f1e8ec);
  background-size: 200% 100%;
  border-radius: 6px;
  animation: ax-shimmer 1.2s ease-in-out infinite;
}

@keyframes ax-shimmer {
  0% { background-position: 200% 0; }
  100% { background-position: -200% 0; }
}

@media (max-width: 720px) {
  .ax-page .ax-export {
    width: 100%;
  }

  .ax-page .ax-export select {
    flex: 1;
    min-width: 0;
    max-width: none;
  }
}

`;

const AssetsPage = () => {
  const location = useLocation();
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const user = useCurrentUser();
  const mayWrite = canWriteNetwork(user);

  const [filters, setFilters] = useState(EMPTY_FILTERS);

  const [options, setOptions] = useState(null);
  const [optionsError, setOptionsError] = useState('');

  const [summary, setSummary] = useState(null);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [selectedTile, setSelectedTile] = useState(null);
  const [detailRows, setDetailRows] = useState([]);
  const [detailTotal, setDetailTotal] = useState(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [detailError, setDetailError] = useState('');
  const [detailRefresh, setDetailRefresh] = useState(0);

  const [transformerId, setTransformerId] = useState(null);
  const [addOpen, setAddOpen] = useState(false);
  const [notice, setNotice] = useState('');

  const conductorPlace = useMemo(
    () => ({ provinceId: '', areaId: filters.areaId, cscId: filters.cscId }),
    [filters.areaId, filters.cscId]
  );

  /* The filter values, in the shape the API expects. Built once and
     shared by every request, which is what keeps the panels agreeing. */
  const params = useMemo(
    () => ({
      province_id: filters.provinceId || undefined,
      area_id: filters.areaId || undefined,
      csc_id: filters.cscId || undefined,
      category_id: filters.categoryId === '' ? undefined : filters.categoryId,
      asset_type_id: filters.assetTypeId || undefined,
      conductor_type: filters.conductorType || undefined,
      condition: filters.condition || undefined,
      search: filters.search.trim() || undefined,
    }),
    [filters]
  );

  const loadOptions = useCallback(() => {
    setOptionsError('');
    axiosClient
      .get('/network/assets/options')
      .then(({ data }) => setOptions(data))
      .catch(() =>
        setOptionsError('Could not load the areas, CSCs and asset types.')
      );
  }, []);

  useEffect(loadOptions, [loadOptions]);

  useEffect(() => {
    const tx = searchParams.get('transformer');
    const areaId = searchParams.get('area_id');
    const cscId = searchParams.get('csc_id');
    const term = searchParams.get('search');

    // Left as the string it is: a transformer id is 'TRF-00123' now,
    // and Number() would make NaN of it, opening nothing.
    if (tx) setTransformerId(tx);

    if (areaId || cscId || term) {
      setFilters({
        ...EMPTY_FILTERS,
        areaId: areaId || '',
        cscId: cscId || '',
        search: term || '',
      });

    }
  }, [searchParams]);

  const load = useCallback(async () => {
    setLoading(true);
    setError('');

    try {
      const { data } = await axiosClient.get('/network/assets/summary', { params });
      setSummary(data);
    } catch (err) {
      setError(
        err.response
          ? `The server returned ${err.response.status}.`
          : 'Could not reach the API. Check that Laravel is running on port 8000.'
      );
    } finally {
      setLoading(false);
    }
  }, [params]);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    if (!selectedTile || selectedTile === 'line') {
      setDetailRows([]);
      setDetailTotal(null);
      setDetailError('');
      setDetailLoading(false);
      return undefined;
    }

    let cancelled = false;
    setDetailLoading(true);
    setDetailError('');

    const loadDetails = async () => {
      try {
        let rows = [];
        let total = 0;

        if (selectedTile === 'counted') {
          const { data } = await axiosClient.get('/network/assets/catalog', { params });
          rows = (Array.isArray(data) ? data : []).flatMap((category) =>
            (category.by_unit || [])
              .filter(
                (unit) =>
                  unit.unit_of_measure === 'nos' && num(unit.quantity) > 0
              )
              .map((unit) => ({
                category_name: category.category_name,
                quantity: unit.quantity,
                records: unit.records,
              }))
          );
          total = rows.length;
        } else if (selectedTile === 'spread') {
          const { data } = await axiosClient.get('/network/assets/breakdown', {
            params: { ...params, level: 'csc' },
          });
          rows = data.rows || [];
          total = rows.length;
        } else {
          const recordParams = {
            ...params,
            page: 1,
            limit: 50,
            ...(selectedTile === 'transformers' ? { source: 'transformers' } : {}),
          };
          const { data } = await axiosClient.get('/network/assets/records', {
            params: recordParams,
          });
          rows = data.rows || [];
          total = data.total || 0;
        }

        if (!cancelled) {
          setDetailRows(rows);
          setDetailTotal(total);
        }
      } catch (err) {
        if (!cancelled) {
          setDetailError(
            err.response
              ? `The server returned ${err.response.status} while loading details.`
              : 'Could not reach the API while loading details.'
          );
        }
      } finally {
        if (!cancelled) setDetailLoading(false);
      }
    };

    loadDetails();
    return () => {
      cancelled = true;
    };
  }, [detailRefresh, params, selectedTile]);

  const filtered = useMemo(
    () => Object.values(filters).some((v) => String(v).trim() !== ''),
    [filters]
  );

  const goBack = () => {
    if (window.history.state?.idx > 0) navigate(-1);
    else navigate('/dashboard');
  };

  const closeTransformer = () => {
    const returnTo = location.state?.returnTo;
    setTransformerId(null);
    navigate(
      typeof returnTo === 'string' && !returnTo.startsWith('/assets')
        ? returnTo
        : '/dashboard',
      { replace: true }
    );
  };

  const onSaved = (data) => {
    setNotice(
      `${data.message} ${data.place.csc_name} now holds ` +
        data.place_totals
          .map(
            (t) =>
              `${formatNumber(t.quantity, t.unit_of_measure === 'km' ? 3 : 0)} ${
                t.unit_of_measure
              }`
          )
          .join(' and ') +
        '.'
    );
    load();
    setDetailRefresh((current) => current + 1);
  };

  return (
    <div className="dashboard-page ax-page">
      <style>{PAGE_CSS}</style>
      <header className="dashboard-header">
        <div className="dashboard-identity">
          <button type="button" className="dashboard-back" onClick={goBack}>
            &larr; Back
          </button>

          <img src={edlMark} alt="" className="dashboard-logo" width={32} height={32} />

          <div className="dashboard-titles">
            <h1>Assets</h1>
            <p>CEB Uva Province &middot; transformers, switchgear, lines and plant</p>
          </div>
        </div>

        <div className="dashboard-actions">
          <button
            type="button"
            className="approvals-button"
            onClick={() => navigate('/dashboard')}
          >
            Dashboard
          </button>
        </div>
      </header>

      {notice && (
        <div className="dashboard-inline-notice">
          {notice}
          <button type="button" className="link-button" onClick={() => setNotice('')}>
            Dismiss
          </button>
        </div>
      )}

      <section className="dashboard-card ax-global-search">
        <GlobalSearch />
        <button
          type="button"
          className="ax-add-button"
          onClick={() => setAddOpen(true)}
          disabled={!mayWrite}
          title={
            mayWrite
              ? 'Record assets against a CSC'
              : 'Your role does not allow recording assets. An administrator can widen your access.'
          }
        >
          + Add assets
        </button>
      </section>

      {error && <div className="register-error">{error}</div>}

      {/* The five figures worth knowing before anything else. */}
      <div className="ax-overview">
        <section className="summary-cards ax-totals" aria-busy={loading}>
          {TOTAL_TILES.map((tile) => (
            <button
              type="button"
              key={tile.kind}
              className={`summary-card ${tile.accent}${
                loading ? ' is-loading' : ''
              }${selectedTile === tile.kind ? ' is-selected' : ''}`}
              aria-pressed={selectedTile === tile.kind}
              aria-controls={
                selectedTile === tile.kind ? 'asset-card-details' : undefined
              }
              onClick={() =>
                setSelectedTile((current) =>
                  current === tile.kind ? null : tile.kind
                )
              }
            >
              <span className="summary-label">
                {tile.label}
                <span className="summary-more">Details</span>
              </span>
              <span className="summary-value">{tile.value(summary)}</span>
              <span className="summary-hint">{tile.hint(summary, filtered)}</span>
            </button>
          ))}
        </section>
      </div>

      {selectedTile === 'line' ? (
        <div id="asset-card-details">
          <ConductorSummary
            variant="panel"
            place={conductorPlace}
            options={options}
            open
            onToggle={() => setSelectedTile(null)}
          />
        </div>
      ) : (
        selectedTile && (
          <section
            id="asset-card-details"
            className="dashboard-card ax-main ax-selected-detail"
            aria-live="polite"
          >
            <div className="register-toolbar">
              <div>
                <h2>{DETAIL_TITLES[selectedTile]}</h2>
                {!detailLoading && !detailError && detailTotal !== null && (
                  <p className="register-summary">
                    {selectedTile === 'records' || selectedTile === 'transformers'
                      ? `Showing ${formatNumber(detailRows.length)} of ${formatNumber(
                          detailTotal
                        )} records`
                      : `${formatNumber(detailTotal)} ${
                          selectedTile === 'spread' ? 'service centres' : 'categories'
                        }`}
                  </p>
                )}
              </div>
              <button
                type="button"
                className="link-button"
                onClick={() => setSelectedTile(null)}
                aria-label="Close selected asset details"
              >
                Close
              </button>
            </div>

            {detailLoading ? (
              <div className="chart-empty">Loading details...</div>
            ) : detailError ? (
              <div className="register-error">{detailError}</div>
            ) : (
              <DataTable
                columns={
                  selectedTile === 'counted'
                    ? COUNTED_DETAIL_COLUMNS
                    : selectedTile === 'spread'
                    ? SPREAD_DETAIL_COLUMNS
                    : RECORD_DETAIL_COLUMNS
                }
                rows={detailRows}
                rowKey={(row) =>
                  selectedTile === 'spread'
                    ? row.group_id
                    : selectedTile === 'counted'
                    ? row.category_name
                    : `${row.source}-${row.source_id}`
                }
                initialSortKey={
                  selectedTile === 'records' || selectedTile === 'transformers'
                    ? 'recorded_at'
                    : undefined
                }
                emptyMessage={
                  selectedTile === 'transformers'
                    ? 'No transformers match the current search.'
                    : 'No details match the current search.'
                }
                maxHeight="560px"
              />
            )}
          </section>
        )
      )}

      <TransformerDialog
        transformerId={transformerId}
        onClose={closeTransformer}
      />

      <AddAssetsDialog
        open={addOpen}
        options={options}
        optionsError={optionsError}
        onClose={() => setAddOpen(false)}
        onSaved={onSaved}
      />
    </div>
  );
};

export default AssetsPage;