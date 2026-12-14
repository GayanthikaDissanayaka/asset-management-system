import React, { useCallback, useEffect, useState } from 'react';

import axiosClient from '../../api/axiosClient';
import DataTable from './DataTable';
import { formatNumber, num, toArray } from './data';

/**
 * What changed, who changed it, and what it was before.
 *
 * Reads audit_log through /api/history. Two things write to it and
 * neither is this dialog:
 *
 *   the database   assets, transformers, nodes and the GIS segments each
 *                  carry AFTER INSERT / UPDATE / DELETE triggers. They
 *                  fire whatever made the change -- this application,
 *                  phpMyAdmin, a script -- which is what makes the log
 *                  worth reading.
 *
 *   the application  SegmentEditController records segment_register
 *                  edits and deletions itself, because that table has no
 *                  triggers and its children cascade: without the
 *                  snapshot, a deleted segment leaves nothing anywhere
 *                  that says it carried 100 km of Raccoon.
 *
 * Selecting a row opens the snapshot. For a deletion that is the whole
 * segment as it stood -- the register row, the CSC portions and the
 * conductor lines -- which is the only remaining record of it.
 *
 * changed_by is often empty on trigger-written rows: the triggers read
 * @app_user_id and Laravel does not set it. Shown as "not recorded"
 * rather than hidden, because a change with an unknown author is still a
 * change.
 */

const ACTION_LABEL = {
  INSERT: 'Added',
  UPDATE: 'Edited',
  DELETE: 'Deleted',
};

const when = (value) => {
  if (!value) return '';
  const d = new Date(String(value).replace(' ', 'T'));
  return Number.isNaN(d.getTime())
    ? String(value)
    : d.toLocaleString(undefined, {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
      });
};

const COLUMNS = [
  {
    key: 'changed_at',
    label: 'When',
    render: (r) => (
      <>
        <span className="depot-name">{when(r.changed_at)}</span>
        <span className="depot-code">{r.audit_id}</span>
      </>
    ),
  },
  {
    key: 'action',
    label: 'What',
    render: (r) => (
      <span className={`history-pill is-${String(r.action).toLowerCase()}`}>
        {ACTION_LABEL[r.action] || r.action}
      </span>
    ),
  },
  { key: 'table_label', label: 'Where' },
  {
    key: 'record_id',
    label: 'Record',
    render: (r) => <span className="depot-code">{r.record_id}</span>,
  },
  {
    key: 'note',
    label: 'Detail',
    render: (r) => r.note || <em className="ax-muted">no summary</em>,
  },
  {
    key: 'changed_by_name',
    label: 'By',
    render: (r) =>
      r.changed_by_name || <em className="ax-muted">not recorded</em>,
  },
];

