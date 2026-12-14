import React, { useEffect, useMemo, useRef, useState } from 'react';
import * as pdfjsLib from 'pdfjs-dist';
import axiosClient from '../../api/axiosClient';
import { labelColour, readStrokes, textCentre, traceSegment } from './segmentTrace';

// The PDF reader's background worker is served from the public folder, so it works with any
// React setup. One-time setup (frontend folder):
//   npm install pdfjs-dist@3.11.174
//   copy node_modules\pdfjs-dist\build\pdf.worker.min.js public\pdf.worker.min.js
pdfjsLib.GlobalWorkerOptions.workerSrc = `${process.env.PUBLIC_URL || ''}/pdf.worker.min.js`;

const normalise = (text) => String(text || '').replace(/\s+/g, '').toUpperCase();
const escapeRe = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

// `allowShort` is for highlighting a map that has already been selected.
// It must not be used to select a sheet: PSSM400 and BDSM400 both shorten
// to SM400, so it can otherwise identify the wrong CSC map.
// loose = true drops the "nothing before it" rule, for labels glued together from pieces.
function buildMatchers(segmentNo, loose = false, allowShort = true) {
  const full = normalise(segmentNo);
  if (!full) return [];
  const before = loose ? '' : '(?<![A-Z0-9])';
  const list = [new RegExp(`${before}${escapeRe(full)}(?!\\d)`)];
  const short = full.replace(/^[A-Z]{2}/, '');
  if (allowShort && short !== full && short.length >= 4) {
    list.push(new RegExp(`${before}${escapeRe(short)}(?!\\d)`));
  }
  return list;
}

const textHas = (matchers, text) => matchers.some((re) => re.test(text));

// A label glued from 2-3 neighbouring pieces (BD | SM | 410) must start
// with the whole label. Matching anywhere in the joined text found
// BDSM041 inside "WMSM060 WMSM041 WMSM050", through its short form SM041.
const gluedMatcher = (label) => new RegExp(`^${escapeRe(normalise(label))}(?!\\d)`);

// Gets the PDF bytes through the API (same login and CORS as every other call).
// If the API route is not there yet, falls back to opening the file address directly.
let lastApiProblem = '';

async function loadSource(image) {
  try {
    lastApiProblem = '';
    const { data } = await axiosClient.get(`/network/map-images/${image.id}/file`, {
      responseType: 'arraybuffer',
    });
    return { data: new Uint8Array(data) };
  } catch (apiError) {
    lastApiProblem = apiError?.response?.status
      ? `API route answered ${apiError.response.status}`
      : `API route failed: ${apiError?.message || 'no answer'}`;
    return { url: image.url, disableRange: true, disableStream: true };
  }
}

// Text of every page of a sheet, kept in memory so each sheet is only read once.
const pageTextCache = new Map();

async function getPageTexts(image) {
  const key = String(image.id);
  if (pageTextCache.has(key)) return pageTextCache.get(key);

  const task = pdfjsLib.getDocument(await loadSource(image));
  try {
    const doc = await task.promise;
    const pages = [];
    for (let n = 1; n <= doc.numPages; n += 1) {
      const page = await doc.getPage(n);
      const content = await page.getTextContent();
      const keys = content.items.map((item) => normalise(item.str));
      pages.push({ sep: keys.join('|'), flat: keys.join('') });
    }
    pageTextCache.set(key, pages);
    return pages;
  } finally {
    task.destroy();
  }
}

/** true when the segment number is written in the text of this PDF sheet */
export async function findSegmentInPdf(image, segmentNo) {
  // Full identifiers only. A short map label such as SM400 is ambiguous
  // across CSCs and cannot prove that this is the right sheet.
  const strict = buildMatchers(segmentNo, false, false);
  const loose = buildMatchers(segmentNo, true, false);
  const pages = await getPageTexts(image);
  return pages.some((page) => textHas(strict, page.sep) || textHas(loose, page.flat));
}

const markerStyle = (x, y, color) => ({
  position: 'absolute',
  left: `${x}%`,
  top: `${y}%`,
  width: 26,
  height: 26,
  transform: 'translate(-50%, -50%)',
  borderRadius: '50%',
  border: `3px solid ${color}`,
  background: 'rgba(107, 0, 44, 0.18)',
  animation: 'segPulse 1.4s ease-out infinite',
});

// A searched switch: a small solid dot, pulsing so it can be found.
const dotStyle = (x, y) => ({
  ...markerStyle(x, y, '#fff'),
  width: 12,
  height: 12,
  borderWidth: 2,
  background: '#e11d48',
});

