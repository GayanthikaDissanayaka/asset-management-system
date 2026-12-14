import React, { useEffect, useRef, useState } from 'react';
import axiosClient from '../../api/axiosClient';
import './FindOnMap.css';
/*
 * Find on the map.
 *
 * One box for whatever reference a patroller is holding: a transformer
 * SIN (UBB-116) or name, a switch number (36BDD031), a feeder, or a
 * segment code. Choosing a result opens a pop-up with what the register
 * says about it and the segments it is on; "Show on map" then selects
 * that feeder and segment below, highlights the segment's whole run and
 * pulses the transformer or switch on the sheet.
 */

const KIND_LABEL = {
  transformer: 'Transformer',
  switchgear: 'Switch',
  feeder: 'Feeder',
  segment: 'Segment',
};

const km = (value) =>
  value === null || value === undefined || value === '' ? '—' : `${Number(value).toFixed(2)} km`;

function Details({ data }) {
  const { kind, item } = data;
  const rows =
    kind === 'transformer'
      ? [
          ['SIN', data.label],
          ['Name', item.substation_name],
          ['Capacity', item.capacity_kva ? `${Number(item.capacity_kva)} kVA` : null],
          ['Type', item.transformer_type],
          ['Transformer no.', item.transformer_no],
          ['Manufacturer', item.manufacturer],
          ['Condition', item.condition_status],
          ['Status', item.status],
          ['CSC', item.csc_name && `${item.csc_name}${item.area_name ? ` · ${item.area_name} area` : ''}`],
          ['Notes', item.remarks],
        ]
      : kind === 'switchgear'
        ? [
            ['Switch no.', item.switch_code],
            ['Name', item.switch_name],
            ['Type', item.type_name],
            ['Nearest substation', item.nearest_substation],
            ['Status', item.status],
            ['CSC', item.csc_name && `${item.csc_name}${item.area_name ? ` · ${item.area_name} area` : ''}`],
            ['Notes', item.remarks],
          ]
        : kind === 'feeder'
          ? [
              ['Code', item.feeder_code],
              ['Name', item.feeder_name],
              ['Voltage', item.voltage_level],
              ['Source', item.source_name],
              ['CSC', item.csc_name],
              ['Segments', data.totals?.segments],
              ['Length', km(data.totals?.length_km)],
              ['Status', item.status],
            ]
          : [
              ['Segment', item.segment_code],
              ['Feeder', item.feeder_name || item.feeder_code],
              ['Length', km(item.length_km)],
              ['Voltage', item.voltage_level],
              ['CSC', item.csc_name],
              ['Transformers', item.transformer_nos],
              ['Switches', item.switch_nos],
              ['Notes', item.remarks],
            ];

  return (
    <dl className="lp-find-details">
      {rows
        .filter(([, value]) => value !== null && value !== undefined && value !== '')
        .map(([label, value]) => (
          <div key={label}>
            <dt>{label}</dt>
            <dd>{value}</dd>
          </div>
        ))}
    </dl>
  );
}

