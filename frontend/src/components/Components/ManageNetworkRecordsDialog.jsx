import React, { useCallback, useEffect, useMemo, useState } from 'react';

import axiosClient from '../../api/axiosClient';
import DataTable from './DataTable';
import KvaLabel from './KvaLabel';
import { placeParams } from './PlaceFilter';
import { describeWriteError } from './session';

const blankRecord = (kind) => kind === 'transformers'
  ? {
      csc_id: '',
      asset_type_id: '',
      serial_no: '',
      old_sin_no: '',
      new_sin_no: '',
      substation_name: '',
      capacity_kva: '',
      manufacturer: '',
      condition_status: 'UNKNOWN',
      status: 'ACTIVE',
      install_date: '',
      remarks: '',
    }
  : {
      feeder_code: '',
      feeder_name: '',
      origin_csc_id: '',
      source_name: '',
      external_source: '',
      voltage_level: '33kV',
      status: 'ACTIVE',
      remarks: '',
    };

const formatWhen = (value) => {
  if (!value) return '—';
  const date = new Date(String(value).replace(' ', 'T'));
  return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString();
};

const ManageNetworkRecordsDialog = ({
  kind,
  place,
  placeOptions,
  onClose,
  onChanged,
  initialAction = 'list',
}) => {
  const transformers = kind === 'transformers';
  const title = transformers ? 'Manage transformers' : 'Manage feeders';
  const [rows, setRows] = useState([]);
  const [options, setOptions] = useState(null);
  const [types, setTypes] = useState([]);
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [editing, setEditing] = useState(null);
  const [formOpen, setFormOpen] = useState(initialAction === 'add');
  const [form, setForm] = useState(() => blankRecord(kind));
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  // Serial number change (transformers only). Kept apart from the edit form
  // so the old serial is always written to the history when it changes.
  const [serialFor, setSerialFor] = useState(null);
  const [serialValue, setSerialValue] = useState('');
  const [serialReason, setSerialReason] = useState('');
  const [serialHistory, setSerialHistory] = useState([]);
  const [historyLoading, setHistoryLoading] = useState(false);
  const [historyNote, setHistoryNote] = useState('');

  const provinceId = place?.provinceId || '';
  const areaId = place?.areaId || '';
  const cscId = place?.cscId || '';
  const scope = useMemo(
    () => placeParams({ provinceId, areaId, cscId }),
    [provinceId, areaId, cscId]
  );

  const loadRows = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const { data } = transformers
        ? await axiosClient.get('/network/transformers', {
            params: {
              ...scope,
              include_retired: 1,
              search: search.trim() || undefined,
              limit: 200,
              page,
            },
          })
        : await axiosClient.get('/feeders');
      setRows(transformers ? data.rows || [] : Array.isArray(data) ? data : []);
      setLastPage(transformers ? data.last_page || 1 : 1);
    } catch (requestError) {
      setError(describeWriteError(requestError, `Could not load ${title.toLowerCase()}.`));
    } finally {
      setLoading(false);
    }
  }, [
    transformers,
    scope,
    search,
    page,
    title,
  ]);

  useEffect(() => {
    loadRows();
  }, [loadRows]);

  useEffect(() => {
    let active = true;
    const requests = [axiosClient.get('/network/form-options')];
    if (transformers) requests.push(axiosClient.get('/network/assets/types'));
    Promise.all(requests)
      .then(([optionsResponse, typesResponse]) => {
        if (!active) return;
        setOptions(optionsResponse.data);
        if (typesResponse) {
          setTypes((typesResponse.data.rows || []).filter((row) => row.category_name === 'Transformer'));
        }
      })
      .catch((requestError) => {
        if (active) setError(describeWriteError(requestError, `Could not load ${transformers ? 'transformer' : 'feeder'} form options.`));
      });
    return () => {
      active = false;
    };
  }, [transformers]);

  useEffect(() => {
    const onKey = (event) => {
      if (event.key === 'Escape' && !saving) onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose, saving]);

  // Load the earlier serial numbers of the transformer being changed.
  const loadHistory = useCallback(async (transformerId) => {
    setHistoryLoading(true);
    setHistoryNote('');
    try {
      const { data } = await axiosClient.get(
        `/network/transformers/${encodeURIComponent(transformerId)}/serial-history`
      );
      setSerialHistory(Array.isArray(data?.rows) ? data.rows : []);
    } catch (requestError) {
      setSerialHistory([]);
      setHistoryNote(describeWriteError(requestError, 'Could not load the serial number history.'));
    } finally {
      setHistoryLoading(false);
    }
  }, []);

  const cscs = options?.cscs || [];
  const visibleRows = useMemo(() => {
    if (transformers || !search.trim()) return rows;
    const term = search.trim().toLowerCase();
    return rows.filter((row) =>
      [row.feeder_id, row.feeder_code, row.feeder_name, row.source_name, row.external_source]
        .some((value) => String(value || '').toLowerCase().includes(term))
    );
  }, [rows, search, transformers]);

  const closeSerial = () => {
    setSerialFor(null);
    setSerialValue('');
    setSerialReason('');
    setSerialHistory([]);
    setHistoryNote('');
  };

  const startAdd = () => {
    closeSerial();
    setEditing(null);
    setFormOpen(true);
    setForm(blankRecord(kind));
    setError('');
    setNotice('');
  };

  const startEdit = (row) => {
    closeSerial();
    setEditing(row);
    setFormOpen(true);
    setError('');
    setNotice('');
    setForm(transformers
      ? {
          csc_id: row.csc_id || '',
          asset_type_id: row.asset_type_id || '',
          serial_no: row.transformer_no || '',
          old_sin_no: row.old_sin_no || '',
          new_sin_no: row.new_sin_no || '',
          substation_name: row.substation_name || '',
          capacity_kva: row.capacity_kva ?? '',
          manufacturer: row.manufacturer || '',
          condition_status: row.condition_status || 'UNKNOWN',
          status: row.status || 'ACTIVE',
          install_date: row.install_date || '',
          remarks: row.remarks || '',
        }
      : {
          feeder_code: row.feeder_code || '',
          feeder_name: row.feeder_name || '',
          origin_csc_id: row.origin_csc_id || '',
          source_name: row.source_name || '',
          external_source: row.external_source || '',
          voltage_level: row.voltage_level || '33kV',
          status: row.status || 'ACTIVE',
          remarks: row.remarks || '',
        });
  };

  const startSerial = (row) => {
    setEditing(null);
    setFormOpen(false);
    setForm(blankRecord(kind));
    setError('');
    setNotice('');
    setSerialFor(row);
    setSerialValue('');
    setSerialReason('');
    loadHistory(row.transformer_id);
  };

  const save = async (event) => {
    event.preventDefault();
    setSaving(true);
    setError('');
    try {
      const endpoint = transformers ? '/network/transformers' : '/network/feeders';
      const id = editing?.transformer_id || editing?.feeder_id;
      const payload = transformers && !editing
        ? {
            csc_id: form.csc_id,
            install_date: form.install_date || null,
            remarks: form.remarks || null,
            transformers: [{
              asset_type_id: form.asset_type_id,
              serial_no: form.serial_no,
              old_sin_no: form.old_sin_no || null,
              new_sin_no: form.new_sin_no || null,
              substation_name: form.substation_name,
              capacity_kva: form.capacity_kva === '' ? null : Number(form.capacity_kva),
              manufacturer: form.manufacturer || null,
              condition_status: form.condition_status,
            }],
          }
        : form;
      const response = editing
        ? await axiosClient.put(`${endpoint}/${encodeURIComponent(id)}`, payload)
        : await axiosClient.post(endpoint, payload);
      setNotice(response.data.message || `${transformers ? 'Transformer' : 'Feeder'} saved.`);
      setEditing(null);
      setFormOpen(false);
      setForm(blankRecord(kind));
      await loadRows();
      onChanged?.(response.data.message);
    } catch (requestError) {
      setError(describeWriteError(requestError, `Could not save this ${transformers ? 'transformer' : 'feeder'}.`));
    } finally {
      setSaving(false);
    }
  };

  // Add or change the serial number. The server copies the old serial into
  // the history in the same step that saves the new one.
  const saveSerial = async (event) => {
    event.preventDefault();
    if (!serialFor || saving) return;

    const current = String(serialFor.transformer_no || '').trim();
    const next = serialValue.trim();

    if (!next) {
      setError('Enter the new serial number.');
      return;
    }
    if (next === current) {
      setError('That is already the serial number of this transformer.');
      return;
    }

    setSaving(true);
    setError('');
    setNotice('');
    try {
      const response = await axiosClient.post(
        `/network/transformers/${encodeURIComponent(serialFor.transformer_id)}/serial`,
        { serial_no: next, reason: serialReason.trim() || null }
      );
      setNotice(
        response.data?.message ||
        (current ? `Serial number changed. ${current} was saved to the history.` : 'Serial number added.')
      );
      closeSerial();
      await loadRows();
      onChanged?.(response.data?.message);
    } catch (requestError) {
      setError(describeWriteError(requestError, 'Could not save the serial number.'));
    } finally {
      setSaving(false);
    }
  };

  const retire = async (row) => {
    const name = transformers
      ? row.transformer_no || row.new_sin_no || row.old_sin_no || row.transformer_id
      : row.feeder_code;
    if (!window.confirm(`Mark ${name} as retired? It will remain in history and linked records.`)) return;
    setSaving(true);
    setError('');
    try {
      const id = transformers ? row.transformer_id : row.feeder_id;
      const response = await axiosClient.delete(
        `${transformers ? '/network/transformers' : '/network/feeders'}/${encodeURIComponent(id)}`
      );
      setNotice(response.data.message || `${name} retired.`);
      await loadRows();
      onChanged?.(response.data.message);
    } catch (requestError) {
      setError(describeWriteError(requestError, `Could not retire this ${transformers ? 'transformer' : 'feeder'}.`));
    } finally {
      setSaving(false);
    }
  };

  // Transformer list order: SIN no, Substation, Type, kVA, Serial no.
  const columns = transformers
    ? [
        { key: 'sin_no', label: 'SIN no' },
        { key: 'substation_name', label: 'Substation' },
        { key: 'type_label', label: 'Type' },
        { key: 'capacity_kva', label: <KvaLabel>kVA</KvaLabel>, numeric: true },
        { key: 'transformer_no', label: 'Serial no' },
        { key: 'status', label: 'Status' },
      ]
    : [
        { key: 'feeder_code', label: 'Feeder code' },
        { key: 'feeder_name', label: 'Name' },
        { key: 'voltage_level', label: 'Voltage' },
        { key: 'status', label: 'Status' },
      ];

  const rowsWithActions = visibleRows.map((row) => ({
    ...row,
    ...(transformers
      ? {
          sin_no: row.new_sin_no || row.old_sin_no || '',
          type_label: row.type_name || row.transformer_type || '',
        }
      : {}),
    row_actions: (
      <span className="row-actions">
        <button type="button" className="row-action" onClick={() => startEdit(row)}>Edit</button>
        {transformers && (
          <button
            type="button"
            className="row-action"
            onClick={() => startSerial(row)}
            disabled={saving}
            title="Add or change the serial number. The old one is kept in the history."
          >
            {row.transformer_no ? 'Change serial' : 'Add serial'}
          </button>
        )}
        {row.status !== 'RETIRED' && (
          <button type="button" className="row-action is-danger" onClick={() => retire(row)} disabled={saving} title="Retire this record without deleting linked history">
            Delete
          </button>
        )}
      </span>
    ),
  }));

  const serialLabel = serialFor
    ? serialFor.new_sin_no || serialFor.old_sin_no || serialFor.substation_name || serialFor.transformer_id
    : '';

  return (
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div className="dialog td-dialog network-manager-dialog" role="dialog" aria-modal="true" aria-label={title} onClick={(event) => event.stopPropagation()}>
        <header className="dialog-head">
          <div>
            <h2>{title}</h2>
            <p>{transformers ? 'Add, edit, or retire transformer records.' : 'Add, edit, or retire feeders without removing linked segments.'}</p>
          </div>
          <button type="button" className="dialog-close" onClick={onClose} aria-label="Close">&times;</button>
        </header>

        <div className="dialog-body td-body">
          {error && <div className="dialog-error" role="alert">{error}</div>}
          {notice && <div className="dialog-notice" role="status">{notice}</div>}

          <div className="network-manager-toolbar">
            <input
              type="search"
              className="register-search"
              value={search}
              onChange={(event) => {
                setSearch(event.target.value);
                setPage(1);
              }}
              placeholder={`Search ${transformers ? 'transformers' : 'feeders'}`}
              aria-label={`Search ${transformers ? 'transformers' : 'feeders'}`}
            />
            <button type="button" className="dash-btn-primary dash-btn-sm" onClick={startAdd}>
              + Add {transformers ? 'transformer' : 'feeder'}
            </button>
          </div>

          {formOpen && (
            <form className="network-manager-form" onSubmit={save}>
              <h3>{editing ? `Edit ${transformers ? 'transformer' : 'feeder'}` : `Add ${transformers ? 'transformer' : 'feeder'}`}</h3>
              {transformers ? (
                <div className="field-grid">
                  <label className="field"><span>CSC *</span><select value={form.csc_id} onChange={(event) => setForm({ ...form, csc_id: event.target.value })} required><option value="">Select CSC</option>{cscs.map((csc) => <option key={csc.csc_id} value={csc.csc_id}>{csc.csc_name}</option>)}</select></label>
                  <label className="field"><span>Transformer type *</span><select value={form.asset_type_id} onChange={(event) => setForm({ ...form, asset_type_id: event.target.value })} required><option value="">Select type</option>{types.map((type) => <option key={type.asset_type_id} value={type.asset_type_id}>{type.type_name}</option>)}</select></label>
                  <label className="field">
                    <span>Serial number{!editing ? ' *' : ''}</span>
                    <input
                      value={form.serial_no}
                      maxLength={60}
                      onChange={(event) => setForm({ ...form, serial_no: event.target.value })}
                      required={!editing}
                      readOnly={Boolean(editing)}
                      title={editing ? 'Use "Change serial" in the list to change the serial number' : undefined}
                    />
                    {editing && <small>To change it, close this form and use “Change serial” in the list. The old number is kept in the history.</small>}
                  </label>
                  <label className="field"><span>Old SIN</span><input value={form.old_sin_no} maxLength={40} onChange={(event) => setForm({ ...form, old_sin_no: event.target.value })} /></label>
                  <label className="field"><span>New SIN</span><input value={form.new_sin_no} maxLength={40} onChange={(event) => setForm({ ...form, new_sin_no: event.target.value })} /></label>
                  <label className="field"><span>Substation *</span><input value={form.substation_name} maxLength={255} onChange={(event) => setForm({ ...form, substation_name: event.target.value })} required /></label>
                  <label className="field"><span>Capacity (<KvaLabel>kVA</KvaLabel>)</span><input type="number" min="0" step="any" value={form.capacity_kva} onChange={(event) => setForm({ ...form, capacity_kva: event.target.value })} /></label>
                  <label className="field"><span>Manufacturer</span><input value={form.manufacturer} maxLength={80} onChange={(event) => setForm({ ...form, manufacturer: event.target.value })} /></label>
                  <label className="field"><span>Condition</span><select value={form.condition_status} onChange={(event) => setForm({ ...form, condition_status: event.target.value })}>{['NEW', 'GOOD', 'FAIR', 'POOR', 'FAULTY', 'UNKNOWN'].map((value) => <option key={value}>{value}</option>)}</select></label>
                  {editing && <label className="field"><span>Status</span><select value={form.status} onChange={(event) => setForm({ ...form, status: event.target.value })}>{['ACTIVE', 'PLANNED', 'RETIRED'].map((value) => <option key={value}>{value}</option>)}</select></label>}
                  <label className="field"><span>Install date</span><input type="date" value={form.install_date} onChange={(event) => setForm({ ...form, install_date: event.target.value })} /></label>
                  <label className="field"><span>Remarks</span><input value={form.remarks} maxLength={2000} onChange={(event) => setForm({ ...form, remarks: event.target.value })} /></label>
                </div>
              ) : (
                <div className="field-grid">
                  <label className="field"><span>Feeder code *</span><input value={form.feeder_code} maxLength={30} onChange={(event) => setForm({ ...form, feeder_code: event.target.value })} required /></label>
                  <label className="field"><span>Feeder name *</span><input value={form.feeder_name} maxLength={120} onChange={(event) => setForm({ ...form, feeder_name: event.target.value })} required /></label>
                  <label className="field"><span>Origin CSC</span><select value={form.origin_csc_id} onChange={(event) => setForm({ ...form, origin_csc_id: event.target.value })}><option value="">Not specified</option>{cscs.map((csc) => <option key={csc.csc_id} value={csc.csc_id}>{csc.csc_name}</option>)}</select></label>
                  <label className="field"><span>Voltage</span><select value={form.voltage_level} onChange={(event) => setForm({ ...form, voltage_level: event.target.value })}>{['33kV', '11kV', '400V'].map((value) => <option key={value}>{value}</option>)}</select></label>
                  <label className="field"><span>Source substation</span><input value={form.source_name} maxLength={120} onChange={(event) => setForm({ ...form, source_name: event.target.value })} /></label>
                  <label className="field"><span>External source</span><input value={form.external_source} maxLength={80} onChange={(event) => setForm({ ...form, external_source: event.target.value })} /></label>
                  <label className="field"><span>Status</span><select value={form.status} onChange={(event) => setForm({ ...form, status: event.target.value })}>{['ACTIVE', 'PLANNED', 'RETIRED'].map((value) => <option key={value}>{value}</option>)}</select></label>
                  <label className="field"><span>Remarks</span><input value={form.remarks} maxLength={255} onChange={(event) => setForm({ ...form, remarks: event.target.value })} /></label>
                </div>
              )}
              <div className="network-manager-form-actions">
                <button type="button" className="dash-btn-quiet dash-btn-sm" onClick={() => { setEditing(null); setFormOpen(false); setForm(blankRecord(kind)); }} disabled={saving}>Cancel</button>
                <button type="submit" className="dash-btn-primary dash-btn-sm" disabled={saving || (transformers && !options)}>{saving ? 'Saving…' : 'Save'}</button>
              </div>
            </form>
          )}

          {transformers && serialFor && (
            <form className="network-manager-form" onSubmit={saveSerial}>
              <h3>
                {serialFor.transformer_no ? 'Change serial number' : 'Add serial number'}
                {' — '}
                {serialLabel}
              </h3>

              <div className="field-grid">
                <label className="field">
                  <span>Current serial number</span>
                  <input value={serialFor.transformer_no || 'not recorded'} readOnly />
                </label>
                <label className="field">
                  <span>New serial number *</span>
                  <input
                    value={serialValue}
                    maxLength={60}
                    onChange={(event) => setSerialValue(event.target.value)}
                    autoFocus
                    required
                  />
                </label>
                <label className="field">
                  <span>Reason (optional)</span>
                  <input
                    value={serialReason}
                    maxLength={255}
                    onChange={(event) => setSerialReason(event.target.value)}
                    placeholder="e.g. replaced name plate, correction of a typing error"
                  />
                </label>
              </div>

              {serialFor.transformer_no && (
                <p className="td-empty">
                  When you save, <strong>{serialFor.transformer_no}</strong> is kept in the serial number history.
                </p>
              )}

              <h4>Serial number history</h4>
              {historyLoading ? (
                <p className="td-empty">Loading history…</p>
              ) : historyNote ? (
                <p className="td-empty">{historyNote}</p>
              ) : serialHistory.length === 0 ? (
                <p className="td-empty">No earlier serial numbers are recorded for this transformer.</p>
              ) : (
                <div className="depot-table-wrapper ax-mini-table">
                  <table className="depot-table">
                    <thead>
                      <tr>
                        <th>Earlier serial</th>
                        <th>Replaced by</th>
                        <th>Changed</th>
                        <th>By</th>
                        <th>Reason</th>
                      </tr>
                    </thead>
                    <tbody>
                      {serialHistory.map((entry, index) => (
                        <tr key={entry.history_id ?? `${entry.changed_at}-${index}`}>
                          <td>{entry.old_serial_no || '—'}</td>
                          <td>{entry.new_serial_no || '—'}</td>
                          <td>{formatWhen(entry.changed_at)}</td>
                          <td>{entry.changed_by_name || entry.changed_by || '—'}</td>
                          <td>{entry.reason || '—'}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}

              <div className="network-manager-form-actions">
                <button type="button" className="dash-btn-quiet dash-btn-sm" onClick={closeSerial} disabled={saving}>Cancel</button>
                <button type="submit" className="dash-btn-primary dash-btn-sm" disabled={saving}>
                  {saving ? 'Saving…' : serialFor.transformer_no ? 'Save new serial number' : 'Save serial number'}
                </button>
              </div>
            </form>
          )}

          {loading ? (
            <p className="td-empty">Loading…</p>
          ) : (
            <DataTable
              columns={[...columns, { key: 'row_actions', label: 'Actions', render: (row) => row.row_actions }]}
              rows={rowsWithActions}
              rowKey={(row) => transformers ? `tx-${row.transformer_id}` : `fd-${row.feeder_id}`}
              initialSortKey={transformers ? 'sin_no' : 'feeder_code'}
              initialSortDir="asc"
              emptyMessage={`No ${transformers ? 'transformers' : 'feeders'} found.`}
              dense
              maxHeight={360}
              showFooter={false}
            />
          )}
          {transformers && lastPage > 1 && (
            <div className="td-pager">
              <button
                type="button"
                className="dash-btn-quiet dash-btn-sm"
                onClick={() => setPage((current) => Math.max(1, current - 1))}
                disabled={page <= 1 || loading}
              >
                &larr; Previous
              </button>
              <span>Page {page} of {lastPage}</span>
              <button
                type="button"
                className="dash-btn-quiet dash-btn-sm"
                onClick={() => setPage((current) => Math.min(lastPage, current + 1))}
                disabled={page >= lastPage || loading}
              >
                Next &rarr;
              </button>
            </div>
          )}
        </div>
      </div>
    </div>
  );
};

export default ManageNetworkRecordsDialog;