function findTextPositions(textIndex, label) {
  const matchers = buildMatchers(label);
  const glued = gluedMatcher(label);
  const matches = [];

  textIndex.forEach((items, index) => {
    items.forEach((item, itemIndex) => {
      if (textHas(matchers, item.key)) {
        matches.push({ page: index + 1, x: item.x, y: item.y });
        return;
      }

      for (let size = 2; size <= 3 && itemIndex + size <= items.length; size += 1) {
        const group = items.slice(itemIndex, itemIndex + size);
        const near =
          Math.abs(group[0].x - group[size - 1].x) < 8 &&
          Math.abs(group[0].y - group[size - 1].y) < 4;
        if (near && glued.test(group.map((part) => part.key).join(''))) {
          matches.push({
            page: index + 1,
            x: group.reduce((sum, part) => sum + part.x, 0) / size,
            y: group.reduce((sum, part) => sum + part.y, 0) / size,
          });
          break;
        }
      }
    });
  });

  return matches.filter((match, index) =>
    matches.findIndex((other) =>
      other.page === match.page &&
      Math.round(other.x) === Math.round(match.x) &&
      Math.round(other.y) === Math.round(match.y)
    ) === index
  );
}

/**
 * Shows a PDF map sheet, finds the segment number in the PDF's own text and highlights it,
 * and also shows the positions saved in segment_map_points.
 *
 * Props
 *   image       the map sheet ({ id, url }) - bytes come from /network/map-images/{id}/file
 *   segmentNo   e.g. "BBSM150"  (searched in the PDF text)
 *   savedPoints rows of segment_map_points for THIS pdf  ({ point_id, page_no, x_pct, y_pct })
 *   marking     true  -> a click on the page calls onPlace({ page_no, x_pct, y_pct })
 *   canEdit     user may add / remove markers
 *   onRemove    called with a saved point when it is clicked while marking
 *   switchOnly  a searched switch: show only highlightLabel, as a small
 *               dot, and zoom and scroll to it. segmentNo is then not
 *               highlighted or marked; it only chose which sheet opened.
 */
