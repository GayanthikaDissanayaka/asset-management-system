import React, { useEffect, useState } from 'react';

import axiosClient from '../../../api/axiosClient';
import { describeWriteError } from './session';
import { formatNumber, num, toArray } from './data';

/**
 * "Are you sure?" for a segment, with the answer to the question that
 * actually matters: sure about WHAT.
 *
 * A confirm box that says "Delete this item?" is a formality -- people
 * click through it without reading. This one lists what goes with the
 * segment, because the four child tables cascade and none of it is
 * visible on the row being deleted:
 *
 *     segment_register      the row
 *       segment_csc         the per-CSC portions, ON DELETE CASCADE
 *       segment_asset       the conductor lines, ON DELETE CASCADE
 *       segment_switchgear  ON DELETE CASCADE
 *       segment_transformer ON DELETE CASCADE
 *
 * Deleting a 150 km segment carrying 100 km of Raccoon takes all of it,
 * and the number in the area total drops by the portion inside that
 * area. Saying so before the click is the whole point of asking.
 *
 * The segment is snapshotted into the history first, so this is
 * recoverable as a record even though it is not reversible as an action.
 */
const ConfirmDeleteDialog = ({ segment, onCancel, onDeleted }) => {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!segment) return undefined;
    const onKey = (e) => {
      if (e.key === 'Escape' && !busy) onCancel();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [segment, busy, onCancel]);

  if (!segment) return null;

  const items = toArray(segment.items);
  const portions = toArray(segment.csc_portions);

  const remove = async () => {
    try {
      setBusy(true);
      setError('');
      const { data } = await axiosClient.delete(
        `/network/segments/${segment.segment_register_id}`
      );
      onDeleted(data?.message || `Segment ${segment.segment_code} deleted.`);
    } catch (err) {
      setError(describeWriteError(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="dialog-backdrop" role="presentation">
      <div
        className="dialog-panel confirm-panel"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="confirm-delete-title"
      >
        <header className="dialog-head is-danger">
          <div>
            <h2 id="confirm-delete-title">Delete {segment.segment_code}?</h2>
            <p>This cannot be undone. It will be recorded in the history.</p>
          </div>
        </header>

        <div className="dialog-body">
          <dl className="confirm-facts">
            <div>
              <dt>Segment</dt>
              <dd>
                {segment.segment_code}
                <span className="depot-code">{segment.segment_register_id}</span>
              </dd>
            </div>
            <div>
              <dt>Place</dt>
              <dd>
                {segment.csc_name || 'Unknown CSC'}
                {segment.area_name ? ` · ${segment.area_name}` : ''}
              </dd>
            </div>
            <div>
              <dt>Length</dt>
              <dd>
                {formatNumber(num(segment.length_km), 3)} km
                {segment.voltage_level ? ` · ${segment.voltage_level}` : ''}
              </dd>
            </div>
            {segment.feeder_code && (
              <div>
                <dt>Feeder</dt>
                <dd>{segment.feeder_code}</dd>
              </div>
            )}
          </dl>

          {/* What goes with it. Not a warning in the abstract -- the
              actual rows, named and measured. */}
          <p className="confirm-lead">
            {items.length === 0 && portions.length === 0
              ? 'Nothing else is attached to this segment.'
              : 'These go with it:'}
          </p>

          {portions.length > 0 && (
            <div className="confirm-group">
              <h3>
                {portions.length} CSC portion{portions.length === 1 ? '' : 's'}
              </h3>
              <ul>
                {portions.map((p) => (
                  <li key={p.csc_id}>
                    {p.csc_name || p.csc_id}
                    <strong>{formatNumber(num(p.length_km), 3)} km</strong>
                  </li>
                ))}
              </ul>
              <p className="confirm-note">
                Each area&rsquo;s total drops by the part inside it.
              </p>
            </div>
          )}

          {items.length > 0 && (
            <div className="confirm-group">
              <h3>
                {items.length} conductor line{items.length === 1 ? '' : 's'}
              </h3>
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

          {error && <div className="register-error">{error}</div>}
        </div>

        <footer className="dialog-foot">
          <button
            type="button"
            className="dash-btn-quiet"
            onClick={onCancel}
            disabled={busy}
          >
            Keep it
          </button>
          <button
            type="button"
            className="dash-btn-danger"
            onClick={remove}
            disabled={busy}
          >
            {busy ? 'Deleting...' : `Delete ${segment.segment_code}`}
          </button>
        </footer>
      </div>
    </div>
  );
};

export default ConfirmDeleteDialog;
