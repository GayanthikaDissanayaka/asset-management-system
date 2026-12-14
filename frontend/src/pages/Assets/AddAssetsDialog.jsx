import React, { useEffect, useMemo, useState } from 'react';

import axiosClient from '../../api/axiosClient';
import { describeWriteError } from '../../components/Components/session';
import { num, formatNumber } from '../../components/Components/data';
import KvaLabel from '../../components/Components/KvaLabel';

const MAX_ROWS = 12;
const OTHER = '__other';
const ADD_NEW = '__add_new';

const blankRow = () => ({
  uid: Math.random().toString(36).slice(2),
  categoryId: '',
  assetTypeId: '',
  subTypeId: '',
  quantity: '',
  condition: '',
  serialNo: '',
  sinNo: '',
  substation: '',
  capacity: '',
  manufacturer: '',
  switchCode: '',
  switchName: '',
  xCoord: '',
  yCoord: '',
});

const isTransformer = (type) => /^TX_/i.test(type?.type_code || '');
const isSwitchgear = (type) => /^SW_/i.test(type?.type_code || '');
const isUnit = (type) => isTransformer(type) || isSwitchgear(type);
const isBoundaryMeter = (type) => /^BM_/i.test(type?.type_code || '');
const isLineType = (type) => /^LN_/i.test(type?.type_code || '');
const isConductorParent = (type) => ['LN_LV', 'LN_MV'].includes(type?.type_code);
const canAddType = (type) => ['POLE_RC', 'POLE_PSC'].includes(type?.type_code);
const subRequired = (type) => isTransformer(type) || isConductorParent(type);
const hasSubList = (type, subs) =>
  !!type && (subs.length > 0 || canAddType(type) || isTransformer(type));
const voltageOf = (type) =>
  ({ LN_LV: 'LV', LN_MV: 'MV', LN_HV: 'HV' }[type?.type_code] || null);
const subLabel = (type) =>
  isTransformer(type) ? 'Capacity (kVA)' : isConductorParent(type) ? 'Conductor' : 'Sub-type';

// The only types this dialog offers, in display order.
const OFFERED = [
  'TX_DIST', 'TX_BULK', 'TX_BULK_DIST',
  'SW_REMOTE', 'SW_MANUAL', 'SW_AUTO_RECLOSER', 'SW_LOAD_BREAK', 'SW_DDLO', 'SW_RMU', 'SW_ISOLATOR',
  'MH_PLANT', 'SOLAR_PV', 'DENDRO',
  'LN_POLE', 'LN_TOWER', 'LN_LV', 'LN_MV', 'LN_HV', 'CB_UG', 'BM_STD',
  'POLE_WOODEN', 'POLE_RC', 'POLE_PSC', 'POLE_STEEL',
];

const decimalsFor = (unit) => (unit === 'km' ? 3 : 0);

const bySubOrder = (a, b) =>
  Number(a.display_order ?? 0) - Number(b.display_order ?? 0) ||
  String(a.type_name).localeCompare(String(b.type_name), undefined, { numeric: true });

const CODE_PARENT = {
  CD_FLY: 'LN_LV',
  CD_ABC: 'LN_LV',
  CD_WEASEL: 'LN_MV',
  CD_RACOON: 'LN_MV',
  CD_COPPER: 'LN_MV',
  CD_LYNX: 'LN_MV',
  CD_ZEBRA: 'LN_MV',
};

const CAPACITY_CODE = /^(TX_BULK_DIST|TX_BULK|TX_DIST)_\d+$/;

const kvaOf = (type) => {
  if (type?.rated_kva != null && type.rated_kva !== '') return Number(type.rated_kva);
  const n = parseFloat(type?.type_name);
  return Number.isFinite(n) ? n : null;
};

