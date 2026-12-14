import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import axiosClient from '../../api/axiosClient';
import { canWriteNetwork, useCurrentUser } from '../../components/Components/session';
import PdfMapViewer, { findSegmentInPdf } from '../Segments/pdfmapviwer';
import FindOnMap from './FindOnMap';
import './LinePetrol.css';

const CONDITIONS = ['NEW', 'GOOD', 'FAIR', 'POOR', 'FAULTY', 'UNKNOWN'];

const segmentKey = (segment) =>
  String(segment?.segment_no || segment?.segment_register_id || segment?.segment_code || segment?.segment_id || '');

const assetKey = (asset) => `${asset.source}:${asset.source_id}`;

/* Place names are spelt differently in the register and on the map
   sheets (Passara / PASARA, Rideemaliyadda / RIDEMALIYADA,
   Mahiyanganaya / MAHIYANGANA), so compare them upper-case, letters
   only, with doubled letters collapsed. */
const placeKey = (text) =>
  String(text || '').toUpperCase().replace(/[^A-Z]/g, '').replace(/(.)\1+/g, '$1');

/* The CSC a sheet covers, from its file name:
   "BADULLA AREA - HALIELA CSC-SM.pdf" -> HALIELA. Matching the whole
   name instead would also hit the AREA, so every sheet in Badulla area
   would look like the Badulla CSC sheet. */
const sheetCsc = (name) => {
  const match = /-\s*([^-]+?)\s*CSC/i.exec(String(name || ''));
  return placeKey(match ? match[1] : name);
};

// One letter typed differently (Kandaketiya / KANDAKATIYA).
const oneLetterApart = (a, b) =>
  a.length === b.length && a.length >= 6 && [...a].filter((ch, i) => ch !== b[i]).length === 1;

const isSheetFor = (map, cscName) => {
  const want = placeKey(cscName);
  const have = sheetCsc(map.name);
  return (
    Boolean(want && have) &&
    (want === have || want.startsWith(have) || have.startsWith(want) || oneLetterApart(want, have))
  );
};

const describeError = (error, fallback) =>
  error.response?.data?.message ||
  error.response?.data?.errors?.file?.[0] ||
  (error.response ? `${fallback} (server returned ${error.response.status})` : `${fallback} Check that the API is running.`);

