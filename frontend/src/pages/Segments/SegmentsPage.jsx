import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';

import axiosClient from '../../api/axiosClient';
import { canWriteNetwork, useCurrentUser } from '../../components/Components/session';
import edlMark from '../Auth/edl-mark.png';
import PdfMapViewer, { findSegmentInPdf } from './pdfmapviwer'; // file name as saved in this folder

import '../Dashboard/Dashbord.css';
import './segments.css';

const MAX_MAP_IMAGES = 17;

// segment_map_points: where a segment sits on a map sheet (x_pct / y_pct = % of the picture).
// Change this one line if your API route has a different name.
const MAP_POINTS_ENDPOINT = '/network/segment-map-points';

// Add / edit / delete segment.
//   Add    -> POST   /network/segments/main   (saved to the `segments` table)
//   Edit   -> PATCH  /network/segments/{code}
//   Delete -> DELETE /network/segments/{code}
const SEGMENTS_API = '/network/segments';
const VOLTAGES = ['33kV', '11kV', '400V'];
const STATUSES = ['ACTIVE', 'PLANNED', 'RETIRED'];

// The original map filenames retain these local spellings.  Keep the
// aliases with the map lookup rather than changing the operational CSC names.
const MAP_NAME_ALIASES = {
  KANDAKETIYA: ['KANDAKATIYA'],
  MAHIYANGANAYA: ['MAHIYANGANA'],
  PASSARA: ['PASARA'],
};

// The segment number (BDSM010 ...) is the key now: segments.segment_no.
const segmentKey = (segment) => segment.segment_no ?? segment.segment_code;
// feeders.feeder_id is the feeder name (e.g. "Badulla F1").
const feederLabel = (segment) =>
  segment.feeder_name || segment.feeder_id || segment.feeder_code || 'No feeder';
// The switch lookup names segments by segment_no and segment_code, the
// segment search by segment_code alone; either may be what is selected.
const switchSegmentCode = (segment) => segment.segment_code || segment.segment_no;
const isSegment = (segment, code) =>
  Boolean(code) && (segment.segment_no === code || segment.segment_code === code);
// Rows that come from sub_segments carry their parent main segment.
const isSub = (segment) => segment.segment_type === 'SUB' || Boolean(segment.parent_segment_no);

function describeError(error, fallback) {
  if (error.response?.status === 422) {
    const errors = error.response.data?.errors || {};
    const first = Object.values(errors).flat()[0];
    return first || error.response.data?.message || fallback;
  }

  return error.response?.data?.message || fallback;
}

/* ====================== ADD / EDIT SEGMENT FORM ====================== */

const EMPTY_FORM = {
  segment_no: '',
  parent_segment_no: '',
  csc_id: '',
  feeder_id: '',
  length_km: '',
  voltage_level: '33kV',
  status: 'ACTIVE',
  circuit_no: '1',
  also_in_cscs: '',
  from_point: '',
  to_point: '',
  switch_nos: '',
  transformer_nos: '',
  remarks: '',
};

const blank = (value) => (value === null || value === undefined ? '' : String(value));
const textOrNull = (value) => {
  const trimmed = String(value ?? '').trim();
  return trimmed === '' ? null : trimmed;
};
const numberOrNull = (value) => (String(value).trim() === '' ? null : Number(value));