const AddAssetsDialog = ({ open, options, optionsError, onClose, onSaved }) => {
  const [areaId, setAreaId] = useState('');
  const [cscId, setCscId] = useState('');
  const [rows, setRows] = useState([blankRow()]);
  const [remarks, setRemarks] = useState('');
  const [installDate, setInstallDate] = useState('');
  const [extraTypes, setExtraTypes] = useState([]);
  const [newTypeName, setNewTypeName] = useState({});

  const [errors, setErrors] = useState({});
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState('');
  const [result, setResult] = useState(null);

  useEffect(() => {
    if (!open) return;
    setAreaId('');
    setCscId('');
    setRows([blankRow()]);
    setRemarks('');
    setInstallDate('');
    setNewTypeName({});
    setErrors({});
    setSaveError('');
    setResult(null);
  }, [open]);

  useEffect(() => {
    if (!open) return undefined;
    const onKey = (e) => {
      if (e.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open, onClose]);

  const { areas, cscs, categories, types, conditions } = useMemo(
    () => ({
      areas: options?.areas || [],
      cscs: options?.cscs || [],
      categories: options?.categories || [],
      types: [...(options?.types || []), ...extraTypes],
      conditions: options?.conditions || [],
    }),
    [options, extraTypes]
  );

  const ready = Boolean(options) && areas.length > 0;

  const cscChoices = useMemo(
    () => cscs.filter((c) => !areaId || String(c.area_id) === String(areaId)),
    [cscs, areaId]
  );

  const typeById = useMemo(() => {
    const map = new Map();
    for (const t of types) map.set(String(t.asset_type_id), t);
    return map;
  }, [types]);

  const tree = useMemo(() => {
    const idByCode = new Map(types.map((t) => [t.type_code, String(t.asset_type_id)]));

    const parentIdOf = (t) => {
      if (t.parent_type_id) return String(t.parent_type_id);
      const code = CODE_PARENT[t.type_code] || CAPACITY_CODE.exec(t.type_code || '')?.[1];
      return (code && idByCode.get(code)) || null;
    };

    const childrenOf = new Map();
    const mainTypes = [];

    for (const t of types) {
      const offered = OFFERED.includes(t.type_code);
      if (offered) mainTypes.push(t);
      const parentId = parentIdOf(t);
      if (!offered && parentId && typeById.has(parentId)) {
        if (!childrenOf.has(parentId)) childrenOf.set(parentId, []);
        childrenOf.get(parentId).push(t);
      }
    }
    for (const list of childrenOf.values()) list.sort(bySubOrder);
    mainTypes.sort((a, b) => OFFERED.indexOf(a.type_code) - OFFERED.indexOf(b.type_code));

    return { childrenOf, mainTypes };
  }, [types, typeById]);

  // kVA rows that are not attached to any transformer type (shared by all of them)
  const sharedCapacities = useMemo(
    () =>
      types
        .filter(
          (t) =>
            t.rated_kva != null &&
            t.rated_kva !== '' &&
            !OFFERED.includes(t.type_code)
        )
        .sort((a, b) => kvaOf(a) - kvaOf(b)),
    [types]
  );

  const subTypesOf = (type) => {
    if (!type) return [];
    const own = tree.childrenOf.get(String(type.asset_type_id)) || [];
    if (own.length === 0 && isTransformer(type)) {
      return sharedCapacities.filter(
        (t) => String(t.category_id) === String(type.category_id)
      );
    }
    return own;
  };

  // The type that is actually saved for a line (null while it is incomplete).
  const leafOf = (row) => {
    const main = typeById.get(String(row.assetTypeId));
    if (!main) return null;
    if (!hasSubList(main, subTypesOf(main))) return main;
    if (row.subTypeId === OTHER) return main;
    if (!row.subTypeId) return subRequired(main) ? null : main;
    if (row.subTypeId === ADD_NEW) return null;
    return typeById.get(String(row.subTypeId)) || null;
  };

  const chosenCsc = cscs.find((c) => String(c.csc_id) === String(cscId));

  const setRow = (uid, patch) =>
    setRows((list) => list.map((r) => (r.uid === uid ? { ...r, ...patch } : r)));

  const clearError = (key) =>
    setErrors((found) => {
      if (!(key in found)) return found;
      const { [key]: _gone, ...rest } = found;
      return rest;
    });

  const addNewType = async (row, main) => {
    const name = (newTypeName[row.uid] || '').trim();
    if (!name) return;
    try {
      const { data } = await axiosClient.post('/network/asset-types', {
        parent_type_id: main.asset_type_id,
        type_name: name,
      });
      setExtraTypes((list) => [...list, data.type]);
      setRow(row.uid, { subTypeId: String(data.type.asset_type_id) });
      setNewTypeName((m) => ({ ...m, [row.uid]: '' }));
      clearError(`subtype-${row.uid}`);
    } catch (err) {
      setErrors((found) => ({ ...found, [`subtype-${row.uid}`]: describeWriteError(err) }));
    }
  };

  const pending = (() => {
    const byUnit = new Map();
    for (const row of rows) {
      const leaf = leafOf(row);
      const qty = isUnit(leaf) ? 1 : num(row.quantity);
      if (!leaf || qty <= 0) continue;
      byUnit.set(leaf.unit_of_measure, (byUnit.get(leaf.unit_of_measure) || 0) + qty);
    }
    return Array.from(byUnit, ([unit, quantity]) => ({ unit, quantity }));
  })();

  const validate = () => {
    const found = {};

    if (!cscId) found.cscId = 'Choose the CSC this belongs to.';

    const filled = rows.filter((r) => r.assetTypeId || r.quantity);
    if (filled.length === 0) found.rows = 'Add at least one asset.';

    for (const row of filled) {
      if (!row.assetTypeId) {
        found[`type-${row.uid}`] = 'Choose an asset type.';
        continue;
      }

      const main = typeById.get(String(row.assetTypeId));
      const subs = subTypesOf(main);
      if (hasSubList(main, subs)) {
        if (row.subTypeId === ADD_NEW) {
          found[`subtype-${row.uid}`] = 'Save the new type first, or pick one from the list.';
          continue;
        }
        if (subRequired(main) && !row.subTypeId) {
          const label = isTransformer(main)
            ? 'capacity (kVA)'
            : subLabel(main).toLowerCase();
          found[`subtype-${row.uid}`] = `Choose the ${label}.`;
          continue;
        }
        if (row.subTypeId === OTHER && num(row.capacity) <= 0) {
          found[`subtype-${row.uid}`] = 'Type the kVA rating.';
          continue;
        }
      }

      const rowType = leafOf(row);
      if (isTransformer(rowType)) {
        if (!row.serialNo.trim()) found[`serial-${row.uid}`] = 'Enter the serial number.';
        if (!row.substation.trim()) found[`sub-${row.uid}`] = 'Enter the substation it serves.';
        continue;
      }
      if (isSwitchgear(rowType)) {
        if (!row.switchCode.trim()) found[`code-${row.uid}`] = 'Enter the switch code.';
        continue;
      }

      if (isBoundaryMeter(rowType)) {
        const xs = String(row.xCoord).trim();
        const ys = String(row.yCoord).trim();
        if (xs === '' || ys === '' || !Number.isFinite(Number(xs)) || !Number.isFinite(Number(ys))) {
          found[`xy-${row.uid}`] = 'Enter both Start X and End Y as numbers.';
        }
      }

      const qty = num(row.quantity);
      if (qty <= 0) {
        found[`qty-${row.uid}`] = 'Enter how many.';
        continue;
      }

      if (rowType && !rowType.allow_decimal && qty % 1 !== 0) {
        found[`qty-${row.uid}`] = `${rowType.type_name} is counted in whole ${rowType.unit_of_measure}.`;
      }
    }

    const serials = rows
      .filter((r) => isTransformer(leafOf(r)))
      .map((r) => r.serialNo.trim().toUpperCase().replace(/[^A-Z0-9]/g, ''))
      .filter(Boolean);
    if (new Set(serials).size !== serials.length) {
      found.rows = 'The same serial number is entered twice.';
    }

    const codes = rows
      .filter((r) => isSwitchgear(leafOf(r)))
      .map((r) => r.switchCode.trim().toUpperCase())
      .filter(Boolean);
    if (new Set(codes).size !== codes.length) {
      found.rows = 'The same switch code is entered twice.';
    }

    setErrors(found);
    return Object.keys(found).length === 0;
  };

  const save = async () => {
    if (!validate()) return;

    setSaving(true);
    setSaveError('');

    const txRows = rows.filter((r) => isTransformer(leafOf(r)));
    const swRows = rows.filter((r) => isSwitchgear(leafOf(r)));
    const countRows = rows.filter((r) => {
      const leaf = leafOf(r);
      return leaf && !isUnit(leaf) && num(r.quantity) > 0;
    });

    const common = {
      csc_id: cscId,
      install_date: installDate || null,
      remarks: remarks.trim() || null,
    };

    const added = [];
    const messages = [];
    let last = null;
    const savedParts = [];

    try {
      if (txRows.length > 0) {
        const { data } = await axiosClient.post('/network/transformers', {
          ...common,
          transformers: txRows.map((r) => {
            const main = typeById.get(String(r.assetTypeId));
            const leaf = leafOf(r);
            const fixedKva = leaf && leaf !== main ? kvaOf(leaf) : null;
            return {
              asset_type_id: main.asset_type_id,
              serial_no: r.serialNo.trim(),
              old_sin_no: r.sinNo.trim() || null,
              substation_name: r.substation.trim(),
              capacity_kva:
                fixedKva != null ? fixedKva : r.subTypeId === OTHER ? num(r.capacity) : null,
              manufacturer: r.manufacturer.trim() || null,
              condition_status: r.condition || null,
            };
          }),
        });
        last = data;
        added.push(...(data.added || []));
        if (data.message) messages.push(data.message);
        savedParts.push('transformers');
        setRows((list) => list.filter((r) => !isTransformer(leafOf(r))));
      }

      if (swRows.length > 0) {
        const { data } = await axiosClient.post('/network/switchgear', {
          csc_id: cscId,
          remarks: common.remarks,
          switchgear: swRows.map((r) => ({
            asset_type_id: leafOf(r).asset_type_id,
            switch_code: r.switchCode.trim(),
            switch_name: r.switchName.trim() || null,
            nearest_substation: r.substation.trim() || null,
          })),
        });
        last = data;
        added.push(...(data.added || []));
        if (data.message) messages.push(data.message);
        savedParts.push('switches');
        setRows((list) => list.filter((r) => !isSwitchgear(leafOf(r))));
      }

      if (countRows.length > 0) {
        const { data } = await axiosClient.post('/network/assets/records', {
          ...common,
          items: countRows.map((r) => {
            const main = typeById.get(String(r.assetTypeId));
            const voltage = voltageOf(main);
            return {
              asset_type_id: leafOf(r).asset_type_id,
              quantity: num(r.quantity),
              condition_status: r.condition || null,
              ...(isLineType(main)
                ? { line_type_id: r.assetTypeId, ...(voltage ? { voltage_class: voltage } : {}) }
                : {}),
              ...(isBoundaryMeter(leafOf(r))
                ? { x_coord: Number(r.xCoord), y_coord: Number(r.yCoord) }
                : {}),
            };
          }),
        });
        last = data;
        added.push(...(data.added || []));
        if (data.message) messages.push(data.message);
      }

      const combined = { ...last, added, message: messages.join(' ') };
      setResult(combined);
      onSaved?.(combined);
    } catch (err) {
      console.error('[AddAssetsDialog] save failed:', err?.response?.data || err);

      const why =
        err?.response?.data?.message ||
        err?.response?.data?.error ||
        describeWriteError(err);

      setSaveError(
        savedParts.length > 0
          ? `The ${savedParts.join(' and ')} were saved. The other lines were not: ${why}`
          : why
      );

      if (savedParts.length > 0 && last) onSaved?.(last);
    } finally {
      setSaving(false);
    }
  };

  const addMoreHere = () => {
    setRows([blankRow()]);
    setRemarks('');
    setErrors({});
    setSaveError('');
    setResult(null);
  };

  if (!open) return null;

  return (
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div
        className="dialog ax-add-dialog"
        role="dialog"
        aria-modal="true"
        aria-label="Add assets"
        onClick={(e) => e.stopPropagation()}
      >
        <header className="dialog-head">
          <div>
            <h2>{result ? 'Saved' : 'Add assets to a place'}</h2>
            <p>
              {result
                ? `${result.place.csc_name} CSC · ${result.place.area_name} area`
                : chosenCsc
                ? `Recording against ${chosenCsc.csc_name} CSC.`
                : 'Choose where these assets are, then what they are.'}
            </p>
          </div>

          <button type="button" className="dialog-close" onClick={onClose} aria-label="Close">
            &times;
          </button>
        </header>

        <div className="dialog-body">
          {!options && !optionsError && (
            <div className="dialog-notice">Loading areas, CSCs and asset types...</div>
          )}

          {optionsError && <div className="dialog-error">{optionsError}</div>}

          {result ? (
            <>
              <div className="ax-saved-banner">{result.message}</div>

              <section className="ax-detail-block">
                <h3>What this entry added</h3>
                <ul className="ax-holdings">
                  {result.added.map((a) => (
                    <li key={a.record_id ?? a.transformer_id ?? a.switchgear_id}>
                      <span className="ax-holding-name">
                        {a.type_name}
                        <em className="ax-holding-cat">
                          {a.serial_no
                            ? `Serial ${a.serial_no} · ${a.substation_name}`
                            : a.switch_code
                            ? `Switch ${a.switch_code}${a.nearest_substation ? ` · ${a.nearest_substation}` : ''}`
                            : a.category_name}
                        </em>
                      </span>
                      <span className="ax-holding-value">
                        {formatNumber(a.quantity, decimalsFor(a.unit_of_measure))}{' '}
                        <em>{a.unit_of_measure}</em>
                      </span>
                      <span className="ax-holding-recs">saved</span>
                    </li>
                  ))}
                </ul>
              </section>

              <section className="ax-detail-block">
                <h3>What {result.place.csc_name} CSC holds now</h3>
                <p className="ax-block-hint">
                  Including this entry. Check it before adding anything else —
                  this is the figure that catches a batch entered twice.
                </p>

                <div className="ax-saved-totals">
                  {result.place_totals.map((t) => (
                    <div key={t.unit_of_measure} className="ax-saved-total">
                      <span className="summary-value">
                        {formatNumber(t.quantity, decimalsFor(t.unit_of_measure))}{' '}
                        <em>{t.unit_of_measure}</em>
                      </span>
                      <span className="summary-hint">
                        across {formatNumber(t.records)} records
                      </span>
                    </div>
                  ))}
                </div>

                <ul className="ax-holdings">
                  {result.place_categories.map((c) => (
                    <li key={`${c.category_id}-${c.unit_of_measure}`}>
                      <span className="ax-holding-name">{c.category_name}</span>
                      <span className="ax-holding-value">
                        {formatNumber(c.quantity, decimalsFor(c.unit_of_measure))}{' '}
                        <em>{c.unit_of_measure}</em>
                      </span>
                      <span className="ax-holding-recs">{formatNumber(c.records)} records</span>
                    </li>
                  ))}
                </ul>
              </section>

              <p className="ax-block-hint">
                These are in the register now. They appear in the totals on this
                page, in the CSC breakdown, and in the exported report.
              </p>
            </>
          ) : (
            <>
              <div className="field-grid">
                <label className="field">
                  <span>Area *</span>
                  <select
                    value={areaId}
                    onChange={(e) => {
                      setAreaId(e.target.value);
                      setCscId('');
                    }}
                    disabled={!ready}
                  >
                    <option value="">Select an area</option>
                    {areas.map((a) => (
                      <option key={a.area_id} value={a.area_id}>
                        {a.area_name} ({a.area_code})
                      </option>
                    ))}
                  </select>
                </label>

                <label className="field">
                  <span>CSC *</span>
                  <select
                    value={cscId}
                    onChange={(e) => setCscId(e.target.value)}
                    disabled={!ready}
                    className={errors.cscId ? 'invalid' : ''}
                  >
                    <option value="">{areaId ? 'Select a CSC' : 'All CSCs'}</option>
                    {cscChoices.map((c) => (
                      <option key={c.csc_id} value={c.csc_id}>
                        {c.csc_name} ({c.csc_code})
                      </option>
                    ))}
                  </select>
                  {errors.cscId && <em className="field-error">{errors.cscId}</em>}
                </label>

                <label className="field">
                  <span>Installed on</span>
                  <input
                    type="date"
                    value={installDate}
                    onChange={(e) => setInstallDate(e.target.value)}
                  />
                </label>

                <label className="field">
                  <span>Remarks</span>
                  <input
                    type="text"
                    value={remarks}
                    maxLength={500}
                    placeholder="Optional note kept with the entry"
                    onChange={(e) => setRemarks(e.target.value)}
                  />
                </label>
              </div>

              <section className="ax-detail-block">
                <h3>What is being added</h3>
                {errors.rows && <div className="dialog-error">{errors.rows}</div>}

                <ul className="ax-add-rows">
                  {rows.map((row, index) => {
                    const main = typeById.get(String(row.assetTypeId));
                    const subChoices = subTypesOf(main);
                    const hasSub = hasSubList(main, subChoices);
                    const showLabels = index === 0;
                    const leaf = leafOf(row);
                    const type = leaf || main;
                    const txType = isTransformer(type);
                    const swType = isSwitchgear(type);
                    const bmType = isBoundaryMeter(type);
                    const fixedKva = leaf && leaf !== main ? kvaOf(leaf) : null;

                    const typeChoices = row.categoryId
                      ? tree.mainTypes.filter(
                          (t) => String(t.category_id) === String(row.categoryId)
                        )
                      : [];

                    return (
                      <li key={row.uid} className="ax-add-row">
                        <label className="field">
                          <span>{showLabels ? 'Main asset *' : ''}</span>
                          <select
                            value={row.categoryId}
                            onChange={(e) =>
                              setRow(row.uid, {
                                categoryId: e.target.value,
                                assetTypeId: '',
                                subTypeId: '',
                                capacity: '',
                                xCoord: '',
                                yCoord: '',
                              })
                            }
                            disabled={!ready}
                          >
                            <option value="">Select</option>
                            {categories.map((c) => (
                              <option key={c.category_id} value={c.category_id}>
                                {c.category_name}
                              </option>
                            ))}
                          </select>
                        </label>

                        <label className="field">
                          <span>{showLabels ? 'Type *' : ''}</span>
                          <select
                            value={row.assetTypeId}
                            onChange={(e) =>
                              setRow(row.uid, {
                                assetTypeId: e.target.value,
                                subTypeId: '',
                                capacity: '',
                                xCoord: '',
                                yCoord: '',
                              })
                            }
                            disabled={!ready || !row.categoryId}
                            className={errors[`type-${row.uid}`] ? 'invalid' : ''}
                          >
                            <option value="">Select a type</option>
                            {typeChoices.map((t) => (
                              <option key={t.asset_type_id} value={t.asset_type_id}>
                                {t.type_name}
                              </option>
                            ))}
                          </select>
                          {errors[`type-${row.uid}`] && (
                            <em className="field-error">{errors[`type-${row.uid}`]}</em>
                          )}
                        </label>

                        {hasSub && (
                          <label className="field">
                            <span>
                              {showLabels && (
                                <>
                                  {isTransformer(main) ? (
                                    <>Capacity (<KvaLabel>kVA</KvaLabel>)</>
                                  ) : (
                                    subLabel(main)
                                  )}
                                  {subRequired(main) ? ' *' : ''}
                                </>
                              )}
                            </span>
                            <select
                              value={row.subTypeId}
                              onChange={(e) => {
                                setRow(row.uid, { subTypeId: e.target.value, capacity: '' });
                                clearError(`subtype-${row.uid}`);
                              }}
                              className={errors[`subtype-${row.uid}`] ? 'invalid' : ''}
                            >
                              <option value="">
                                {subRequired(main) ? 'Select' : 'Not specified'}
                              </option>
                              {subChoices.map((t) => (
                                <option key={t.asset_type_id} value={t.asset_type_id}>
                                  {isTransformer(main) && kvaOf(t) != null
                                    ? `${kvaOf(t)} kVA`
                                    : t.type_name}
                                </option>
                              ))}
                              {isTransformer(main) && (
                                <option value={OTHER}>Other (type kVA)</option>
                              )}
                              {canAddType(main) && (
                                <option value={ADD_NEW}>+ Add new type</option>
                              )}
                            </select>
                            {errors[`subtype-${row.uid}`] && (
                              <em className="field-error">{errors[`subtype-${row.uid}`]}</em>
                            )}
                          </label>
                        )}

                        {hasSub && row.subTypeId === ADD_NEW && (
                          <div className="field">
                            <span>{showLabels ? 'New type name' : ''}</span>
                            <div className="ax-qty-input">
                              <input
                                type="text"
                                maxLength={80}
                                value={newTypeName[row.uid] || ''}
                                onChange={(e) =>
                                  setNewTypeName((m) => ({ ...m, [row.uid]: e.target.value }))
                                }
                              />
                              <button
                                type="button"
                                className="dash-btn-quiet dash-btn-sm"
                                onClick={() => addNewType(row, main)}
                              >
                                Save
                              </button>
                            </div>
                          </div>
                        )}

                        {txType || swType ? (
                          <div className="field ax-qty">
                            <span>{showLabels ? 'Quantity *' : ''}</span>
                            <div
                              className="ax-qty-input"
                              title={
                                txType
                                  ? 'Each transformer is one unit with its own serial number'
                                  : 'Each switch is one unit with its own switch code'
                              }
                            >
                              <input
                                type="text"
                                value="1"
                                disabled
                                aria-label={txType ? 'One transformer' : 'One switch'}
                              />
                              <em>nos</em>
                            </div>
                          </div>
                        ) : (
                          <label className="field ax-qty">
                            <span>{showLabels ? 'Quantity *' : ''}</span>
                            <div className="ax-qty-input">
                              <input
                                type="number"
                                min="0"
                                step={type?.allow_decimal ? '0.001' : '1'}
                                value={row.quantity}
                                placeholder="0"
                                onChange={(e) => setRow(row.uid, { quantity: e.target.value })}
                                className={errors[`qty-${row.uid}`] ? 'invalid' : ''}
                              />
                              <em>{type?.unit_of_measure || '—'}</em>
                            </div>
                            {errors[`qty-${row.uid}`] && (
                              <em className="field-error">{errors[`qty-${row.uid}`]}</em>
                            )}
                          </label>
                        )}

                        <label className="field">
                          <span>{showLabels ? 'Condition' : ''}</span>
                          <select
                            value={swType ? '' : row.condition}
                            onChange={(e) => setRow(row.uid, { condition: e.target.value })}
                            disabled={swType}
                            title={swType ? 'Condition is not kept for switchgear' : undefined}
                          >
                            <option value="">Not recorded</option>
                            {conditions
                              .filter((c) => c !== 'UNKNOWN')
                              .map((c) => (
                                <option key={c} value={c}>
                                  {c}
                                </option>
                              ))}
                          </select>
                        </label>

                        <button
                          type="button"
                          className="ax-row-remove"
                          onClick={() =>
                            setRows((list) =>
                              list.length === 1
                                ? [blankRow()]
                                : list.filter((r) => r.uid !== row.uid)
                            )
                          }
                          aria-label="Remove this line"
                          title="Remove this line"
                        >
                          &times;
                        </button>

                        {txType && (
                          <div className="ax-tx-fields">
                            <p className="ax-tx-note">
                              Recorded as one transformer in the register, with its own serial number.
                            </p>

                            <label className="field">
                              <span>Serial no. *</span>
                              <input
                                type="text"
                                value={row.serialNo}
                                maxLength={60}
                                placeholder="e.g. T12U025030051"
                                onChange={(e) => setRow(row.uid, { serialNo: e.target.value })}
                                className={errors[`serial-${row.uid}`] ? 'invalid' : ''}
                              />
                              {errors[`serial-${row.uid}`] && (
                                <em className="field-error">{errors[`serial-${row.uid}`]}</em>
                              )}
                            </label>

                            <label className="field">
                              <span>Substation *</span>
                              <input
                                type="text"
                                value={row.substation}
                                maxLength={255}
                                placeholder="e.g. Lower King Street"
                                onChange={(e) => setRow(row.uid, { substation: e.target.value })}
                                className={errors[`sub-${row.uid}`] ? 'invalid' : ''}
                              />
                              {errors[`sub-${row.uid}`] && (
                                <em className="field-error">{errors[`sub-${row.uid}`]}</em>
                              )}
                            </label>

                            <label className="field">
                              <span>SIN no.</span>
                              <input
                                type="text"
                                value={row.sinNo}
                                maxLength={40}
                                placeholder="e.g. UBB 055"
                                onChange={(e) => setRow(row.uid, { sinNo: e.target.value })}
                              />
                            </label>

                            {fixedKva != null ? (
                              <label className="field">
                                <span>Capacity (<KvaLabel>kVA</KvaLabel>)</span>
                                <input type="text" value={fixedKva} disabled />
                              </label>
                            ) : row.subTypeId === OTHER ? (
                              <label className="field">
                                <span>Capacity (<KvaLabel>kVA</KvaLabel>) *</span>
                                <input
                                  type="number"
                                  min="0"
                                  value={row.capacity}
                                  placeholder="e.g. 250"
                                  onChange={(e) => setRow(row.uid, { capacity: e.target.value })}
                                />
                              </label>
                            ) : null}

                            <label className="field">
                              <span>Manufacturer</span>
                              <input
                                type="text"
                                value={row.manufacturer}
                                maxLength={80}
                                placeholder="e.g. LTL"
                                onChange={(e) => setRow(row.uid, { manufacturer: e.target.value })}
                              />
                            </label>
                          </div>
                        )}

                        {swType && (
                          <div className="ax-tx-fields">
                            <p className="ax-tx-note">
                              Recorded as one switch in the switchgear register, with its own switch code.
                            </p>

                            <label className="field">
                              <span>Switch code *</span>
                              <input
                                type="text"
                                value={row.switchCode}
                                maxLength={30}
                                placeholder="e.g. BDL-AR-003"
                                onChange={(e) => setRow(row.uid, { switchCode: e.target.value })}
                                className={errors[`code-${row.uid}`] ? 'invalid' : ''}
                              />
                              {errors[`code-${row.uid}`] && (
                                <em className="field-error">{errors[`code-${row.uid}`]}</em>
                              )}
                            </label>

                            <label className="field">
                              <span>Name</span>
                              <input
                                type="text"
                                value={row.switchName}
                                maxLength={200}
                                onChange={(e) => setRow(row.uid, { switchName: e.target.value })}
                              />
                            </label>

                            <label className="field">
                              <span>Nearest substation</span>
                              <input
                                type="text"
                                value={row.substation}
                                maxLength={120}
                                placeholder="e.g. Lower King Street"
                                onChange={(e) => setRow(row.uid, { substation: e.target.value })}
                              />
                            </label>
                          </div>
                        )}

                        {bmType && (
                          <div className="ax-tx-fields">
                            <p className="ax-tx-note">Enter the Start X and End Y values.</p>

                            <label className="field">
                              <span>Start X *</span>
                              <input
                                type="number"
                                inputMode="decimal"
                                step="any"
                                value={row.xCoord}
                                onChange={(e) => setRow(row.uid, { xCoord: e.target.value })}
                                className={errors[`xy-${row.uid}`] ? 'invalid' : ''}
                              />
                            </label>

                            <label className="field">
                              <span>End Y *</span>
                              <input
                                type="number"
                                inputMode="decimal"
                                step="any"
                                value={row.yCoord}
                                onChange={(e) => setRow(row.uid, { yCoord: e.target.value })}
                                className={errors[`xy-${row.uid}`] ? 'invalid' : ''}
                              />
                            </label>

                            {errors[`xy-${row.uid}`] && (
                              <em className="field-error">{errors[`xy-${row.uid}`]}</em>
                            )}
                          </div>
                        )}
                      </li>
                    );
                  })}
                </ul>

                <button
                  type="button"
                  className="dash-btn-quiet dash-btn-sm"
                  onClick={() => setRows((list) => [...list, blankRow()])}
                  disabled={rows.length >= MAX_ROWS}
                >
                  + Another asset
                </button>

                {rows.length >= MAX_ROWS && (
                  <p className="ax-block-hint">
                    {MAX_ROWS} lines at a time. Save these, then add more.
                  </p>
                )}
              </section>

              {pending.length > 0 && (
                <div className="ax-pending">
                  This entry adds{' '}
                  {pending
                    .map((p) => `${formatNumber(p.quantity, decimalsFor(p.unit))} ${p.unit}`)
                    .join(' and ')}
                  {chosenCsc ? ` to ${chosenCsc.csc_name} CSC.` : '.'}
                </div>
              )}

              {saveError && <div className="dialog-error">{saveError}</div>}
            </>
          )}
        </div>

        <footer className="dialog-foot">
          <span />

          <div className="dialog-foot-right">
            {result ? (
              <>
                <button type="button" className="dash-btn-quiet" onClick={addMoreHere}>
                  Add more here
                </button>
                <button type="button" className="dash-btn-primary" onClick={onClose}>
                  Done
                </button>
              </>
            ) : (
              <>
                <button type="button" className="dash-btn-quiet" onClick={onClose}>
                  Cancel
                </button>
                <button
                  type="button"
                  className="dash-btn-primary"
                  onClick={save}
                  disabled={saving || !ready}
                >
                  {saving ? 'Saving...' : 'Save assets'}
                </button>
              </>
            )}
          </div>
        </footer>
      </div>
    </div>
  );
};

export default AddAssetsDialog;