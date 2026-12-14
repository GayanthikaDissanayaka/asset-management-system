import React, { useEffect, useState } from 'react';

import axiosClient from '../../api/axiosClient';
import { describeWriteError } from './session';

const NetworkLocationDialog = ({ kind, place, placeOptions, onClose, onCreated }) => {
  const isArea = kind === 'area';
  const title = isArea ? 'Add area' : 'Add CSC';
  const [form, setForm] = useState(() => ({
    province_id: String(place?.provinceId || placeOptions?.provinces?.[0]?.province_id || ''),
    area_id: String(place?.areaId || ''),
    area_code: '',
    area_name: '',
    csc_code: '',
    csc_name: '',
  }));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    const onKey = (event) => {
      if (event.key === 'Escape' && !saving) onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose, saving]);

  const save = async (event) => {
    event.preventDefault();
    if (saving) return;

    setSaving(true);
    setError('');
    try {
      const payload = isArea
        ? {
            province_id: form.province_id,
            area_code: form.area_code.trim(),
            area_name: form.area_name.trim(),
          }
        : {
            area_id: form.area_id,
            csc_code: form.csc_code.trim(),
            csc_name: form.csc_name.trim(),
          };
      const { data } = await axiosClient.post(
        isArea ? '/network/areas' : '/network/cscs',
        payload
      );
      onCreated(data.message);
      onClose();
    } catch (requestError) {
      const validationMessage = Object.values(requestError.response?.data?.errors || {})
        .flat()
        .find(Boolean);
      setError(
        validationMessage ||
          describeWriteError(requestError, `Could not add this ${isArea ? 'area' : 'CSC'}.`)
      );
    } finally {
      setSaving(false);
    }
  };

  const provinces = placeOptions?.provinces || [];
  const areas = placeOptions?.areas || [];

  return (
    <div
      className="dialog-backdrop"
      role="presentation"
      onClick={() => {
        if (!saving) onClose();
      }}
    >
      <div
        className="dialog network-location-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="network-location-title"
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog-head">
          <div>
            <h2 id="network-location-title">{title}</h2>
            <p>{isArea ? 'Create an operational area.' : 'Create a customer service centre in an area.'}</p>
          </div>
          <button type="button" className="dialog-close" onClick={onClose} aria-label="Close" disabled={saving}>
            &times;
          </button>
        </header>

        <form onSubmit={save}>
          <div className="dialog-body">
            {error && <div className="dialog-error" role="alert">{error}</div>}
            <div className="field-grid">
              {isArea ? (
                <>
                  <label className="field">
                    <span>Province *</span>
                    <select
                      value={form.province_id}
                      onChange={(event) => setForm({ ...form, province_id: event.target.value })}
                      required
                    >
                      <option value="">Select province</option>
                      {provinces.map((province) => (
                        <option key={province.province_id} value={province.province_id}>
                          {province.province_name}
                        </option>
                      ))}
                    </select>
                  </label>
                  <label className="field">
                    <span>Area code *</span>
                    <input
                      value={form.area_code}
                      placeholder="e.g. BDL"
                      maxLength={10}
                      onChange={(event) => setForm({ ...form, area_code: event.target.value })}
                      required
                    />
                  </label>
                  <label className="field">
                    <span>Area name *</span>
                    <input
                      value={form.area_name}
                      placeholder="Area name"
                      maxLength={100}
                      onChange={(event) => setForm({ ...form, area_name: event.target.value })}
                      required
                    />
                  </label>
                  <p className="network-location-help">The area number is assigned automatically.</p>
                </>
              ) : (
                <>
                  <label className="field">
                    <span>Area *</span>
                    <select
                      value={form.area_id}
                      onChange={(event) => setForm({ ...form, area_id: event.target.value })}
                      required
                    >
                      <option value="">Select area</option>
                      {areas.map((area) => (
                        <option key={area.area_id} value={area.area_id}>
                          {area.area_name} ({area.area_code})
                        </option>
                      ))}
                    </select>
                  </label>
                  <label className="field">
                    <span>CSC code *</span>
                    <input
                      value={form.csc_code}
                      placeholder="e.g. BDL-CSC01"
                      maxLength={15}
                      onChange={(event) => setForm({ ...form, csc_code: event.target.value })}
                      required
                    />
                  </label>
                  <label className="field">
                    <span>CSC name *</span>
                    <input
                      value={form.csc_name}
                      placeholder="CSC name"
                      maxLength={100}
                      onChange={(event) => setForm({ ...form, csc_name: event.target.value })}
                      required
                    />
                  </label>
                </>
              )}
            </div>
          </div>
          <footer className="dialog-foot">
            <span />
            <div className="dialog-foot-right">
              <button type="button" className="dash-btn-quiet" onClick={onClose} disabled={saving}>
                Cancel
              </button>
              <button type="submit" className="dash-btn-primary" disabled={saving}>
                {saving ? 'Saving...' : `Add ${isArea ? 'area' : 'CSC'}`}
              </button>
            </div>
          </footer>
        </form>
      </div>
    </div>
  );
};

export default NetworkLocationDialog;