function SegmentFormModal({ mode, segment, onClose, onSaved }) {
  const isEdit = mode === 'edit';
  const editingNo = isEdit && segment ? segmentKey(segment) : '';
  // Only matters when editing an existing sub-segment: it stays in its main's CSC.
  const editingSub = isEdit && segment ? isSub(segment) : false;

  const [form, setForm] = useState(EMPTY_FORM);
  const [options, setOptions] = useState({ cscs: [], feeders: [] });
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const setField = (field) => (event) => {
    const { value } = event.target;
    setForm((current) => ({ ...current, [field]: value }));
  };

  // Dropdown lists, and (when editing) the full record.
  useEffect(() => {
    let active = true;
    (async () => {
      try {
        const requests = [axiosClient.get(`${SEGMENTS_API}/options`)];
        if (isEdit) requests.push(axiosClient.get(`${SEGMENTS_API}/${encodeURIComponent(editingNo)}`));
        const [optionResponse, detailResponse] = await Promise.all(requests);
        if (!active) return;

        setOptions({
          cscs: optionResponse.data?.cscs || [],
          feeders: optionResponse.data?.feeders || [],
        });

        if (detailResponse) {
          const row = detailResponse.data || {};
          setForm({
            ...EMPTY_FORM,
            segment_no: blank(row.segment_no),
            parent_segment_no: blank(row.parent_segment_no),
            csc_id: blank(row.csc_id),
            feeder_id: blank(row.feeder_id),
            length_km: row.length_km === null || row.length_km === undefined
              ? ''
              : String(parseFloat(Number(row.length_km).toFixed(6))),
            voltage_level: blank(row.voltage_level) || '33kV',
            status: blank(row.status) || 'ACTIVE',
            circuit_no: blank(row.circuit_no) || '1',
            also_in_cscs: blank(row.also_in_cscs),
            from_point: blank(row.from_point),
            to_point: blank(row.to_point),
            switch_nos: blank(row.switch_nos),
            transformer_nos: blank(row.transformer_nos),
            remarks: blank(row.remarks),
          });
        }
      } catch (requestError) {
        if (active) setError(describeError(requestError, 'Could not load the segment form.'));
      } finally {
        if (active) setLoading(false);
      }
    })();

    return () => {
      active = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Esc closes the form.
  useEffect(() => {
    const onKey = (event) => {
      if (event.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  // Suggest the next free number for the two letters typed (BD -> BDSM520).
  const suggestCode = async () => {
    const prefix = form.segment_no.replace(/[^A-Za-z]/g, '').slice(0, 2).toUpperCase();
    if (prefix.length < 2) {
      setError('Type the two letters of the CSC first (for example BD), then press "Next free number".');
      return;
    }
    setError('');
    try {
      const { data } = await axiosClient.get(`${SEGMENTS_API}/next-code`, {
        params: { type: 'main', prefix },
      });
      setForm((current) => ({ ...current, segment_no: data.segment_no || current.segment_no }));
    } catch (requestError) {
      setError(describeError(requestError, 'Could not work out the next segment number.'));
    }
  };

  const submit = async (event) => {
    event.preventDefault();
    if (saving) return;

    setSaving(true);
    setError('');

    const shared = {
      length_km: numberOrNull(form.length_km),
      voltage_level: form.voltage_level,
      status: form.status,
      also_in_cscs: textOrNull(form.also_in_cscs),
      switch_nos: textOrNull(form.switch_nos),
      transformer_nos: textOrNull(form.transformer_nos),
      from_point: textOrNull(form.from_point),
      to_point: textOrNull(form.to_point),
      remarks: textOrNull(form.remarks),
    };
    if (String(form.circuit_no).trim() !== '') shared.circuit_no = Number(form.circuit_no);
    if (form.feeder_id) shared.feeder_id = form.feeder_id;

    try {
      if (isEdit) {
        // The route for changing a segment is PATCH (SegmentEditController@update).
        const { data } = await axiosClient.patch(`${SEGMENTS_API}/${encodeURIComponent(editingNo)}`, {
          ...shared,
          csc_id: form.csc_id,
        });
        onSaved({ segment_no: editingNo, message: data?.message || `Segment ${editingNo} updated.` });
      } else {
        // A new segment is saved to the `segments` table.
        const { data } = await axiosClient.post(`${SEGMENTS_API}/main`, {
          ...shared,
          segment_no: form.segment_no.trim().toUpperCase(),
          csc_id: form.csc_id,
        });
        onSaved({ segment_no: data.segment_no, message: data?.message || 'Segment saved.' });
      }
    } catch (requestError) {
      setError(describeError(requestError, isEdit ? 'Could not update the segment.' : 'Could not save the segment.'));
      setSaving(false);
    }
  };

  const cscLocked = editingSub; // an existing sub-segment always uses the CSC of its main
  const title = isEdit ? `Edit segment ${editingNo}` : 'Add segment';

  return (
    <div className="sgm-overlay" role="dialog" aria-modal="true" aria-label={title} onClick={onClose}>
      <form className="sgm-modal" onSubmit={submit} onClick={(event) => event.stopPropagation()}>
        <div className="sgm-head">
          <h2>{title}</h2>
          <button type="button" className="sgm-close" onClick={onClose} aria-label="Close">&times;</button>
        </div>

        {loading ? (
          <p className="segments-empty">Loading...</p>
        ) : (
          <>
            {isEdit && (
              <p className="sgm-hint">
                {editingSub ? `Sub-segment of ${form.parent_segment_no || 'its main segment'}` : 'Segment'}.
                The segment number cannot be changed; to use another number add a new segment and delete this one.
              </p>
            )}

            <div className="sgm-grid">
              <label>
                <span>Segment number</span>
                {isEdit ? (
                  <input type="text" value={form.segment_no} readOnly />
                ) : (
                  <div className="sgm-inline">
                    <input
                      type="text"
                      value={form.segment_no}
                      onChange={(event) => setForm((current) => ({ ...current, segment_no: event.target.value.toUpperCase() }))}
                      placeholder="BDSM520"
                      maxLength={12}
                      required
                    />
                    <button type="button" className="sgm-btn" onClick={suggestCode}>Next free number</button>
                  </div>
                )}
              </label>

              <label>
                <span>CSC</span>
                <select value={form.csc_id} onChange={setField('csc_id')} disabled={cscLocked} required>
                  <option value="">Select CSC</option>
                  {options.cscs.map((csc) => (
                    <option key={csc.csc_id} value={csc.csc_id}>{csc.csc_id} · {csc.csc_name}</option>
                  ))}
                </select>
              </label>

              <label>
                <span>Feeder</span>
                <select value={form.feeder_id} onChange={setField('feeder_id')} required={!editingSub}>
                  <option value="">Select feeder</option>
                  {options.feeders.map((feeder) => (
                    <option key={feeder.feeder_id} value={feeder.feeder_id}>
                      {feeder.feeder_id}{feeder.feeder_name && feeder.feeder_name !== feeder.feeder_id ? ` · ${feeder.feeder_name}` : ''}
                    </option>
                  ))}
                </select>
              </label>

              <label>
                <span>Length (km)</span>
                <input type="number" step="any" min="0" value={form.length_km} onChange={setField('length_km')} />
              </label>

              <label>
                <span>Voltage</span>
                <select value={form.voltage_level} onChange={setField('voltage_level')}>
                  {VOLTAGES.map((voltage) => <option key={voltage} value={voltage}>{voltage}</option>)}
                </select>
              </label>

              <label>
                <span>Status</span>
                <select value={form.status} onChange={setField('status')}>
                  {STATUSES.map((status) => <option key={status} value={status}>{status}</option>)}
                </select>
              </label>

              <label>
                <span>Circuit no.</span>
                <input type="number" min="1" max="20" value={form.circuit_no} onChange={setField('circuit_no')} />
              </label>

              <label>
                <span>Also in other CSCs</span>
                <input type="text" value={form.also_in_cscs} onChange={setField('also_in_cscs')} placeholder="e.g. UBP, UMW" maxLength={60} />
              </label>

              <label>
                <span>From point</span>
                <input type="text" value={form.from_point} onChange={setField('from_point')} maxLength={150} />
              </label>

              <label>
                <span>To point</span>
                <input type="text" value={form.to_point} onChange={setField('to_point')} maxLength={150} />
              </label>

              <label className="sgm-wide">
                <span>Switch numbers</span>
                <textarea rows={2} value={form.switch_nos} onChange={setField('switch_nos')} placeholder="39BBD001, 39BBD002" />
              </label>

              <label className="sgm-wide">
                <span>Transformer numbers</span>
                <textarea rows={2} value={form.transformer_nos} onChange={setField('transformer_nos')} placeholder="UMB-001, UMB-002" />
              </label>

              <label className="sgm-wide">
                <span>Remarks</span>
                <textarea rows={2} value={form.remarks} onChange={setField('remarks')} maxLength={500} />
              </label>
            </div>
          </>
        )}

        {error && <div className="segments-message is-error" role="alert">{error}</div>}

        <div className="sgm-foot">
          <button type="button" className="sgm-btn" onClick={onClose} disabled={saving}>Cancel</button>
          <button type="submit" className="dash-btn-primary" disabled={loading || saving}>
            {saving ? 'Saving...' : isEdit ? 'Save changes' : 'Add segment'}
          </button>
        </div>
      </form>
    </div>
  );
}

/* ============================== PAGE =============================== */

const SegmentsPage = () => {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const user = useCurrentUser();
  const mayWrite = canWriteNetwork(user);
  const fileInput = useRef(null);
  const autoOpened = useRef('');

  const [images, setImages] = useState([]);
  const [segments, setSegments] = useState([]);
  const [mapPoints, setMapPoints] = useState([]);
  const [query, setQuery] = useState(searchParams.get('code') || '');
  const [selectedImage, setSelectedImage] = useState(null);
  const [selectedSegment, setSelectedSegment] = useState(null);
  const [pendingFiles, setPendingFiles] = useState([]);
  const [loadingImages, setLoadingImages] = useState(true);
  const [searching, setSearching] = useState(false);
  const [uploading, setUploading] = useState(false);
  const [deletingId, setDeletingId] = useState(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [marking, setMarking] = useState(false);
  const [savingPoint, setSavingPoint] = useState(false);
  const [pointsLoaded, setPointsLoaded] = useState(false);
  const [locating, setLocating] = useState(false);
  const [formMode, setFormMode] = useState(null); // 'add' | 'edit' | null
  const [deletingSegment, setDeletingSegment] = useState(false);
  const [refreshKey, setRefreshKey] = useState(0);
  const [searchedFor, setSearchedFor] = useState('');

  // "Search switches": the switch chosen there and the segments that list it.
  const [switchQuery, setSwitchQuery] = useState('');
  const [switchResults, setSwitchResults] = useState([]);
  const [searchingSwitches, setSearchingSwitches] = useState(false);
  const [pickedSwitch, setPickedSwitch] = useState(null); // lookup response, or { pending }
  const switchLookup = useRef(0);

  const selectedNo = selectedSegment ? segmentKey(selectedSegment) : null;
  // Edit / Delete only act on a segment once the search for what is typed has finished,
  // so a half-typed code can never edit or delete the segment selected a moment ago.
  const canAct = Boolean(selectedSegment) && !searching && query.trim() === searchedFor;

  const loadImages = useCallback(async (clearError = true) => {
    setLoadingImages(true);
    if (clearError) setError('');
    try {
      const { data } = await axiosClient.get('/network/map-images');
      setImages(Array.isArray(data) ? data : []);
    } catch (requestError) {
      setError(describeError(requestError, 'Could not load map images.'));
    } finally {
      setLoadingImages(false);
    }
  }, []);

  useEffect(() => {
    loadImages();
  }, [loadImages]);

  useEffect(() => {
    let active = true;
    const timer = window.setTimeout(async () => {
      const search = query.trim();
      if (!search) {
        setSegments([]);
        setSelectedSegment(null);
        setSearching(false);
        setSearchedFor('');
        return;
      }

      setSearching(true);
      try {
        const { data } = await axiosClient.get('/network/segments', {
          params: { search, limit: 100 },
        });
        if (!active) return;
        const rows = Array.isArray(data) ? data : [];
        setSegments(rows);
        setSelectedSegment(
          rows.find((row) => String(segmentKey(row) || '').toLowerCase() === search.toLowerCase()) || null
        );
      } catch (requestError) {
        if (active) setError(describeError(requestError, 'Could not search the segment register.'));
      } finally {
        if (active) {
          setSearching(false);
          setSearchedFor(search);
        }
      }
    }, 300);

    return () => {
      active = false;
      window.clearTimeout(timer);
    };
  }, [query, refreshKey]);

  // Switches only, same wait and loading state as the segment search.
  useEffect(() => {
    let active = true;
    const timer = window.setTimeout(async () => {
      const search = switchQuery.trim();
      if (search.length < 2) {
        setSwitchResults([]);
        setSearchingSwitches(false);
        return;
      }

      setSearchingSwitches(true);
      try {
        const { data } = await axiosClient.get('/network/line-patrol/search', {
          params: { q: search, kind: 'switchgear' },
        });
        if (active) setSwitchResults(Array.isArray(data.results) ? data.results : []);
      } catch (requestError) {
        if (active) setError(describeError(requestError, 'Could not search the switch register.'));
      } finally {
        if (active) setSearchingSwitches(false);
      }
    }, 300);

    return () => {
      active = false;
      window.clearTimeout(timer);
    };
  }, [switchQuery]);

  // Load the saved map positions of the selected segment.
  useEffect(() => {
    const segmentNo = selectedSegment ? segmentKey(selectedSegment) : null;
    setPointsLoaded(false);
    if (!segmentNo) {
      autoOpened.current = '';
      setMapPoints([]);
      return undefined;
    }

    let active = true;
    (async () => {
      try {
        const { data } = await axiosClient.get(MAP_POINTS_ENDPOINT, {
          params: { segment_no: segmentNo },
        });
        if (active) setMapPoints(Array.isArray(data) ? data : []);
      } catch (requestError) {
        // No route yet, or no points: the rest of the page keeps working.
        if (active) setMapPoints([]);
      } finally {
        if (active) setPointsLoaded(true);
      }
    })();

    return () => {
      active = false;
    };
  }, [selectedSegment]);

  const pointsOnImage = (image) =>
    mapPoints.filter((point) => String(point.map_image_id) === String(image.id));

  // 5.238824185000000 -> 5.2388
  const formatKm = (value) => {
    const number = Number(value);
    return Number.isFinite(number) ? String(parseFloat(number.toFixed(4))) : value;
  };

  // Leave "mark position" mode whenever the preview is closed or another sheet is opened.
  useEffect(() => {
    setMarking(false);
  }, [selectedImage]);

  const normName = (text) => String(text || '').replace(/[^A-Za-z0-9]/g, '').toUpperCase();

  // Finds a sheet only when it is linked to the segment by a saved marker,
  // its filename, or the segment number printed in the PDF. Never open an
  // unrelated first sheet as a success-shaped fallback.
  const locateSheet = async () => {
    const saved = images.find((image) => pointsOnImage(image).length > 0);
    if (saved) return saved;

    const pdfs = images.filter((image) => image.mime_type === 'application/pdf');
    const cscName = normName(selectedSegment?.csc_name);
    const cscIdentifiers = [
      selectedSegment?.csc_name,
      selectedSegment?.csc_code,
      selectedSegment?.csc_id,
    ]
      .map(normName)
      .filter((value) => value.length >= 4)
      .concat(MAP_NAME_ALIASES[cscName] || []);
    const cscImages = images.filter((image) =>
      cscIdentifiers.some((identifier) => normName(image.name).includes(identifier))
    );
    const cscImageIds = new Set(cscImages.map((image) => String(image.id)));
    const cscPdfs = cscImages.filter((image) => image.mime_type === 'application/pdf');
    const ordered = [
      ...cscPdfs,
      ...pdfs.filter((image) => !cscImageIds.has(String(image.id))),
    ];

    for (let i = 0; i < ordered.length; i += 1) {
      setNotice(`Looking for ${selectedNo} in the map sheets (${i + 1} of ${ordered.length})...`);
      try {
        // eslint-disable-next-line no-await-in-loop
        if (await findSegmentInPdf(ordered[i], selectedNo)) return ordered[i];
      } catch (scanError) {
        // A sheet that cannot be searched should not be treated as a match.
      }
    }
    // A sheet named for the segment's CSC is a useful last resort when its
    // PDF is a scan and therefore contains no searchable text. Do not fall
    // back to a broad area or feeder name: those can point to a different
    // CSC (for example, PSSM to the Badulla/BDSM sheet).
    return cscImages[0] || null;
  };

  const showOnMap = async () => {
    setLocating(true);
    const sheet = await locateSheet();
    setLocating(false);
    if (sheet) {
      setNotice('');
      setSelectedImage(sheet);
    } else {
      setNotice(`No map sheet could be matched to ${selectedNo}. Choose a map from the row below.`);
    }
  };

  /* A segment a chosen switch is on: selected the way typing its number in
     "Find a segment" selects it, which opens its map with the run
     highlighted. Already selected: open the map again. */
  const openSwitchSegment = (segment) => {
    const code = switchSegmentCode(segment);
    setError('');
    setNotice('');
    if (isSegment(segment, selectedNo)) {
      showOnMap();
    } else if (query.trim() === code) {
      // Same text already searched: no new search will run, so pick the row.
      setSelectedSegment(segments.find((row) => segmentKey(row) === code) || segment);
    } else {
      setQuery(code);
    }
  };

  const pickSwitch = async (result) => {
    const ticket = switchLookup.current + 1;
    switchLookup.current = ticket;
    setPickedSwitch({ pending: result });
    try {
      const { data } = await axiosClient.get(
        `/network/line-patrol/lookup/switchgear/${encodeURIComponent(result.id)}`
      );
      if (switchLookup.current !== ticket) return;
      setPickedSwitch(data);
      // Open the map at once on the first; the others are traced beside it.
      if ((data.segments || []).length > 0) openSwitchSegment(data.segments[0]);
    } catch (requestError) {
      if (switchLookup.current !== ticket) return;
      setPickedSwitch(null);
      setError(describeError(requestError, `Could not open switch ${result.code}.`));
    }
  };

  // While the selected segment is one the chosen switch is on, the map
  // shows only the switch, as a dot where its code is printed and where it
  // was placed before. The segment only chose which sheet opened.
  const switchSegments = pickedSwitch?.segments || [];
  const focusSegment = pickedSwitch?.item
    ? switchSegments.find((segment) => isSegment(segment, selectedNo))
    : null;
  const focusSwitch = focusSegment ? pickedSwitch : null;
  const switchPoints = focusSwitch
    ? (focusSwitch.positions || [])
        .filter((position) => isSegment(focusSegment, position.segment_key))
        .map((position) => ({
          ...position,
          asset_source: 'switchgear',
          asset_source_id: focusSwitch.item.switchgear_id,
          asset_code: focusSwitch.label,
        }))
    : [];

  // Typing a segment number opens the right map straight away (once per segment).
  useEffect(() => {
    if (!selectedNo || !pointsLoaded || !images.length) return undefined;
    if (autoOpened.current === selectedNo) return undefined;
    autoOpened.current = selectedNo;

    let active = true;
    (async () => {
      setLocating(true);
      const sheet = await locateSheet();
      if (!active) return;
      setLocating(false);
      if (sheet) {
        setNotice('');
        setSelectedImage(sheet);
      } else {
        setNotice(`No map sheet could be matched to ${selectedNo}. Choose a map from the row below.`);
      }
    })();

    return () => {
      active = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selectedNo, pointsLoaded, images]);

  const savePoint = async ({ page_no = 1, x_pct, y_pct }) => {
    if (!selectedNo || !selectedImage || savingPoint) return;

    setSavingPoint(true);
    setError('');
    setNotice('');
    try {
      const { data } = await axiosClient.post(MAP_POINTS_ENDPOINT, {
        segment_no: selectedNo,
        map_image_id: selectedImage.id,
        page_no,
        x_pct: Number(Number(x_pct).toFixed(4)),
        y_pct: Number(Number(y_pct).toFixed(4)),
      });
      setMapPoints((current) => [...current, data]);
      setNotice(`Position of ${selectedNo} saved.`);
      setMarking(false);
    } catch (requestError) {
      setError(describeError(requestError, 'Could not save the map position.'));
    } finally {
      setSavingPoint(false);
    }
  };

  // Click on a JPG / PNG / WebP sheet while marking.
  const placePoint = (event) => {
    if (!marking) return;
    const picture = event.currentTarget.querySelector('img');
    if (!picture) return;
    const rect = picture.getBoundingClientRect();
    const clamp = (value) => Math.min(100, Math.max(0, value));
    savePoint({
      page_no: 1,
      x_pct: clamp(((event.clientX - rect.left) / rect.width) * 100),
      y_pct: clamp(((event.clientY - rect.top) / rect.height) * 100),
    });
  };

  const removePoint = async (point) => {
    if (!window.confirm(`Remove this marker for ${point.segment_no || selectedNo}?`)) return;
    setError('');
    try {
      await axiosClient.delete(`${MAP_POINTS_ENDPOINT}/${point.point_id}`);
      setMapPoints((current) => current.filter((item) => item.point_id !== point.point_id));
      setNotice('Marker removed.');
    } catch (requestError) {
      setError(describeError(requestError, 'Could not remove the marker.'));
    }
  };

  const onFilesSelected = (event) => {
    setPendingFiles(Array.from(event.target.files || []));
    setError('');
    setNotice('');
  };

  const uploadImages = async () => {
    if (!pendingFiles.length) return;

    const remaining = MAX_MAP_IMAGES - images.length;
    if (pendingFiles.length > remaining) {
      setError(`You can add ${remaining} more map image${remaining === 1 ? '' : 's'}.`);
      return;
    }

    setUploading(true);
    setError('');
    setNotice('');

    let uploadedCount = 0;
    try {
      for (const file of pendingFiles) {
        const body = new FormData();
        body.append('images[0]', file);
        await axiosClient.post('/network/map-images', body);
        uploadedCount += 1;
      }

      setPendingFiles([]);
      if (fileInput.current) fileInput.current.value = '';
      setNotice(`Map image${uploadedCount === 1 ? '' : 's'} uploaded.`);
    } catch (requestError) {
      setError(describeError(requestError, 'Could not upload the selected map images.'));
      setPendingFiles((current) => current.slice(uploadedCount));
    } finally {
      if (uploadedCount > 0) await loadImages(false);
      setUploading(false);
    }
  };

  const deleteImage = async (image) => {
    if (!window.confirm(`Delete "${image.name}"? This cannot be undone.`)) return;

    setDeletingId(image.id);
    setError('');
    setNotice('');
    try {
      await axiosClient.delete(`/network/map-images/${image.id}`);
      setImages((current) => current.filter((item) => item.id !== image.id));
      setSelectedImage((current) => (current?.id === image.id ? null : current));
      // segment_map_points rows on this sheet are removed by the database (ON DELETE CASCADE).
      setMapPoints((current) => current.filter((point) => String(point.map_image_id) !== String(image.id)));
      setNotice('Map image deleted.');
    } catch (requestError) {
      setError(describeError(requestError, 'Could not delete the map image.'));
    } finally {
      setDeletingId(null);
    }
  };

  /* ---------------- add / edit / delete segment ---------------- */

  const openAdd = () => {
    setError('');
    setNotice('');
    setFormMode('add');
  };

  const openEdit = () => {
    if (!canAct) return;
    setError('');
    setNotice('');
    setFormMode('edit');
  };

  // After a save: show the segment in the list (typing its number selects it) and refresh.
  const onSegmentSaved = ({ segment_no: savedNo, message }) => {
    setFormMode(null);
    setError('');
    setNotice(message);
    setQuery(savedNo);
    setRefreshKey((current) => current + 1);
  };

  const deleteSegment = async () => {
    if (!canAct || deletingSegment) return;

    const code = selectedNo;
    if (!window.confirm(`Delete segment ${code}? This cannot be undone.`)) return;

    setDeletingSegment(true);
    setError('');
    setNotice('');

    try {
      let response;
      try {
        response = await axiosClient.delete(`${SEGMENTS_API}/${encodeURIComponent(code)}`);
      } catch (requestError) {
        // A segment that still has sub-segments needs a second, explicit confirmation.
        if (requestError.response?.status === 422 && requestError.response.data?.needs_confirmation) {
          const count = requestError.response.data.sub_count;
          const again = window.confirm(
            `${code} has ${count} sub-segment${count === 1 ? '' : 's'}. ` +
            'Delete it together with its sub-segment(s) and their map markers? This cannot be undone.'
          );
          if (!again) return;
          response = await axiosClient.delete(`${SEGMENTS_API}/${encodeURIComponent(code)}`, {
            params: { with_subs: 1 },
          });
        } else {
          throw requestError;
        }
      }

      setSelectedSegment(null);
      setSelectedImage(null);
      setMapPoints([]);
      setNotice(response?.data?.message || `Segment ${code} deleted.`);
      setRefreshKey((current) => current + 1);
    } catch (requestError) {
      setError(describeError(requestError, 'Could not delete the segment.'));
    } finally {
      setDeletingSegment(false);
    }
  };

  const sheetsWithPoints = new Set(mapPoints.map((point) => String(point.map_image_id))).size;

  return (
    <main className="dashboard-page segments-page">
      <style>{`
        .sgm-actions{display:flex;flex-wrap:wrap;gap:.5rem;flex:1 1 100%;grid-column:1 / -1;align-items:center}
        .sgm-actions .sgm-note{font-size:.85rem;opacity:.7}
        .sgm-btn{border:1px solid #cbd5e1;background:#fff;color:#0f172a;border-radius:8px;padding:.5rem .9rem;font-size:.9rem;font-weight:600;cursor:pointer}
        .sgm-btn:hover:not(:disabled){background:#f1f5f9}
        .sgm-btn:disabled,.sgm-danger:disabled{opacity:.45;cursor:not-allowed}
        .sgm-danger{border:1px solid #e11d48;background:#fff;color:#e11d48;border-radius:8px;padding:.5rem .9rem;font-size:.9rem;font-weight:600;cursor:pointer}
        .sgm-danger:hover:not(:disabled){background:#e11d48;color:#fff}
        .sgm-overlay{position:fixed;inset:0;background:rgba(15,23,42,.55);display:flex;align-items:flex-start;justify-content:center;padding:2rem 1rem;overflow:auto;z-index:1000}
        .sgm-modal{background:#fff;color:#0f172a;border-radius:14px;width:100%;max-width:720px;padding:1.25rem 1.5rem;box-shadow:0 20px 50px rgba(0,0,0,.3)}
        .sgm-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:.75rem}
        .sgm-head h2{margin:0;font-size:1.2rem}
        .sgm-close{border:0;background:transparent;font-size:1.6rem;line-height:1;cursor:pointer;color:#475569}
        .sgm-hint{font-size:.85rem;color:#64748b;margin:0 0 .75rem}
        .sgm-grid{display:grid;grid-template-columns:1fr 1fr;gap:.75rem 1rem}
        .sgm-grid label{display:flex;flex-direction:column;gap:.25rem;font-size:.85rem;font-weight:600;position:relative}
        .sgm-grid .sgm-wide{grid-column:1 / -1}
        .sgm-grid input,.sgm-grid select,.sgm-grid textarea{border:1px solid #cbd5e1;border-radius:8px;padding:.5rem .6rem;font:inherit;font-weight:400;width:100%;box-sizing:border-box}
        .sgm-grid input[readonly],.sgm-grid select:disabled{background:#f1f5f9;color:#475569}
        .sgm-inline{display:flex;gap:.5rem}
        .sgm-inline input{flex:1}
        .sgm-foot{display:flex;justify-content:flex-end;gap:.6rem;margin-top:1rem}
        @media (max-width:560px){.sgm-grid{grid-template-columns:1fr}}
      `}</style>

      <header className="dashboard-header">
        <div className="dashboard-identity">
          <button
            type="button"
            className="dashboard-back"
            onClick={() => navigate('/dashboard')}
          >
            &larr; Dashboard
          </button>
          <img src={edlMark} alt="" className="dashboard-logo" />
          <div>
            <h1>Segments</h1>
            <p>Segment map library</p>
          </div>
        </div>
      </header>

      <section className="segments-toolbar dashboard-card">
        <div>
          <h2>Find a segment</h2>
          <p>Search by segment number (for example BDSM010) to locate the record.</p>
        </div>
        <div className="segments-search-panel">
          <label className="segments-search">
            <span className="visually-hidden">Search segment number</span>
            <input
              type="search"
              value={query}
              onChange={(event) => {
                // Typing a segment here leaves the switch search's choice behind.
                setPickedSwitch(null);
                setQuery(event.target.value);
              }}
              placeholder="Enter segment number..."
              maxLength={120}
            />
          </label>
          {query.trim() && (
            <section className="dashboard-card segments-results">
              <div className="segments-section-heading">
                <div>
                  <h2>Matching segments</h2>
                  <p>{searching ? 'Searching...' : `${segments.length} result${segments.length === 1 ? '' : 's'}`}</p>
                </div>
              </div>
              {searching ? (
                <p className="segments-empty">Searching the segment register...</p>
              ) : segments.length ? (
                <div className="segments-result-list">
                  {segments.map((segment) => {
                    const key = segmentKey(segment);
                    return (
                      <button
                        key={key}
                        type="button"
                        className={`segments-result${selectedNo === key ? ' is-selected' : ''}`}
                        onClick={() => setSelectedSegment(segment)}
                      >
                        <strong>{key}</strong>
                        <span>
                          {segment.csc_name || segment.csc_id} · {feederLabel(segment)} · {formatKm(segment.length_km)} km
                          {isSub(segment) && segment.parent_segment_no ? ` · sub of ${segment.parent_segment_no}` : ''}
                          {segment.also_in_cscs ? ` · also in ${segment.also_in_cscs}` : ''}
                          {Number(segment.needs_review) === 1 ? ' · feeder to be confirmed' : ''}
                        </span>
                      </button>
                    );
                  })}
                </div>
              ) : (
                <p className="segments-empty">No segment found for “{query.trim()}”.</p>
              )}
              {selectedSegment && (
                <p className="segments-mapping-note">
                  Selected {selectedNo}.{' '}
                  {mapPoints.length
                    ? `It is marked on ${sheetsWithPoints} map sheet${sheetsWithPoints === 1 ? '' : 's'}.`
                    : mayWrite
                      ? 'No map position saved yet. The map looks for it in the PDF text; if it is not found, use "Mark position".'
                      : 'No map position has been saved for this segment yet.'}
                  {images.length > 0 && (
                    <>
                      {' '}
                      <button type="button" className="dash-btn-primary" onClick={showOnMap} disabled={locating}>
                        {locating ? 'Looking for the map...' : 'Show on map'}
                      </button>
                    </>
                  )}
                  {Number(selectedSegment.needs_review) === 1 && selectedSegment.review_note
                    ? ` ${selectedSegment.review_note}.`
                    : ''}
                </p>
              )}
            </section>
          )}
        </div>

        <div>
          <h2>Search switches</h2>
          <p>Search by switch code, name or nearest substation (for example 36BDD031) to open the segment it is on.</p>
        </div>
        <div className="segments-search-panel">
          <label className="segments-search">
            <span className="visually-hidden">Search switches</span>
            <input
              type="search"
              value={switchQuery}
              onChange={(event) => setSwitchQuery(event.target.value)}
              placeholder="Enter switch code, name or substation..."
              maxLength={60}
            />
          </label>
          {switchQuery.trim().length >= 2 && (
            <section className="dashboard-card segments-results">
              <div className="segments-section-heading">
                <div>
                  <h2>Matching switches</h2>
                  <p>
                    {searchingSwitches
                      ? 'Searching...'
                      : `${switchResults.length} result${switchResults.length === 1 ? '' : 's'}`}
                  </p>
                </div>
              </div>
              {searchingSwitches ? (
                <p className="segments-empty">Searching the switch register...</p>
              ) : switchResults.length ? (
                <div className="segments-result-list">
                  {switchResults.map((result) => {
                    const picked =
                      String(pickedSwitch?.item?.switchgear_id ?? pickedSwitch?.pending?.id) === String(result.id);
                    return (
                      <button
                        key={result.id}
                        type="button"
                        className={`segments-result${picked ? ' is-selected' : ''}`}
                        onClick={() => pickSwitch(result)}
                      >
                        <strong>{result.code}</strong>
                        <span>
                          {[result.title, result.csc_name, result.subtitle && `near ${result.subtitle}`]
                            .filter(Boolean)
                            .join(' · ')}
                        </span>
                      </button>
                    );
                  })}
                </div>
              ) : (
                <p className="segments-empty">No switch found for “{switchQuery.trim()}”.</p>
              )}
              {pickedSwitch && (
                <div className="segments-mapping-note">
                  {!pickedSwitch.item ? (
                    `Looking up ${pickedSwitch.pending.code}...`
                  ) : switchSegments.length === 0 ? (
                    `Switch ${pickedSwitch.label} is not listed on any segment (no segment's switch numbers name it), so there is no map to open for it.`
                  ) : (
                    <>
                      {switchSegments.length === 1
                        ? `Switch ${pickedSwitch.label} is on ${switchSegmentCode(switchSegments[0])}. It is marked with a dot on the map.`
                        : `Switch ${pickedSwitch.label} is on ${switchSegments.length} segments (${switchSegments.map(switchSegmentCode).join(', ')}). It is marked with a dot on the map. Choose a segment to select it for editing.`}
                      <div className="segments-result-list">
                        {switchSegments.map((segment) => {
                          const key = switchSegmentCode(segment);
                          return (
                            <button
                              key={key}
                              type="button"
                              className={`segments-result${isSegment(segment, selectedNo) ? ' is-selected' : ''}`}
                              onClick={() => openSwitchSegment(segment)}
                              disabled={locating}
                            >
                              <strong>{key}</strong>
                              <span>
                                {segment.csc_name || segment.csc_id} · {feederLabel(segment)} · {formatKm(segment.length_km)} km
                              </span>
                            </button>
                          );
                        })}
                      </div>
                    </>
                  )}
                </div>
              )}
            </section>
          )}
        </div>

        {mayWrite && (
          <div className="sgm-actions">
            <button type="button" className="dash-btn-primary" onClick={openAdd}>
              + Add segment
            </button>
            <button
              type="button"
              className="sgm-btn"
              onClick={openEdit}
              disabled={!canAct}
              title={canAct ? `Edit ${selectedNo}` : 'Search for a segment and select it first'}
            >
              Edit segment
            </button>
            <button
              type="button"
              className="sgm-danger"
              onClick={deleteSegment}
              disabled={!canAct || deletingSegment}
              title={canAct ? `Delete ${selectedNo}` : 'Search for a segment and select it first'}
            >
              {deletingSegment ? 'Deleting...' : 'Delete segment'}
            </button>
            <span className="sgm-note">
              {canAct
                ? `Selected: ${selectedNo}${isSub(selectedSegment) ? ` (sub of ${selectedSegment.parent_segment_no})` : ''}`
                : 'Select a segment to edit or delete it.'}
            </span>
          </div>
        )}
      </section>

      {(error || notice) && (
        <div
          className={error ? 'segments-message is-error' : 'segments-message'}
          role={error ? 'alert' : 'status'}
        >
          {error || notice}
        </div>
      )}

      <section className="dashboard-card segments-gallery-card">
        <div className="segments-section-heading">
          <div>
            <h2>Map images</h2>
            <p>{images.length} of {MAX_MAP_IMAGES} map images</p>
          </div>
          {mayWrite && images.length < MAX_MAP_IMAGES && (
            <button
              type="button"
              className="dash-btn-primary"
              onClick={() => fileInput.current?.click()}
            >
              + Add images
            </button>
          )}
        </div>

        {mayWrite && (
          <div className="segments-upload-box">
            <input
              ref={fileInput}
              type="file"
              accept="image/jpeg,image/png,image/webp,application/pdf,.pdf"
              multiple
              onChange={onFilesSelected}
              hidden
            />
            <p>Upload JPG, PNG, WebP, or PDF map sheets. Each file can be up to 5 MB.</p>
            {pendingFiles.length > 0 && (
              <div className="segments-pending">
                <span>{pendingFiles.map((file) => file.name).join(', ')}</span>
                <button
                  type="button"
                  className="dash-btn-primary"
                  onClick={uploadImages}
                  disabled={uploading}
                >
                  {uploading ? 'Uploading...' : `Upload ${pendingFiles.length} image${pendingFiles.length === 1 ? '' : 's'}`}
                </button>
              </div>
            )}
          </div>
        )}

        {loadingImages ? (
          <p className="segments-empty">Loading map images...</p>
        ) : images.length ? (
          <div className="segments-image-grid">
            {images.map((image) => {
              const marked = pointsOnImage(image).length;
              return (
                <article className="segments-image-card" key={image.id}>
                  <button
                    type="button"
                    className="segments-image-preview"
                    onClick={() => setSelectedImage(image)}
                    aria-label={`Preview ${image.name}`}
                  >
                    {image.mime_type === 'application/pdf' ? (
                      <span className="segments-pdf-preview" aria-hidden="true">PDF</span>
                    ) : (
                      <img src={image.url} alt={image.name} loading="lazy" />
                    )}
                  </button>
                  <div className="segments-image-meta">
                    <span title={image.name}>{image.name}</span>
                    {mayWrite && (
                      <button
                        type="button"
                        className="segments-delete-button"
                        onClick={() => deleteImage(image)}
                        disabled={deletingId === image.id}
                      >
                        {deletingId === image.id ? 'Deleting...' : 'Delete'}
                      </button>
                    )}
                  </div>
                  {marked > 0 && (
                    <span style={{ color: '#e11d48', fontSize: '0.8rem', fontWeight: 600 }}>
                      {selectedNo} marked here
                    </span>
                  )}
                </article>
              );
            })}
          </div>
        ) : (
          <div className="segments-empty segments-empty-box">
            <h3>No map images yet</h3>
            <p>Use “Add images” to upload the map sheets for your segments.</p>
          </div>
        )}
      </section>

      {selectedImage && (
        <div
          className="segments-lightbox"
          role="dialog"
          aria-modal="true"
          aria-label={selectedImage.name}
          onClick={() => setSelectedImage(null)}
        >
          <button
            type="button"
            className="segments-lightbox-close"
            onClick={() => setSelectedImage(null)}
            aria-label="Close image preview"
          >
            &times;
          </button>
          {selectedImage.mime_type === 'application/pdf' ? (
            <div onClick={(event) => event.stopPropagation()}>
              <PdfMapViewer
                image={selectedImage}
                segmentNo={selectedNo}
                switchOnly={Boolean(focusSwitch)}
                savedPoints={pointsOnImage(selectedImage)}
                assetPoints={switchPoints}
                selectedAssetKey={switchPoints.length ? `switchgear:${focusSwitch.item.switchgear_id}` : ''}
                highlightLabel={focusSwitch?.label || ''}
                marking={marking}
                canEdit={mayWrite}
                onPlace={savePoint}
                onRemove={removePoint}
              />
            </div>
          ) : (
            <div
              style={{
                position: 'relative',
                display: 'inline-block',
                lineHeight: 0,
                maxWidth: '100%',
                cursor: marking ? 'crosshair' : 'default',
              }}
              onClick={(event) => {
                event.stopPropagation();
                placePoint(event);
              }}
            >
              <style>{'@keyframes segPulse{0%{box-shadow:0 0 0 2px #fff,0 0 0 0 rgba(225,29,72,.7)}100%{box-shadow:0 0 0 2px #fff,0 0 0 18px rgba(225,29,72,0)}}'}</style>
              <img src={selectedImage.url} alt={selectedImage.name} />
              {pointsOnImage(selectedImage).map((point) => (
                <span
                  key={point.point_id ?? `${point.x_pct}-${point.y_pct}`}
                  title={marking && mayWrite ? 'Click to remove this marker' : point.label || point.segment_no || selectedNo}
                  onClick={(event) => {
                    if (marking && mayWrite) {
                      event.stopPropagation();
                      removePoint(point);
                    }
                  }}
                  style={{
                    position: 'absolute',
                    left: `${Number(point.x_pct)}%`,
                    top: `${Number(point.y_pct)}%`,
                    width: 22,
                    height: 22,
                    transform: 'translate(-50%, -50%)',
                    borderRadius: '50%',
                    border: '3px solid #e11d48',
                    background: 'rgba(225, 29, 72, 0.3)',
                    animation: 'segPulse 1.4s ease-out infinite',
                  }}
                />
              ))}
            </div>
          )}
          <p onClick={(event) => event.stopPropagation()}>
            {selectedImage.name}
            {pointsOnImage(selectedImage).length > 0 ? ` · ${selectedNo} marked` : ''}
            {mayWrite && selectedNo && (
              <>
                {' '}
                <button
                  type="button"
                  className="dash-btn-primary"
                  onClick={() => setMarking((current) => !current)}
                  disabled={savingPoint}
                >
                  {marking ? `Click the map to place ${selectedNo} (cancel)` : `Mark position of ${selectedNo}`}
                </button>
              </>
            )}
          </p>
        </div>
      )}

      {formMode && (
        <SegmentFormModal
          mode={formMode}
          segment={selectedSegment}
          onClose={() => setFormMode(null)}
          onSaved={onSegmentSaved}
        />
      )}
    </main>
  );
};

export default SegmentsPage;