/** One side of a snapshot: the segment, its portions, its conductor. */
const Snapshot = ({ title, value }) => {
  if (!value) {
    return (
      <div className="history-side">
        <h4>{title}</h4>
        <p className="ax-muted">Nothing — the record did not exist.</p>
      </div>
    );
  }

  // A segment snapshot has a known shape. Anything else (a trigger row,
  // whose JSON_OBJECT holds whatever that trigger chose) is listed as
  // plain field/value pairs rather than guessed at.
  const segment = value.segment;

  if (!segment) {
    return (
      <div className="history-side">
        <h4>{title}</h4>
        <dl className="confirm-facts">
          {Object.entries(value).map(([field, v]) => (
            <div key={field}>
              <dt>{field}</dt>
              <dd>{v === null ? '—' : String(v)}</dd>
            </div>
          ))}
        </dl>
      </div>
    );
  }

  const portions = toArray(value.portions);
  const items = toArray(value.items);

  return (
    <div className="history-side">
      <h4>{title}</h4>
      <dl className="confirm-facts">
        <div>
          <dt>Code</dt>
          <dd>{segment.segment_code}</dd>
        </div>
        <div>
          <dt>Place</dt>
          <dd>
            {segment.csc_name || segment.csc_id}
            {segment.area_name ? ` · ${segment.area_name}` : ''}
          </dd>
        </div>
        <div>
          <dt>P&amp;E length</dt>
          <dd>{formatNumber(num(segment.length_km), 3)} km</dd>
        </div>
        <div>
          <dt>GIS length</dt>
          <dd>
            {segment.gis_length_km === null || segment.gis_length_km === undefined
              ? '—'
              : `${formatNumber(num(segment.gis_length_km), 3)} km`}
          </dd>
        </div>
        <div>
          <dt>Voltage</dt>
          <dd>
            {segment.voltage_level}
            {segment.feeder_code ? ` · ${segment.feeder_code}` : ''}
          </dd>
        </div>
        <div>
          <dt>Status</dt>
          <dd>{segment.status}</dd>
        </div>
        {segment.remarks && (
          <div>
            <dt>Remarks</dt>
            <dd>{segment.remarks}</dd>
          </div>
        )}
      </dl>

      {portions.length > 0 && (
        <div className="confirm-group">
          <h3>CSC portions</h3>
          <ul>
            {portions.map((p) => (
              <li key={p.csc_id}>
                {p.csc_name || p.csc_id}
                <strong>{formatNumber(num(p.length_km), 3)} km</strong>
              </li>
            ))}
          </ul>
        </div>
      )}

      {items.length > 0 && (
        <div className="confirm-group">
          <h3>Conductor</h3>
          <ul>
            {items.map((i) => (
              <li key={i.asset_type_id}>
                {i.type_name || i.asset_type_id}
                <strong>
                  {formatNumber(num(i.quantity), 3)} {i.unit_of_measure}
                </strong>
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  );
};

const HistoryDialog = ({ open, onClose }) => {
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [table, setTable] = useState('');
  const [action, setAction] = useState('');
  const [search, setSearch] = useState('');
  const [entry, setEntry] = useState(null);
  const [entryError, setEntryError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const { data: body } = await axiosClient.get('/history', {
        params: {
          table: table || undefined,
          action: action || undefined,
          search: search.trim() || undefined,
          limit: 100,
        },
      });
      setData(body);
    } catch (err) {
      setError(
        err.response
          ? `The server returned ${err.response.status}.`
          : 'Could not reach the API. Check that Laravel is running on port 8000.'
      );
    } finally {
      setLoading(false);
    }
  }, [table, action, search]);

  useEffect(() => {
    if (!open) return undefined;
    // Debounced only for typing; the filter chips should feel immediate.
    const timer = setTimeout(load, search ? 350 : 0);
    return () => clearTimeout(timer);
  }, [open, load, search]);

  useEffect(() => {
    if (!open) return undefined;
    const onKey = (e) => {
      if (e.key !== 'Escape') return;
      // Escape closes the snapshot first, then the dialog, so it never
      // throws away more than the reader asked it to.
      if (entry) setEntry(null);
      else onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open, onClose, entry]);

  useEffect(() => {
    if (!open) {
      setEntry(null);
      setEntryError('');
    }
  }, [open]);

  const openEntry = async (row) => {
    setEntryError('');
    try {
      const { data: body } = await axiosClient.get(`/history/${row.audit_id}`);
      setEntry(body);
    } catch {
      setEntryError(`Could not load ${row.audit_id}.`);
    }
  };

  if (!open) return null;

  const rows = toArray(data?.rows);
  const tables = toArray(data?.tables);

  return (
    <div className="dialog-backdrop" role="presentation">
      <div
        className="dialog history-panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="history-title"
      >
        <header className="dialog-head">
          <div>
            <h2 id="history-title">History</h2>
            <p>
              Every recorded change, newest first. Select a row to see what
              it was before.
            </p>
          </div>
          <button
            type="button"
            className="dialog-close"
            onClick={onClose}
            aria-label="Close"
          >
            ×
          </button>
        </header>

        <div className="dialog-body">
          {entry ? (
            <>
              <button
                type="button"
                className="dash-btn-quiet dash-btn-sm"
                onClick={() => setEntry(null)}
              >
                ← Back to the list
              </button>

              <div className="history-entry-head">
                <h3>
                  {ACTION_LABEL[entry.action] || entry.action} ·{' '}
                  {entry.record_id}
                </h3>
                <p>
                  {when(entry.changed_at)}
                  {' · '}
                  {entry.changed_by_name || 'author not recorded'}
                  {entry.ip_address ? ` · from ${entry.ip_address}` : ''}
                </p>
                {entry.note && <p className="history-note">{entry.note}</p>}
              </div>

              <div className="history-sides">
                <Snapshot title="Before" value={entry.old_values} />
                <Snapshot title="After" value={entry.new_values} />
              </div>
            </>
          ) : (
            <>
              <div className="history-filters">
                <input
                  type="search"
                  value={search}
                  placeholder="Find a code, a summary or a person"
                  onChange={(e) => setSearch(e.target.value)}
                  className="register-search"
                />

                <div className="history-chips">
                  <button
                    type="button"
                    className={`history-chip${table === '' ? ' is-active' : ''}`}
                    onClick={() => setTable('')}
                  >
                    Everything
                  </button>
                  {tables.map((t) => (
                    <button
                      key={t.table_name}
                      type="button"
                      className={`history-chip${
                        table === t.table_name ? ' is-active' : ''
                      }`}
                      onClick={() => setTable(t.table_name)}
                    >
                      {t.label} <span>{formatNumber(num(t.entries))}</span>
                    </button>
                  ))}
                </div>

                <div className="history-chips">
                  {['', 'INSERT', 'UPDATE', 'DELETE'].map((a) => (
                    <button
                      key={a || 'all'}
                      type="button"
                      className={`history-chip${action === a ? ' is-active' : ''}`}
                      onClick={() => setAction(a)}
                    >
                      {a ? ACTION_LABEL[a] : 'Any change'}
                    </button>
                  ))}
                </div>
              </div>

              {error && <div className="register-error">{error}</div>}
              {entryError && <div className="register-error">{entryError}</div>}

              {loading && !data ? (
                <div className="chart-empty">Loading history...</div>
              ) : (
                <>
                  <DataTable
                    columns={COLUMNS}
                    rows={rows}
                    rowKey={(r) => r.audit_id}
                    initialSortKey="changed_at"
                    emptyMessage="Nothing recorded for this filter."
                    onRowClick={openEntry}
                    rowTitle={(r) => `Open ${r.audit_id}`}
                    maxHeight={420}
                  />
                  <p className="history-count">
                    {formatNumber(num(data?.total))} entries
                    {rows.length < num(data?.total)
                      ? ` · showing the newest ${formatNumber(rows.length)}`
                      : ''}
                  </p>
                </>
              )}
            </>
          )}
        </div>
      </div>
    </div>
  );
};

export default HistoryDialog;