function LinePetrol() {
  const navigate = useNavigate();
  const user = useCurrentUser();
  const canManagePositions = canWriteNetwork(user);
  const [feeders, setFeeders] = useState([]);
  const [areas, setAreas] = useState([]);
  const [cscs, setCscs] = useState([]);
  const [cscId, setCscId] = useState('');
  // With a CSC chosen: feeder_id -> how many of its segments are in that CSC.
  const [cscFeeders, setCscFeeders] = useState(null);
  const [segments, setSegments] = useState([]);
  const [maps, setMaps] = useState([]);
  const [segmentMapPoints, setSegmentMapPoints] = useState([]);
  const [assets, setAssets] = useState([]);
  const [patrols, setPatrols] = useState([]);
  const [feederId, setFeederId] = useState('');
  const [segmentId, setSegmentId] = useState('');
  const [selectedMap, setSelectedMap] = useState(null);
  const [selectedAsset, setSelectedAsset] = useState(null);
  const [patrolDate, setPatrolDate] = useState(new Date().toISOString().slice(0, 10));
  const [condition, setCondition] = useState('UNKNOWN');
  const [remarks, setRemarks] = useState('');
  const [markingAsset, setMarkingAsset] = useState(false);
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [status, setStatus] = useState('');
  // A transformer or switch chosen in "Find on the map", pulsed on the sheet.
  const [focusLabel, setFocusLabel] = useState('');
  // A segment chosen there, waiting for its feeder's segments to load.
  const pendingSegment = useRef(null);
  const scrollToMap = useRef(false);

  const selectedSegment = segments.find((item) => segmentKey(item) === segmentId) || null;
  const pdfMaps = useMemo(
    () => maps.filter((map) => map.mime_type === 'application/pdf'),
    [maps]
  );
  const assetPoints = useMemo(
    () =>
      assets
        .filter((asset) => asset.map_position)
        .map((asset) => ({
          ...asset.map_position,
          asset_source: asset.source,
          asset_source_id: asset.source_id,
          asset_code: asset.asset_code,
        })),
    [assets]
  );
  const selectedPosition =
    selectedAsset?.map_position &&
    String(selectedAsset.map_position.map_image_id) === String(selectedMap?.id)
      ? selectedAsset.map_position
      : null;

  useEffect(() => {
    let active = true;
    Promise.all([
      axiosClient.get('/network/form-options'),
      axiosClient.get('/network/map-images'),
    ])
      .then(([optionsResponse, mapsResponse]) => {
        if (!active) return;
        setFeeders(Array.isArray(optionsResponse.data.feeders) ? optionsResponse.data.feeders : []);
        setAreas(Array.isArray(optionsResponse.data.areas) ? optionsResponse.data.areas : []);
        setCscs(Array.isArray(optionsResponse.data.cscs) ? optionsResponse.data.cscs : []);
        setMaps(Array.isArray(mapsResponse.data) ? mapsResponse.data : []);
      })
      .catch((requestError) => {
        if (active) setError(describeError(requestError, 'Could not load feeders and map PDFs.'));
      });

    return () => {
      active = false;
    };
  }, []);

  /* A feeder runs through several CSCs (Badulla F3 through six), and each
     map sheet covers one CSC. Choosing the CSC first keeps the feeder and
     segment lists, and the map, to that one place. */
  useEffect(() => {
    if (!cscId) {
      setCscFeeders(null);
      return undefined;
    }
    let active = true;
    axiosClient
      .get('/network/segments', { params: { csc_id: cscId, limit: 2000 } })
      .then(({ data }) => {
        if (!active) return;
        const counts = new Map();
        (Array.isArray(data) ? data : [])
          .filter((row) => row.status !== 'RETIRED' && row.feeder_id)
          .forEach((row) => counts.set(String(row.feeder_id), (counts.get(String(row.feeder_id)) || 0) + 1));
        setCscFeeders(counts);
        // A feeder chosen before the CSC may not run through it.
        setFeederId((current) => (current && !counts.has(String(current)) && !pendingSegment.current ? '' : current));
      })
      .catch((requestError) => {
        if (active) setError(describeError(requestError, 'Could not load the feeders for this CSC.'));
      });
    return () => {
      active = false;
    };
  }, [cscId]);

  useEffect(() => {
    if (!feederId) {
      setSegments([]);
      setSegmentId('');
      return undefined;
    }

    let active = true;
    setSegmentId('');
    setSelectedMap(null);
    setSegmentMapPoints([]);
    setSelectedAsset(null);
    setAssets([]);
    setPatrols([]);
    setError('');
    axiosClient
      .get('/network/segments', { params: { feeder_id: feederId, csc_id: cscId || undefined, limit: 2000 } })
      .then(({ data }) => {
        if (!active) return;
        const rows = Array.isArray(data) ? data.filter((row) => row.status !== 'RETIRED') : [];
        setSegments(rows);
        const pending = pendingSegment.current;
        if (pending && pending.feederId === feederId) {
          pendingSegment.current = null;
          if (rows.some((row) => segmentKey(row) === pending.segmentNo)) {
            setSegmentId(pending.segmentNo);
          } else {
            setError(`${pending.segmentNo} is not in this feeder’s segment list.`);
          }
        }
      })
      .catch((requestError) => {
        if (active) setError(describeError(requestError, 'Could not load segments for this feeder.'));
      });

    return () => {
      active = false;
    };
  }, [feederId, cscId]);

  const loadSegmentAssets = useCallback(
    async () => {
      if (!segmentId) return;
      const { data } = await axiosClient.get(
        `/network/line-patrol/segments/${encodeURIComponent(segmentId)}/assets`
      );
      setAssets(Array.isArray(data) ? data : []);
      setSelectedAsset((current) => {
        if (!current) return null;
        return data.find((asset) => assetKey(asset) === assetKey(current)) || null;
      });
    },
    [segmentId]
  );

  useEffect(() => {
    if (!segmentId) {
      setAssets([]);
      setPatrols([]);
      setSelectedMap(null);
      setSelectedAsset(null);
      return undefined;
    }

    let active = true;
    const segment = segments.find((item) => segmentKey(item) === segmentId);
    const segmentLabel =
      segment?.segment_no || segment?.segment_code || segment?.segment_register_id || segmentId;
    // The segment's own CSC sheet first, then the rest.
    const orderedMaps = [
      ...pdfMaps.filter((map) => isSheetFor(map, segment?.csc_name)),
      ...pdfMaps.filter((map) => !isSheetFor(map, segment?.csc_name)),
    ];

    setSelectedMap(null);
    setSelectedAsset(null);
    setAssets([]);
    setPatrols([]);
    setMarkingAsset(false);
    setError('');
    setNotice('');
    setStatus('Loading assets for this segment…');
    setLoading(true);

    Promise.all([
      axiosClient.get(`/network/line-patrol/segments/${encodeURIComponent(segmentId)}/assets`),
      axiosClient.get('/network/segment-map-points', {
        params: { segment_no: segmentId },
      }),
      (async () => {
        for (const map of orderedMaps) {
          if (!active) return null;
          setStatus(`Looking for ${segmentLabel} in ${map.name}…`);
          try {
            // eslint-disable-next-line no-await-in-loop
            if (await findSegmentInPdf(map, segmentLabel)) return map;
          } catch (scanError) {
            console.warn(`Could not scan map ${map.name}:`, scanError);
          }
        }
        return orderedMaps[0] || null;
      })(),
    ])
      .then(async ([assetResponse, pointResponse, scannedMap]) => {
        if (!active) return;
        setAssets(Array.isArray(assetResponse.data) ? assetResponse.data : []);
        const savedPoints = Array.isArray(pointResponse.data) ? pointResponse.data : [];
        setSegmentMapPoints(savedPoints);
        const pointMapId = savedPoints[0]?.map_image_id;
        const savedMap = pointMapId
          ? orderedMaps.find((map) => String(map.id) === String(pointMapId)) ||
            maps.find((map) => String(map.id) === String(pointMapId))
          : null;
        const map = savedMap || scannedMap;
        setSelectedMap(map || null);
        setStatus('');
        if (!map) {
          setNotice('No PDF map is uploaded yet. Upload one from the Segments page.');
        } else if (savedMap) {
          setNotice(`Opened the map already linked to ${segmentLabel}.`);
        } else {
          setNotice(`Loaded the map and assets for ${segmentLabel}.`);
        }
      })
      .catch((requestError) => {
        if (active) setError(describeError(requestError, 'Could not load this segment’s assets.'));
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [segmentId, segments, pdfMaps, maps]);

  useEffect(() => {
    if (!selectedAsset || !segmentId) {
      setPatrols([]);
      return undefined;
    }

    let active = true;
    axiosClient
      .get(`/network/line-patrol/segments/${encodeURIComponent(segmentId)}/patrols`, {
        params: { source: selectedAsset.source, source_id: selectedAsset.source_id },
      })
      .then(({ data }) => {
        if (active) setPatrols(Array.isArray(data) ? data : []);
      })
      .catch((requestError) => {
        if (active) setError(describeError(requestError, 'Could not load this asset’s patrol history.'));
      });

    return () => {
      active = false;
    };
  }, [segmentId, selectedAsset]);

  const saveAssetPosition = async ({ page_no, x_pct, y_pct }) => {
    if (!selectedAsset || !selectedMap || !segmentId || saving) return;
    setSaving(true);
    setError('');
    setNotice('');
    try {
      await axiosClient.put(
        `/network/line-patrol/segments/${encodeURIComponent(segmentId)}/positions`,
        {
          source: selectedAsset.source,
          source_id: selectedAsset.source_id,
          map_image_id: selectedMap.id,
          page_no,
          x_pct: Number(Number(x_pct).toFixed(4)),
          y_pct: Number(Number(y_pct).toFixed(4)),
        }
      );
      await loadSegmentAssets();
      setMarkingAsset(false);
      setNotice(`Saved the diagram position for ${selectedAsset.asset_code || selectedAsset.source_id}.`);
    } catch (requestError) {
      setError(describeError(requestError, 'Could not save this asset’s map position.'));
    } finally {
      setSaving(false);
    }
  };

  const removeAssetPosition = async () => {
    if (!selectedAsset || !segmentId || saving) return;
    setSaving(true);
    setError('');
    setNotice('');
    try {
      await axiosClient.delete(
        `/network/line-patrol/segments/${encodeURIComponent(segmentId)}/positions/${encodeURIComponent(selectedAsset.source)}/${encodeURIComponent(selectedAsset.source_id)}`
      );
      await loadSegmentAssets();
      setNotice('Asset diagram marker removed.');
    } catch (requestError) {
      setError(describeError(requestError, 'Could not remove this asset’s map position.'));
    } finally {
      setSaving(false);
    }
  };

  const recordPatrol = async (event) => {
    event.preventDefault();
    if (!selectedAsset || !segmentId || saving) return;
    setSaving(true);
    setError('');
    setNotice('');
    try {
      await axiosClient.post(
        `/network/line-patrol/segments/${encodeURIComponent(segmentId)}/patrols`,
        {
          source: selectedAsset.source,
          source_id: selectedAsset.source_id,
          condition_status: condition,
          patrol_date: patrolDate,
          remarks,
        }
      );
      setRemarks('');
      const { data } = await axiosClient.get(
        `/network/line-patrol/segments/${encodeURIComponent(segmentId)}/patrols`,
        { params: { source: selectedAsset.source, source_id: selectedAsset.source_id } }
      );
      setPatrols(Array.isArray(data) ? data : []);
      setNotice('Patrol recorded.');
    } catch (requestError) {
      setError(describeError(requestError, 'Could not record the patrol.'));
    } finally {
      setSaving(false);
    }
  };

  const selectAsset = (asset) => {
    if (!asset) return;
    const fullAsset =
      assets.find(
        (row) =>
          row.source === asset.asset_source &&
          String(row.source_id) === String(asset.asset_source_id)
      ) || asset;
    setSelectedAsset(fullAsset);
    setMarkingAsset(false);
  };

  /* From "Find on the map": select the feeder, then the segment once the
     feeder's segments have loaded. */
  const showSegment = ({ feederId: targetFeeder, cscId: targetCsc, segmentNo, label }) => {
    setFocusLabel(label || '');
    setSelectedAsset(null);
    scrollToMap.current = true;
    const sameCsc = !targetCsc || String(targetCsc) === String(cscId);
    if (
      sameCsc &&
      String(targetFeeder) === String(feederId) &&
      segments.some((row) => segmentKey(row) === segmentNo)
    ) {
      setSegmentId(segmentNo);
    } else {
      pendingSegment.current = { feederId: String(targetFeeder), segmentNo };
      if (targetCsc) setCscId(String(targetCsc));
      setFeederId(String(targetFeeder));
    }
  };

  const openFeeder = (targetFeeder) => {
    setFocusLabel('');
    pendingSegment.current = null;
    setCscId('');
    setFeederId(String(targetFeeder));
  };

  const cscById = (id) => cscs.find((c) => String(c.csc_id) === String(id));
  const areaById = (id) => areas.find((a) => String(a.area_id) === String(id));
  const cscLabel = (id, name) => {
    const csc = cscById(id);
    const area = csc && areaById(csc.area_id);
    const cscName = csc?.csc_name || name;
    if (!cscName) return 'CSC not recorded';
    return `${cscName} CSC${csc?.csc_code ? ` (${csc.csc_code})` : ''}${area ? ` · ${area.area_name} area` : ''}`;
  };

  const feederChoices = cscFeeders
    ? feeders.filter((feeder) => cscFeeders.has(String(feeder.feeder_id)))
    : feeders;

  useEffect(() => {
    if (!segmentId || !scrollToMap.current) return;
    scrollToMap.current = false;
    window.requestAnimationFrame(() =>
      document.querySelector('.line-patrol-workspace')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
    );
  }, [segmentId]);

  const displayedMaps = maps.filter((map) => map.mime_type === 'application/pdf');
  const currentSegmentName =
    selectedSegment?.segment_no || selectedSegment?.segment_code || segmentId;

  return (
    <main className="line-petrol-page">
      <header className="line-petrol-header">
        <div>
          <button type="button" className="back-button" onClick={() => navigate('/dashboard')}>
            &larr; Dashboard
          </button>
          <h1>Line Patrolling</h1>
          <p>Find a transformer, switch, feeder or segment, or choose a CSC, feeder and segment, then inspect it on the saved single-line PDF.</p>
        </div>
      </header>

      {(error || notice) && (
        <div className={`line-patrol-message${error ? ' is-error' : ''}`} role={error ? 'alert' : 'status'}>
          <span>{error || notice}</span>
          {error && (
            <button type="button" onClick={() => setError('')} aria-label="Dismiss error">
              &times;
            </button>
          )}
        </div>
      )}

      <FindOnMap onShowSegment={showSegment} onOpenFeeder={openFeeder} />

      <section className="patrol-card line-patrol-steps">
        <label className="form-group">
          <span>1. Select CSC</span>
          <select
            value={cscId}
            onChange={(event) => {
              setFocusLabel('');
              pendingSegment.current = null;
              setCscId(event.target.value);
            }}
          >
            <option value="">All CSCs</option>
            {areas.map((area) => (
              <optgroup key={area.area_id} label={`${area.area_name} area`}>
                {cscs
                  .filter((csc) => String(csc.area_id) === String(area.area_id))
                  .map((csc) => (
                    <option key={csc.csc_id} value={csc.csc_id}>
                      {csc.csc_name} ({csc.csc_code})
                    </option>
                  ))}
              </optgroup>
            ))}
          </select>
        </label>
        <label className="form-group">
          <span>2. Select feeder</span>
          <select
            value={feederId}
            onChange={(event) => {
              setFocusLabel('');
              setFeederId(event.target.value);
            }}
            disabled={Boolean(cscId) && !cscFeeders}
          >
            <option value="">
              {cscId && cscFeeders && !feederChoices.length ? 'No feeders in this CSC' : 'Choose feeder'}
            </option>
            {feederChoices.map((feeder) => (
              <option key={feeder.feeder_id} value={feeder.feeder_id}>
                {feeder.feeder_name || feeder.feeder_code}
                {cscFeeders ? ` · ${cscFeeders.get(String(feeder.feeder_id))} segments here` : ''}
              </option>
            ))}
          </select>
        </label>
        <label className="form-group">
          <span>3. Select segment</span>
          <select
            value={segmentId}
            onChange={(event) => {
              setFocusLabel('');
              setSegmentId(event.target.value);
            }}
            disabled={!feederId || !segments.length}
          >
            <option value="">{feederId ? 'Choose segment' : 'Select feeder first'}</option>
            {segments.map((segment) => (
              <option key={segmentKey(segment)} value={segmentKey(segment)}>
                {segment.segment_code || segment.segment_no || segmentKey(segment)}
                {segment.length_km ? ` · ${Number(segment.length_km).toFixed(2)} km` : ''}
                {/* Without a CSC chosen, one feeder's list mixes several CSCs. */}
                {!cscId && segment.csc_name ? ` · ${segment.csc_name}` : ''}
              </option>
            ))}
          </select>
        </label>
        {selectedSegment && (
          <dl className="line-patrol-segment-summary">
            <div><dt>CSC</dt><dd>{cscLabel(selectedSegment.csc_id, selectedSegment.csc_name)}</dd></div>
            <div><dt>Feeder</dt><dd>{selectedSegment.feeder_name || selectedSegment.feeder_code || '—'}</dd></div>
            <div>
              <dt>Line</dt>
              <dd>
                {[selectedSegment.voltage_level, selectedSegment.length_km ? `${Number(selectedSegment.length_km).toFixed(2)} km` : null]
                  .filter(Boolean)
                  .join(' · ') || '—'}
              </dd>
            </div>
            {selectedSegment.csc_count > 1 && (
              <div>
                <dt>Also in</dt>
                <dd>{(selectedSegment.other_cscs || []).map((c) => c.csc_name).join(', ')}</dd>
              </div>
            )}
          </dl>
        )}
      </section>

      {!segmentId ? (
        <section className="map-info-card line-patrol-empty">
          <div className="map-icon" aria-hidden="true">1 → 2 → 3</div>
          <h2>Select a CSC, feeder and segment</h2>
          <p>The matching PDF, available assets, diagram positions and patrol history will load here.</p>
        </section>
      ) : (
        <section className={`line-patrol-workspace${selectedAsset ? '' : ' is-map-only'}`}>
          <div className="line-patrol-main">
            <section className="map-info-card line-patrol-map-card">
              <div className="line-patrol-map-header">
                <div>
                  <h2>4. Segment PDF map</h2>
                  <p>{selectedMap?.name || status || 'Select an uploaded PDF map sheet.'}</p>
                </div>
                <label>
                  Map sheet
                  <select
                    value={selectedMap?.id || ''}
                    onChange={(event) =>
                      setSelectedMap(displayedMaps.find((map) => String(map.id) === event.target.value) || null)
                    }
                  >
                    <option value="">Choose a PDF map</option>
                    {displayedMaps.map((map) => (
                      <option key={map.id} value={map.id}>{map.name}</option>
                    ))}
                  </select>
                </label>
              </div>

              {status && <p className="line-patrol-status" role="status">{status}</p>}
              {loading && <p className="line-patrol-status">Loading segment assets…</p>}
              {!loading && !displayedMaps.length && (
                <div className="line-patrol-empty-inner">
                  <h3>No PDF maps are stored in Laravel</h3>
                  <p>Upload the single-line PDF on the Segments page first, then return to patrol this line.</p>
                  <button type="button" className="open-map-button" onClick={() => navigate('/segments')}>
                    Open Segments &amp; upload map
                  </button>
                </div>
              )}
              {!loading && displayedMaps.length > 0 && !selectedMap && (
                <div className="line-patrol-empty-inner">
                  <h3>No segment map match was found</h3>
                  <p>Choose the correct existing PDF from the map sheet list above.</p>
                </div>
              )}
              {selectedMap && (
                <>
                  {selectedAsset && canManagePositions && (
                    <div className="line-patrol-marker-controls">
                      <span>
                        {selectedPosition
                          ? `Position saved for ${selectedAsset.asset_code || selectedAsset.source_id}.`
                          : `Select the asset’s position on the diagram for ${selectedAsset.asset_code || selectedAsset.source_id}.`}
                      </span>
                      <button
                        type="button"
                        className="open-map-button"
                        onClick={() => setMarkingAsset((value) => !value)}
                        disabled={saving}
                      >
                        {markingAsset ? 'Cancel marking' : selectedPosition ? 'Move marker' : 'Mark position'}
                      </button>
                      {selectedPosition && (
                        <button type="button" className="line-patrol-secondary-button" onClick={removeAssetPosition} disabled={saving}>
                          Remove marker
                        </button>
                      )}
                    </div>
                  )}
                  {markingAsset && (
                    <p className="line-patrol-mark-hint">
                      Click the exact location for {selectedAsset?.asset_code || selectedAsset?.source_id} on the PDF.
                    </p>
                  )}
                  <PdfMapViewer
                    maxWidth="100%"
                    image={selectedMap}
                    segmentNo={currentSegmentName}
                    savedPoints={segmentMapPoints.filter(
                      (point) => String(point.map_image_id) === String(selectedMap.id)
                    )}
                    assetPoints={assetPoints}
                    selectedAssetKey={selectedAsset ? assetKey(selectedAsset) : ''}
                    highlightLabel={selectedAsset?.asset_code || focusLabel}
                    markingAsset={markingAsset}
                    canEdit={canManagePositions}
                    onAssetPlace={saveAssetPosition}
                    onAssetSelect={selectAsset}
                  />
                </>
              )}
            </section>
          </div>

          {/* Shown when an asset marked on the map is clicked. */}
          {selectedAsset && (
          <aside className="line-patrol-sidebar">
            {selectedAsset && (
              <>
                <section className="patrol-card line-patrol-details-card">
                  <h2>Asset details</h2>
                  <p className="line-patrol-asset-code">{selectedAsset.asset_code || selectedAsset.source_id}</p>
                  <dl>
                    <div><dt>Type</dt><dd>{selectedAsset.type_name || '—'}</dd></div>
                    <div><dt>Category</dt><dd>{selectedAsset.category_name || '—'}</dd></div>
                    <div><dt>Quantity</dt><dd>{selectedAsset.quantity} {selectedAsset.unit_of_measure}</dd></div>
                    <div><dt>Condition</dt><dd>{selectedAsset.condition_status || 'UNKNOWN'}</dd></div>
                    <div><dt>Location</dt><dd>{selectedAsset.attached_ref || selectedAsset.csc_name || '—'}</dd></div>
                    {selectedAsset.capacity_kva && (
                      <div><dt>Capacity</dt><dd>{selectedAsset.capacity_kva} kVA</dd></div>
                    )}
                    {selectedAsset.remarks && (
                      <div className="line-patrol-detail-remarks"><dt>Notes</dt><dd>{selectedAsset.remarks}</dd></div>
                    )}
                  </dl>
                </section>

                <section className="patrol-card line-patrol-record-card">
                  <h2>Record patrol</h2>
                  <form onSubmit={recordPatrol}>
                    <label>
                      Patrol date
                      <input
                        type="date"
                        value={patrolDate}
                        max={new Date().toISOString().slice(0, 10)}
                        onChange={(event) => setPatrolDate(event.target.value)}
                        required
                      />
                    </label>
                    <label>
                      Observed condition
                      <select value={condition} onChange={(event) => setCondition(event.target.value)}>
                        {CONDITIONS.map((value) => <option key={value} value={value}>{value}</option>)}
                      </select>
                    </label>
                    <label>
                      Patrol notes
                      <textarea
                        rows={3}
                        maxLength={2000}
                        value={remarks}
                        onChange={(event) => setRemarks(event.target.value)}
                        placeholder="Add observations or work required"
                      />
                    </label>
                    <button
                      type="submit"
                      className="open-map-button"
                      disabled={saving || !selectedPosition}
                    >
                      {saving ? 'Saving…' : 'Save patrol record'}
                    </button>
                    {!selectedPosition && (
                      <small className="line-patrol-record-hint">
                        {canManagePositions
                          ? 'Mark this asset on the PDF before recording its patrol.'
                          : 'An engineer must mark this asset on the PDF before a patrol can be recorded.'}
                      </small>
                    )}
                  </form>
                  <div className="line-patrol-history">
                    <h3>Recent patrols</h3>
                    {patrols.map((patrol) => (
                      <article key={patrol.id}>
                        <div>
                          <strong>{patrol.condition_status}</strong>
                          <time>{patrol.patrol_date}</time>
                        </div>
                        <p>{patrol.remarks || 'No notes recorded.'}</p>
                        <small>{patrol.performed_by || 'Signed-in user'}</small>
                      </article>
                    ))}
                    {!patrols.length && <p className="line-patrol-empty-small">No patrol history for this asset.</p>}
                  </div>
                </section>
              </>
            )}
          </aside>
          )}
        </section>
      )}
    </main>
  );
}

export default LinePetrol;
