import React from 'react';

import { num, formatNumber } from './data';

/*
 * GIS length, shown honestly.
 *
 * Most segments have no GIS length yet, so a GIS figure is only meaningful
 * beside the number of segments it covers:
 *
 *   none recorded     "–", never 0
 *   some recorded     the sum, an asterisk, and a tooltip naming N of M
 *   all recorded      the sum
 *
 * The tooltip also gives the P&E length of the SAME segments, the only
 * fair figure to set beside a partial GIS total. A GIS sum over a few
 * segments is never compared with a P&E sum over all of them.
 *
 * Rollup rows carry gis_km, gis_segment_count, gis_pe_km and
 * segment_count (SegmentGis::sums on the server); a single segment row
 * carries gis_length_km.
 */

const blank = (v) => v === null || v === undefined || v === '';

function GisFigure({ km, withGis, total, peKm }) {
  if (withGis === 0) {
    return (
      <span className="gis-none" title="No GIS length recorded">
        –
      </span>
    );
  }

  const partial = withGis < total;
  return (
    <span
      className={partial ? 'gis-partial' : undefined}
      title={
        partial
          ? `GIS length recorded for ${formatNumber(withGis)} of ${formatNumber(total)} segments` +
            ` (P&E length of those ${formatNumber(withGis)}: ${formatNumber(peKm, 3)} km)`
          : `GIS length recorded for all ${formatNumber(total)} segments`
      }
    >
      {formatNumber(km, 3)}
      {partial && <span className="gis-mark">*</span>}
    </span>
  );
}

/* A rollup row: an area, a CSC, a feeder. */
const rollupCell = (row) => (
  <GisFigure
    km={num(row.gis_km)}
    withGis={num(row.gis_segment_count)}
    total={num(row.segment_count)}
    peKm={num(row.gis_pe_km)}
  />
);

const sumRollups = (rows) =>
  rows.reduce(
    (acc, r) => ({
      gis_km: acc.gis_km + num(r.gis_km),
      gis_segment_count: acc.gis_segment_count + num(r.gis_segment_count),
      segment_count: acc.segment_count + num(r.segment_count),
      gis_pe_km: acc.gis_pe_km + num(r.gis_pe_km),
    }),
    { gis_km: 0, gis_segment_count: 0, segment_count: 0, gis_pe_km: 0 }
  );

/* Rollup rows sort by GIS length; places with none recorded go last. */
export const withGisSort = (rows) =>
  (rows || []).map((r) => ({
    ...r,
    gis_sort: num(r.gis_segment_count) > 0 ? num(r.gis_km) : null,
  }));

export const GIS_ROLLUP_COLUMN = {
  key: 'gis_sort',
  label: 'GIS length km',
  numeric: true,
  nullsLast: true,
  render: rollupCell,
  footer: (rows) => rollupCell(sumRollups(rows)),
};

/* One segment per row. */
export const GIS_SEGMENT_COLUMN = {
  key: 'gis_length_km',
  label: 'GIS length km',
  numeric: true,
  nullsLast: true,
  render: (row) =>
    blank(row.gis_length_km) ? (
      <span className="gis-none" title="No GIS length recorded">
        –
      </span>
    ) : (
      formatNumber(row.gis_length_km, 3)
    ),
  footer: (rows) => {
    const withGis = rows.filter((r) => !blank(r.gis_length_km));
    return (
      <GisFigure
        km={withGis.reduce((s, r) => s + num(r.gis_length_km), 0)}
        withGis={withGis.length}
        total={rows.length}
        peKm={withGis.reduce((s, r) => s + num(r.length_km), 0)}
      />
    );
  },
};

/* The plain line under a table: "GIS length recorded for N of M segments." */
export function GisCoverage({ withGis, total }) {
  if (!total) return null;
  return (
    <p className="gis-coverage">
      GIS length recorded for {formatNumber(num(withGis))} of {formatNumber(num(total))} segments.
    </p>
  );
}