function FindOnMap({ onShowSegment, onOpenFeeder }) {
  const [query, setQuery] = useState('');
  const [results, setResults] = useState(null);
  const [searching, setSearching] = useState(false);
  const [open, setOpen] = useState(false);
  const [detail, setDetail] = useState(null); // lookup response
  const [loadingDetail, setLoadingDetail] = useState(false);
  const [error, setError] = useState('');
  const boxRef = useRef(null);

  useEffect(() => {
    const term = query.trim();
    if (term.length < 2) {
      setResults(null);
      return undefined;
    }
    let active = true;
    const timer = window.setTimeout(() => {
      setSearching(true);
      axiosClient
        .get('/network/line-patrol/search', { params: { q: term } })
        .then(({ data }) => {
          if (active) {
            setResults(Array.isArray(data.results) ? data.results : []);
            setOpen(true);
          }
        })
        .catch(() => {
          if (active) setResults([]);
        })
        .finally(() => {
          if (active) setSearching(false);
        });
    }, 250);
    return () => {
      active = false;
      window.clearTimeout(timer);
    };
  }, [query]);

  // The list closes on a click anywhere else, like any dropdown.
  useEffect(() => {
    const close = (event) => {
      if (boxRef.current && !boxRef.current.contains(event.target)) setOpen(false);
    };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, []);

  useEffect(() => {
    if (!detail && !loadingDetail) return undefined;
    const onKey = (event) => {
      if (event.key === 'Escape') setDetail(null);
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [detail, loadingDetail]);

  const choose = async (result) => {
    setOpen(false);
    setError('');
    setLoadingDetail(true);
    setDetail({ kind: result.kind, item: null, pending: result });
    try {
      const { data } = await axiosClient.get(
        `/network/line-patrol/lookup/${result.kind}/${encodeURIComponent(result.id)}`
      );
      setDetail(data);
    } catch (requestError) {
      setDetail(null);
      setError(requestError.response?.data?.message || `Could not open ${result.code}.`);
    } finally {
      setLoadingDetail(false);
    }
  };

  const show = (segment) => {
    onShowSegment({
      feederId: segment.feeder_id,
      cscId: segment.csc_id,
      segmentNo: segment.segment_no,
      label: detail?.label || '',
    });
    setDetail(null);
  };

  const segments = detail?.segments || [];

  return (
    <section className="patrol-card lp-find" ref={boxRef}>
      <label className="lp-find-field">
        <span>Find on the map</span>
        <input
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          onFocus={() => results && setOpen(true)}
          placeholder="Transformer SIN or name, switch number, feeder, or segment — e.g. UBB-116, 36BDD031, BDSM320"
        />
      </label>
      {searching && <span className="lp-find-hint">Searching…</span>}
      {error && <span className="lp-find-hint is-error">{error}</span>}

      {open && results && (
        <ul className="lp-find-results" role="listbox">
          {results.length === 0 && <li className="lp-find-empty">Nothing matches “{query.trim()}”.</li>}
          {results.map((result) => (
            <li key={`${result.kind}:${result.id}`}>
              <button type="button" onClick={() => choose(result)}>
                <em className={`lp-find-kind is-${result.kind}`}>{KIND_LABEL[result.kind]}</em>
                <strong>{result.code}</strong>
                <span>
                  {[result.title, result.subtitle, result.csc_name].filter(Boolean).join(' · ')}
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}

      {detail && (
        <div className="lp-find-overlay" onMouseDown={(event) => event.target === event.currentTarget && setDetail(null)}>
          <div className="lp-find-dialog" role="dialog" aria-modal="true" aria-labelledby="lp-find-title">
            <header>
              <div>
                <em className={`lp-find-kind is-${detail.kind}`}>{KIND_LABEL[detail.kind]}</em>
                <h2 id="lp-find-title">
                  {detail.item
                    ? detail.label ||
                      detail.item.feeder_name ||
                      detail.item.segment_code ||
                      detail.item.switch_code
                    : detail.pending?.code}
                </h2>
              </div>
              <button type="button" className="lp-find-close" onClick={() => setDetail(null)} aria-label="Close">
                &times;
              </button>
            </header>

            {loadingDetail || !detail.item ? (
              <p className="lp-find-hint">Loading…</p>
            ) : (
              <>
                <Details data={detail} />

                {detail.kind === 'feeder' && (
                  <div className="lp-find-actions">
                    <button
                      type="button"
                      className="open-map-button"
                      onClick={() => {
                        onOpenFeeder(detail.item.feeder_id);
                        setDetail(null);
                      }}
                    >
                      Open this feeder
                    </button>
                  </div>
                )}

                <h3>
                  {detail.kind === 'feeder'
                    ? `Segments on this feeder (${segments.length})`
                    : detail.kind === 'segment'
                      ? 'On the map'
                      : `On ${segments.length} segment${segments.length === 1 ? '' : 's'}`}
                </h3>
                {segments.length === 0 ? (
                  <p className="lp-find-hint">
                    No segment in the register lists {detail.label || 'this'}, so it cannot be placed on a map yet.
                  </p>
                ) : (
                  <ul className="lp-find-segments">
                    {segments.map((segment) => (
                      <li key={segment.segment_no}>
                        <span>
                          <strong>{segment.segment_code}</strong>
                          <small>
                            {[segment.feeder_name || segment.feeder_code, km(segment.length_km), segment.csc_name]
                              .filter(Boolean)
                              .join(' · ')}
                          </small>
                        </span>
                        <button
                          type="button"
                          className="open-map-button"
                          onClick={() => show(segment)}
                          disabled={!segment.feeder_id}
                          title={segment.feeder_id ? 'Select this segment and highlight it on the map' : 'This segment has no feeder in the register'}
                        >
                          Show on map
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
              </>
            )}
          </div>
        </div>
      )}
    </section>
  );
}

export default FindOnMap;