const PdfMapViewer = ({
  image,
  segmentNo,
  switchOnly = false,
  // 95vw suits the full-screen map on the Segments page; inside a card
  // (Line Patrol) pass '100%', or 95vw of the screen overflows the card.
  maxWidth = '95vw',
  savedPoints = [],
  assetPoints = [],
  selectedAssetKey = '',
  highlightLabel = '',
  marking,
  markingAsset,
  canEdit,
  onPlace,
  onRemove,
  onAssetPlace,
  onAssetSelect,
}) => {
  const canvasRef = useRef(null);
  const firstMarker = useRef(null);
  const jumpedFor = useRef('');

  const [pdf, setPdf] = useState(null);
  const [error, setError] = useState('');
  const [pageNo, setPageNo] = useState(1);
  const [zoom, setZoom] = useState(1);
  const [textIndex, setTextIndex] = useState(null); // per page: [{ key, x, y }]
  const [rendered, setRendered] = useState(0);
  const [traces, setTraces] = useState([]); // [{ page, outline, line, box }]

  // 1. open the document
  useEffect(() => {
    let cancelled = false;
    let task = null;
    setPdf(null);
    setError('');
    setTextIndex(null);
    setPageNo(1);
    jumpedFor.current = '';
    (async () => {
      const source = await loadSource(image);
      task = pdfjsLib.getDocument(source);
      const doc = await task.promise;
      if (!cancelled) setPdf(doc);
    })().catch((openError) => {
      if (!cancelled) {
        setError(`Could not open the PDF (${openError?.message || openError}). ${lastApiProblem}`);
      }
    });
    return () => {
      cancelled = true;
      if (task) task.destroy();
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [image?.id, image?.url]);

  // 2. read the text of every page once, with each word's position as % of the page
  useEffect(() => {
    if (!pdf) return undefined;
    let cancelled = false;
    (async () => {
      const pages = [];
      for (let n = 1; n <= pdf.numPages; n += 1) {
        const page = await pdf.getPage(n);
        const viewport = page.getViewport({ scale: 1 });
        const content = await page.getTextContent();
        const items = [];
        content.items.forEach((item) => {
          if (!item.str || !item.str.trim()) return;
          // Along the text's own direction: the sheets are drawn turned 90°.
          const [vx, vy] = viewport.convertToViewportPoint(...textCentre(item));
          items.push({ key: normalise(item.str), x: (vx / viewport.width) * 100, y: (vy / viewport.height) * 100 });
        });
        pages.push(items);
        if (cancelled) return;
      }
      if (!cancelled) setTextIndex(pages);
    })().catch(() => {
      if (!cancelled) setTextIndex([]);
    });
    return () => {
      cancelled = true;
    };
  }, [pdf]);

  // 3. where the segment number appears in the PDF text
  const matches = useMemo(() => {
    if (!textIndex || !segmentNo || switchOnly) return [];
    const found = [];
    const seen = new Set();
    const add = (page, x, y) => {
      const key = `${page}:${Math.round(x)}:${Math.round(y)}`;
      if (seen.has(key)) return;
      seen.add(key);
      found.push({ page, x, y });
    };

    const findLabel = (label) => {
      const strict = buildMatchers(label);
      const glued = gluedMatcher(label);
      textIndex.forEach((items, index) => {
        const page = index + 1;
        const hit = new Set();
        items.forEach((item, i) => {
          if (textHas(strict, item.key)) {
            hit.add(i);
            add(page, item.x, item.y);
          }
        });

        // A label split over 2-3 neighbouring pieces of text: BD | SM | 410
        for (let size = 2; size <= 3; size += 1) {
          for (let i = 0; i + size <= items.length; i += 1) {
            const group = items.slice(i, i + size);
            if (group.some((_, k) => hit.has(i + k))) continue; // eslint-disable-line no-continue
            const near =
              Math.abs(group[0].x - group[size - 1].x) < 8 && Math.abs(group[0].y - group[size - 1].y) < 4;
            if (near && glued.test(group.map((g) => g.key).join(''))) {
              group.forEach((_, k) => hit.add(i + k));
              add(
                page,
                group.reduce((sum, g) => sum + g.x, 0) / size,
                group.reduce((sum, g) => sum + g.y, 0) / size
              );
            }
          }
        }
      });
    };

    findLabel(segmentNo);
    return found;
  }, [textIndex, segmentNo, switchOnly]);

  // 3b. the whole run of the segment: the dashed outline beside each label
  //     found, and the line inside it. See segmentTrace.js.
  useEffect(() => {
    setTraces([]);
    if (!pdf || !matches.length) return undefined;
    let cancelled = false;
    (async () => {
      const found = [];
      const seen = new Set();
      for (const page of [...new Set(matches.map((m) => m.page))]) {
        // eslint-disable-next-line no-await-in-loop
        const strokes = await readStrokes(await pdf.getPage(page), pdfjsLib.OPS);
        if (cancelled) return;
        matches
          .filter((m) => m.page === page)
          .forEach((m) => {
            // From the outline in the label's own colour, not merely the nearest.
            const trace = traceSegment(strokes, m.x, m.y, labelColour(strokes, segmentNo, m.x, m.y));
            if (!trace) return;
            // Two pieces of one label lead to the same outline.
            const key = `${page}:${Math.round(trace.box.x1 * 10)}:${Math.round(trace.box.y1 * 10)}`;
            if (seen.has(key)) return;
            seen.add(key);
            found.push({ page, ...trace });
          });
      }
      if (!cancelled) setTraces(found);
    })().catch((traceError) => {
      // Only the highlight is lost; the label markers still show.
      console.warn('Could not trace the segment on the map:', traceError);
    });
    return () => {
      cancelled = true;
    };
  }, [pdf, matches, segmentNo]);

  const assetMatches = useMemo(
    () => (textIndex && highlightLabel ? findTextPositions(textIndex, highlightLabel) : []),
    [textIndex, highlightLabel]
  );

  // 4. jump to the right page once per segment
  useEffect(() => {
    if (!pdf || !textIndex) return;
    // A different switch picked on the same segment jumps to that switch.
    const key = `${image?.id}|${segmentNo}|${selectedAssetKey}${switchOnly ? `|${highlightLabel}` : ''}`;
    if (jumpedFor.current === key) return;
    jumpedFor.current = key;
    const selectedPoint = assetPoints.find((point) =>
      `${point.asset_source}:${point.asset_source_id}` === selectedAssetKey
    );
    const target =
      selectedPoint?.page_no ??
      assetMatches[0]?.page ??
      savedPoints[0]?.page_no ??
      matches[0]?.page;
    if (target) setPageNo(Math.min(Math.max(1, Number(target)), pdf.numPages));
    // Zoom in so the highlighted place is easy to see on a large map sheet.
    const found = switchOnly ? assetMatches.length || assetPoints.length : matches.length || savedPoints.length;
    if (found) setZoom((z) => (z < 1.75 ? 2 : z));
  }, [pdf, textIndex, image, segmentNo, savedPoints, matches, assetPoints, selectedAssetKey, assetMatches, switchOnly, highlightLabel]);

  // 5. draw the page
  useEffect(() => {
    if (!pdf) return undefined;
    let cancelled = false;
    let renderTask = null;
    (async () => {
      const page = await pdf.getPage(pageNo);
      const base = page.getViewport({ scale: 1 });
      const wanted = Math.min(window.innerWidth * 0.9, 1400) * zoom;
      const scale = Math.min(wanted / base.width, 4000 / base.width);
      const viewport = page.getViewport({ scale });
      const ratio = window.devicePixelRatio || 1;
      const canvas = canvasRef.current;
      if (!canvas || cancelled) return;
      canvas.width = Math.floor(viewport.width * ratio);
      canvas.height = Math.floor(viewport.height * ratio);
      canvas.style.width = `${viewport.width}px`;
      canvas.style.height = `${viewport.height}px`;
      renderTask = page.render({
        canvasContext: canvas.getContext('2d'),
        viewport,
        transform: ratio !== 1 ? [ratio, 0, 0, ratio, 0, 0] : null,
      });
      await renderTask.promise;
      if (!cancelled) setRendered((count) => count + 1);
    })().catch(() => {});
    return () => {
      cancelled = true;
      if (renderTask) renderTask.cancel();
    };
  }, [pdf, pageNo, zoom]);

  // 6. scroll the first marker into view
  useEffect(() => {
    if (firstMarker.current) {
      firstMarker.current.scrollIntoView({ block: 'center', inline: 'center', behavior: 'smooth' });
    }
  }, [rendered, pageNo, matches, savedPoints, assetMatches]);

  const handleClick = (event) => {
    if ((!marking && !markingAsset) || !canEdit || !canvasRef.current) return;
    const rect = canvasRef.current.getBoundingClientRect();
    const clamp = (value) => Math.min(100, Math.max(0, value));
    const point = {
      page_no: pageNo,
      x_pct: clamp(((event.clientX - rect.left) / rect.width) * 100),
      y_pct: clamp(((event.clientY - rect.top) / rect.height) * 100),
    };
    if (markingAsset && onAssetPlace) {
      onAssetPlace(point);
    } else if (marking && onPlace) {
      onPlace(point);
    }
  };

  const numPages = pdf ? pdf.numPages : 0;
  const textCount = textIndex ? textIndex.reduce((sum, items) => sum + items.length, 0) : 0;
  const hasText = textCount > 0;
  const pageMatches = matches.filter((match) => match.page === pageNo);
  const pagePoints = switchOnly ? [] : savedPoints.filter((point) => Number(point.page_no || 1) === pageNo);
  const pageAssetPoints = assetPoints.filter(
    (point) => Number(point.page_no || 1) === pageNo && Number(point.map_image_id) === Number(image.id)
  );
  const pageAssetMatches = assetMatches.filter((match) => match.page === pageNo);
  const pageTraces = traces.filter((trace) => trace.page === pageNo);
  let status = 'Opening the map...';
  if (error) status = error;
  else if (pdf && !textIndex) status = 'Looking for the segment on the map...';
  else if (textIndex && !hasText) status = 'This map has no searchable text (it is a picture). Use "Mark position" to place the segment.';
  else if (textIndex && switchOnly) {
    status = assetMatches.length || assetPoints.length
      ? `${highlightLabel} marked on the map.`
      : `${highlightLabel} was not found in the text of this map.`;
  }
  else if (textIndex && segmentNo && traces.length) status = `${segmentNo} highlighted on the map.`;
  else if (textIndex && segmentNo && matches.length) status = `${segmentNo} found on the map (${matches.length} place${matches.length === 1 ? '' : 's'}).`;
  else if (textIndex && segmentNo && !savedPoints.length) status = `${segmentNo} was not found in the ${textCount} pieces of text on this map. Use "Mark position" to place it.`;

  let markerIndex = 0;
  const refFor = () => {
    markerIndex += 1;
    return markerIndex === 1 ? firstMarker : undefined;
  };

  return (
    <div style={{ background: '#fff', borderRadius: 8, maxWidth }}>
      <style>{'@keyframes segPulse{0%{box-shadow:0 0 0 2px #fff,0 0 0 0 rgba(107,0,44,.65)}100%{box-shadow:0 0 0 2px #fff,0 0 0 18px rgba(107,0,44,0)}}'}</style>
      <div style={{ display: 'flex', gap: 8, alignItems: 'center', padding: 8, flexWrap: 'wrap', fontSize: '0.9rem' }}>
        <button type="button" onClick={() => setPageNo((n) => Math.max(1, n - 1))} disabled={pageNo <= 1}>&lsaquo; Prev</button>
        <span>Page {pageNo} / {numPages || '-'}</span>
        <button type="button" onClick={() => setPageNo((n) => Math.min(numPages, n + 1))} disabled={!numPages || pageNo >= numPages}>Next &rsaquo;</button>
        <button type="button" onClick={() => setZoom((z) => Math.max(0.5, z - 0.25))}>-</button>
        <span>{Math.round(zoom * 100)}%</span>
        <button type="button" onClick={() => setZoom((z) => Math.min(3, z + 0.25))}>+</button>
        <span style={{ color: '#6b7280' }}>{status}</span>
      </div>
      <div style={{ maxHeight: '78vh', overflow: 'auto' }}>
        <div
          style={{ position: 'relative', display: 'inline-block', lineHeight: 0, cursor: marking || markingAsset ? 'crosshair' : 'default' }}
          onClick={handleClick}
        >
          <canvas ref={canvasRef} />
          {pageTraces.length > 0 && (
            /* % coordinates stretched over the page; strokes keep their
               pixel width at any zoom. */
            <svg
              viewBox="0 0 100 100"
              preserveAspectRatio="none"
              style={{ position: 'absolute', inset: 0, width: '100%', height: '100%', pointerEvents: 'none' }}
              aria-hidden="true"
            >
              {pageTraces.map((trace) => (
                <g key={`t-${trace.box.x1}-${trace.box.y1}`}>
                  {trace.outline.map((e, i) => (
                    <line
                      // eslint-disable-next-line react/no-array-index-key
                      key={`o${i}`}
                      x1={e.x1} y1={e.y1} x2={e.x2} y2={e.y2}
                      stroke="#facc15"
                      strokeOpacity="0.85"
                      strokeWidth="5"
                      strokeLinecap="round"
                      vectorEffect="non-scaling-stroke"
                    />
                  ))}
                  {trace.line.map((e, i) => (
                    <line
                      // eslint-disable-next-line react/no-array-index-key
                      key={`l${i}`}
                      x1={e.x1} y1={e.y1} x2={e.x2} y2={e.y2}
                      stroke="#6b002c"
                      strokeOpacity="0.55"
                      strokeWidth="7"
                      strokeLinecap="round"
                      vectorEffect="non-scaling-stroke"
                    />
                  ))}
                </g>
              ))}
            </svg>
          )}
          {pageMatches.map((match) => (
            <span key={`m-${match.x}-${match.y}`} ref={refFor()} title={`${segmentNo} (found on the map)`} style={markerStyle(match.x, match.y, '#e11d48')} />
          ))}
          {pagePoints.map((point) => (
            <span
              key={`p-${point.point_id}`}
              ref={refFor()}
              title={marking && canEdit ? 'Click to remove this marker' : point.label || segmentNo}
              onClick={(event) => {
                if (marking && canEdit && onRemove) {
                  event.stopPropagation();
                  onRemove(point);
                }
              }}
              style={markerStyle(Number(point.x_pct), Number(point.y_pct), '#6b002c')}
            />
          ))}
          {pageAssetMatches.map((match, index) => (
            <span
              key={`asset-text-${match.x}-${match.y}`}
              ref={refFor()}
              title={`${highlightLabel} (found in the diagram)`}
              onClick={(event) => {
                event.stopPropagation();
                if (onAssetSelect) onAssetSelect();
              }}
              style={
                switchOnly
                  ? dotStyle(match.x, match.y)
                  : {
                      ...markerStyle(match.x, match.y, '#6b002c'),
                      background: 'rgba(254, 242, 0, 0.55)',
                      cursor: 'pointer',
                    }
              }
            />
          ))}
          {pageAssetPoints.map((point) => (
            <span
              key={`asset-point-${point.asset_source}-${point.asset_source_id}`}
              ref={refFor()}
              title={point.asset_code || `${point.asset_source_id} (saved asset position)`}
              onClick={(event) => {
                event.stopPropagation();
                if (onAssetSelect) onAssetSelect(point);
              }}
              style={
                switchOnly
                  ? dotStyle(Number(point.x_pct), Number(point.y_pct))
                  : {
                      ...markerStyle(Number(point.x_pct), Number(point.y_pct), '#6b002c'),
                      background: 'rgba(254, 242, 0, 0.72)',
                      cursor: 'pointer',
                    }
              }
            />
          ))}
        </div>
      </div>
    </div>
  );
};

export default PdfMapViewer;
