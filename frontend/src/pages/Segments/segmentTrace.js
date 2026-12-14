const DASH_MAX_LENGTH = 12;
const DASH_MAX_WIDTH = 3.5;
const LINE_MIN_WIDTH = 4;

const LINK_GAP = 2.6;

const CROSSING_GAP = 6.2;

// How far from its label an outline may start.
const LABEL_REACH = 40;

const LABEL_REACH_SAME_COLOUR = 60;

const TEXT_MATCH_REACH = 30;

// Some sheets draw the outline a shade off its label (label 255,127,0,
// outline 221,110,0). Within this RGB distance it is the same colour.
const COLOUR_TOLERANCE = 80;

const colourDistance = (a, b) => {
  const [r1, g1, b1] = String(a).split(',').map(Number);
  const [r2, g2, b2] = String(b).split(',').map(Number);
  return Math.hypot(r1 - r2, g1 - g2, b1 - b2);
};

// A runaway walk means two outlines touch; better no highlight than a
// wrong one covering half the sheet.
const MAX_OUTLINE_PIECES = 3000;

// Points along a line piece tested against the outline.
const LINE_SAMPLES = [0.1, 0.2, 0.3, 0.4, 0.5, 0.6, 0.7, 0.8, 0.9];

const multiply = (m, n) => [
  m[0] * n[0] + m[2] * n[1],
  m[1] * n[0] + m[3] * n[1],
  m[0] * n[2] + m[2] * n[3],
  m[1] * n[2] + m[3] * n[3],
  m[0] * n[4] + m[2] * n[5] + m[4],
  m[1] * n[4] + m[3] * n[5] + m[5],
];

const apply = (m, x, y) => [m[0] * x + m[2] * y + m[4], m[1] * x + m[3] * y + m[5]];

export function textCentre(item) {
  const [a, b, c, d, e, f] = item.transform;
  const along = Math.hypot(a, b) || 1;
  const up = Math.hypot(c, d) || 1;
  const w = (item.width || 0) / 2;
  const h = (item.height || 0) / 2;
  return [e + (a / along) * w + (c / up) * h, f + (b / along) * w + (d / up) * h];
}

export async function readStrokes(page, OPS) {
  const viewport = page.getViewport({ scale: 1 });
  const { fnArray, argsArray } = await page.getOperatorList();

  let ctm = [1, 0, 0, 1, 0, 0];
  let color = '0,0,0';
  let fill = '0,0,0';
  let lineWidth = 1;
  let layer = '';
  let pending = null;
  let textMatrix = [1, 0, 0, 1, 0, 0];
  const stack = [];
  const pieces = [];
  const texts = [];

  for (let i = 0; i < fnArray.length; i += 1) {
    const fn = fnArray[i];
    const args = argsArray[i];

    if (fn === OPS.save) stack.push([ctm, color, lineWidth, fill]);
    else if (fn === OPS.restore) [ctm, color, lineWidth, fill] = stack.pop() || [ctm, color, lineWidth, fill];
    else if (fn === OPS.transform) ctm = multiply(ctm, args);
    else if (fn === OPS.setStrokeRGBColor) color = Array.from(args).join(',');
    else if (fn === OPS.setFillRGBColor) fill = Array.from(args).join(',');
    else if (fn === OPS.beginText) textMatrix = [1, 0, 0, 1, 0, 0];
    else if (fn === OPS.setTextMatrix) textMatrix = Array.from(args);
    else if (fn === OPS.moveText) {
      const [tx, ty] = args;
      textMatrix = [...textMatrix.slice(0, 4), ...apply(textMatrix, tx, ty)];
    } else if (fn === OPS.showText || fn === OPS.showSpacedText) {
      // Glyphs carry their characters; spacing adjustments are numbers.
      const str = (args[0] || [])
        .filter((glyph) => glyph && typeof glyph === 'object')
        .map((glyph) => glyph.unicode || '')
        .join('')
        .replace(/\s+/g, '')
        .toUpperCase();
      if (str) {
        const [ux, uy] = apply(ctm, textMatrix[4], textMatrix[5]);
        const [x, y] = viewport.convertToViewportPoint(ux, uy);
        texts.push({ str, color: fill, x, y });
      }
    }
    else if (fn === OPS.setLineWidth) [lineWidth] = args;
    else if (fn === OPS.beginMarkedContentProps) layer = String(args?.[1]?.id ?? '');
    else if (fn === OPS.endMarkedContent) layer = '';
    else if (fn === OPS.constructPath) pending = args;
    else if (fn === OPS.endPath) pending = null;
    else if ((fn === OPS.stroke || fn === OPS.closeStroke) && pending) {
      const [ops, coords] = pending;
      let k = 0;
      let current = null;
      let start = null;
      const style = { color, width: lineWidth, layer };
      const add = (p, q) => {
        const [x1, y1] = viewport.convertToViewportPoint(p[0], p[1]);
        const [x2, y2] = viewport.convertToViewportPoint(q[0], q[1]);
        pieces.push({ x1, y1, x2, y2, ...style });
      };

      for (const op of ops) {
        if (op === OPS.moveTo) {
          current = apply(ctm, coords[k], coords[k + 1]);
          start = current;
          k += 2;
        } else if (op === OPS.lineTo) {
          const next = apply(ctm, coords[k], coords[k + 1]);
          if (current) add(current, next);
          current = next;
          k += 2;
        } else if (op === OPS.closePath) {
          if (current && start) add(current, start);
          current = start;
        } else if (op === OPS.curveTo) {
          current = apply(ctm, coords[k + 4], coords[k + 5]);
          k += 6;
        } else if (op === OPS.curveTo2 || op === OPS.curveTo3) {
          current = apply(ctm, coords[k + 2], coords[k + 3]);
          k += 4;
        } else if (op === OPS.rectangle) {
          k += 4; // symbol frames, never part of a segment
        }
      }
      pending = null;
    }
  }

  // Where each text is printed is its centre, not where its baseline
  // starts: a label to the left of its outline starts a whole word away
  // from it. The text layer knows each text's size, so take the centre
  // from the text item with the same characters at the same place.
  const content = await page.getTextContent();
  const byText = new Map();
  content.items.forEach((item) => {
    const str = String(item.str || '').replace(/\s+/g, '').toUpperCase();
    if (!str) return;
    const [ox, oy] = viewport.convertToViewportPoint(item.transform[4], item.transform[5]);
    const [cx, cy] = viewport.convertToViewportPoint(...textCentre(item));
    if (!byText.has(str)) byText.set(str, []);
    byText.get(str).push({ ox, oy, cx, cy });
  });
  texts.forEach((text) => {
    let best = null;
    let bestDistance = TEXT_MATCH_REACH;
    (byText.get(text.str) || []).forEach((item) => {
      const d = Math.hypot(item.ox - text.x, item.oy - text.y);
      if (d < bestDistance) {
        bestDistance = d;
        best = item;
      }
    });
    if (best) {
      text.x = best.cx;
      text.y = best.cy;
    }
  });

  return { width: viewport.width, height: viewport.height, pieces, texts };
}

/**
 * The colour the label at (xPct, yPct) is printed in, or null.
 *
 * The nearest piece of text that is the label, or a piece of it (a label
 * split over pieces: BD | SM | 410), within reach of where it was found.
 */
export function labelColour(strokes, label, xPct, yPct) {
  const key = String(label || '').replace(/\s+/g, '').toUpperCase();
  if (!key || !strokes.texts) return null;
  const x = (xPct / 100) * strokes.width;
  const y = (yPct / 100) * strokes.height;

  let best = null;
  let bestDistance = LABEL_REACH;
  strokes.texts.forEach((text) => {
    if (text.str.length < 3 || !(text.str.includes(key) || key.includes(text.str))) return;
    const d = Math.hypot(text.x - x, text.y - y);
    if (d < bestDistance) {
      bestDistance = d;
      best = text;
    }
  });
  // Black is the sheet's ink for everything; it says nothing about the outline.
  return best && best.color !== '0,0,0' ? best.color : null;
}

const length = (p) => Math.hypot(p.x2 - p.x1, p.y2 - p.y1);

const isDash = (p) =>
  p.width <= DASH_MAX_WIDTH && p.color !== '0,0,0' && length(p) <= DASH_MAX_LENGTH;

function distanceToPiece(x, y, p) {
  const dx = p.x2 - p.x1;
  const dy = p.y2 - p.y1;
  const lengthSq = dx * dx + dy * dy;
  const t = lengthSq ? Math.max(0, Math.min(1, ((x - p.x1) * dx + (y - p.y1) * dy) / lengthSq)) : 0;
  return Math.hypot(x - (p.x1 + t * dx), y - (p.y1 + t * dy));
}

/** Endpoints bucketed on a grid, so linking dashes is not O(n²). */
function endpointGrid(pieces, size = LINK_GAP) {
  const grid = new Map();
  const cell = (x, y) => `${Math.floor(x / size)}:${Math.floor(y / size)}`;
  pieces.forEach((p, index) => {
    [[p.x1, p.y1], [p.x2, p.y2]].forEach(([x, y]) => {
      const key = cell(x, y);
      if (!grid.has(key)) grid.set(key, []);
      grid.get(key).push(index);
    });
  });

  return (x, y) => {
    const cx = Math.floor(x / size);
    const cy = Math.floor(y / size);
    const found = [];
    for (let i = -1; i <= 1; i += 1) {
      for (let j = -1; j <= 1; j += 1) {
        (grid.get(`${cx + i}:${cy + j}`) || []).forEach((index) => found.push(index));
      }
    }
    return found;
  };
}

/**
 * From the end (x, y) of dash p, the end of a pool dash straight ahead
 * across another outline's band, or null.
 *
 * Straight ahead: the next dash runs the same way as p, on p's line.
 * Across a band: a dash of another colour passes through one side of
 * the hole. Without both, the hole is the gap at a switch or a corner,
 * and stepping over it could walk into the next segment's outline.
 */
function crossingStep(p, x, y, pool, nearWide, others) {
  const [ax, ay] = x === p.x1 && y === p.y1 ? [p.x2, p.y2] : [p.x1, p.y1];
  const own = Math.hypot(x - ax, y - ay);
  if (!own) return null;
  const dx = (x - ax) / own;
  const dy = (y - ay) / own;

  let best = null;
  let bestGap = CROSSING_GAP;
  for (const index of nearWide(x, y)) {
    const q = pool[index];
    if (q === p) continue; // eslint-disable-line no-continue
    const qLength = length(q);
    // Parallel to p.
    if (!qLength || Math.abs(((q.x2 - q.x1) * dy - (q.y2 - q.y1) * dx) / qLength) > 0.1) continue; // eslint-disable-line no-continue
    for (const [qx, qy] of [[q.x1, q.y1], [q.x2, q.y2]]) {
      const ahead = (qx - x) * dx + (qy - y) * dy;
      const aside = Math.abs((qx - x) * dy - (qy - y) * dx);
      if (ahead > LINK_GAP && ahead < bestGap && aside <= 0.5) {
        best = { index, hit: [qx, qy] };
        bestGap = ahead;
      }
    }
  }
  if (!best) return null;

  const [hx, hy] = best.hit;
  const crossed = others.some(
    (r) => distanceToPiece(x, y, r) <= 1 || distanceToPiece(hx, hy, r) <= 1
  );
  return crossed ? best : null;
}

/** Even-odd test along one ray. */
function crossings(x, y, edges, dx, dy) {
  let count = 0;
  edges.forEach((e) => {
    // Ray (x,y)+t(dx,dy), t>0, against edge e1 + s(e2-e1), 0<=s<1.
    const ex = e.x2 - e.x1;
    const ey = e.y2 - e.y1;
    const det = ex * dy - ey * dx;
    if (Math.abs(det) < 1e-9) return;
    const t = (ex * (e.y1 - y) - ey * (e.x1 - x)) / det;
    const s = (dx * (e.y1 - y) - dy * (e.x1 - x)) / det;
    if (t > 0 && s >= 0 && s < 1) count += 1;
  });
  return count;
}

/**
 * The outline and the line of the segment labelled at (xPct, yPct), or
 * null when there is no dashed outline beside that label. labelColor is
 * the colour the label is printed in (labelColour()), when known.
 */
export function traceSegment(strokes, xPct, yPct, labelColor = null) {
  const { width, height, pieces } = strokes;
  const lx = (xPct / 100) * width;
  const ly = (yPct / 100) * height;

  const dashes = pieces.filter(isDash);

  const nearestTo = (x, y, candidates, reach) => {
    let found = null;
    let best = reach;
    candidates.forEach((p) => {
      const d = distanceToPiece(x, y, p);
      if (d < best) {
        best = d;
        found = p;
      }
    });
    return found;
  };
  const byDistance = (candidates, reach) =>
    candidates
      .map((p) => ({ p, d: distanceToPiece(lx, ly, p) }))
      .filter(({ d }) => d < reach)
      .sort((a, b) => a.d - b.d)
      .map(({ p }) => p);

  // Dashes of one colour and layer, with their end grids, built once each.
  const pools = new Map();
  const poolOf = (p) => {
    const key = `${p.color}|${p.layer}`;
    if (!pools.has(key)) {
      const list = dashes.filter((q) => q.color === p.color && q.layer === p.layer);
      pools.set(key, { list, near: endpointGrid(list), nearWide: endpointGrid(list, CROSSING_GAP) });
    }
    return pools.get(key);
  };

  /* Dash to dash from `start` in pool P, over ordinary gaps only. Returns
     the dashes reached, the gaps closed (so the outline can be tested as a
     closed shape), and the open ends: ends with no neighbour, where the
     outline may carry on beyond another outline that crosses it. */
  const walk = (P, start) => {
    const reached = new Set([start]);
    const queue = [start];
    const gaps = [];
    const open = [];
    while (queue.length) {
      const p = P.list[queue.shift()];
      for (const [x, y] of [[p.x1, p.y1], [p.x2, p.y2]]) {
        let linked = false;
        for (const index of P.near(x, y)) {
          const q = P.list[index];
          if (q === p) continue; // eslint-disable-line no-continue
          const hit = [[q.x1, q.y1], [q.x2, q.y2]].find(([qx, qy]) => Math.hypot(qx - x, qy - y) <= LINK_GAP);
          if (!hit) continue; // eslint-disable-line no-continue
          linked = true;
          if (reached.has(index)) continue; // eslint-disable-line no-continue
          reached.add(index);
          queue.push(index);
          gaps.push({ x1: x, y1: y, x2: hit[0], y2: hit[1] });
          if (reached.size > MAX_OUTLINE_PIECES) return null;
        }
        if (!linked) open.push({ p, x, y });
      }
    }
    return { reached, gaps, open };
  };

  /* Labels sit beside their own outline. This label as printed, and every
     other segment label in a shade of its colour: a stretch of outline one
     of those starts from, or sits nearer to, is that segment's, even
     though it is the same colour. Positions are text centres, for all. */
  const sameShade = (colour) => Boolean(labelColor) && colourDistance(colour, labelColor) <= COLOUR_TOLERANCE;
  const own = (strokes.texts || [])
    .filter((t) => sameShade(t.color))
    .reduce((best, t) => {
      const d = Math.hypot(t.x - lx, t.y - ly);
      return d < best.d ? { d, t } : best;
    }, { d: LABEL_REACH, t: null }).t;
  const rivals = (strokes.texts || []).filter(
    (t) => /SM\d{3}/.test(t.str) && sameShade(t.color) && (!own || t.str !== own.str)
  );
  const nearestIn = (P, x, y, reached) => {
    let best = Infinity;
    reached.forEach((index) => {
      best = Math.min(best, distanceToPiece(x, y, P.list[index]));
    });
    return best;
  };
  // A rival whose own starting dash is in this stretch (crossing guard).
  const rivalOwns = (P, reached) =>
    rivals.some((t) => {
      const start = nearestTo(t.x, t.y, P.list, LABEL_REACH_SAME_COLOUR);
      return start && reached.has(P.list.indexOf(start));
    });
  // A rival label nearer to this stretch than `mine` (starting point).
  const rivalNearer = (P, reached, mine) =>
    rivals.some((t) => nearestIn(P, t.x, t.y, reached) < mine);

  /* Where to start. The label's colour, then a shade of it, nearest
     first, taking only an outline no other label of that colour sits
     nearer to (two segments of one colour, this label printed against
     the other's outline). A label whose colour is known but has no
     outline of that colour nearby gets no highlight: the nearest outline
     of another colour is a neighbour's. With no colour, the nearest
     dash, as before. */
  let seed = null;
  if (labelColor) {
    const candidates = [
      ...byDistance(dashes.filter((p) => p.color === labelColor), LABEL_REACH_SAME_COLOUR),
      ...byDistance(dashes.filter((p) => p.color !== labelColor && sameShade(p.color)), LABEL_REACH_SAME_COLOUR),
    ];
    const tried = new Set();
    for (const p of candidates) {
      if (tried.has(p)) continue; // eslint-disable-line no-continue
      const P = poolOf(p);
      const stretch = walk(P, P.list.indexOf(p));
      if (!stretch) continue; // eslint-disable-line no-continue
      if (!rivalNearer(P, stretch.reached, nearestIn(P, lx, ly, stretch.reached))) {
        seed = p;
        break;
      }
      stretch.reached.forEach((index) => tried.add(P.list[index]));
    }
    // Every nearby outline is another label's: rather than none, the
    // nearest, as before.
    seed = seed || candidates[0] || null;
  } else {
    [seed = null] = byDistance(dashes, LABEL_REACH);
  }
  if (!seed) return null;

  const P = poolOf(seed);
  const pool = P.list;
  const others = dashes.filter((p) => p.color !== seed.color);

  const first = walk(P, pool.indexOf(seed));
  if (!first) return null;
  const inOutline = new Set(first.reached);
  const bridges = [...first.gaps];
  const ends = [...first.open];
  const refused = new Set();

  while (ends.length) {
    const { p, x, y } = ends.shift();
    const step = crossingStep(p, x, y, pool, P.nearWide, others);
    if (!step || inOutline.has(step.index) || refused.has(step.index)) continue; // eslint-disable-line no-continue

    const beyond = walk(P, step.index);
    if (!beyond) return null;
    // Another segment of the same colour, not this outline carrying on.
    if (rivalOwns(P, beyond.reached)) {
      beyond.reached.forEach((index) => refused.add(index));
      continue; // eslint-disable-line no-continue
    }

    beyond.reached.forEach((index) => inOutline.add(index));
    bridges.push({ x1: x, y1: y, x2: step.hit[0], y2: step.hit[1] }, ...beyond.gaps);
    ends.push(...beyond.open);
    if (inOutline.size > MAX_OUTLINE_PIECES) return null;
  }

  const outline = [...inOutline].map((index) => pool[index]);
  const edges = [...outline, ...bridges];

  const xs = outline.flatMap((p) => [p.x1, p.x2]);
  const ys = outline.flatMap((p) => [p.y1, p.y2]);
  const box = {
    x1: Math.min(...xs), y1: Math.min(...ys),
    x2: Math.max(...xs), y2: Math.max(...ys),
  };

  // Inside if most of three rays agree; a ray grazing a corner can
  // miscount, three rarely all do.
  const inside = (x, y) =>
    [[1, 0.013], [-1, 0.021], [0.017, 1]]
      .filter(([dx, dy]) => crossings(x, y, edges, dx, dy) % 2 === 1).length >= 2;

  const line = pieces.filter((p) => {
    // The line is drawn wide on most sheets and thin on some (Passara,
    // Ella); either way it is not a dash. Short thin pieces are symbol
    // parts and are left alone.
    if (isDash(p)) return false;
    if (p.width < LINE_MIN_WIDTH && length(p) <= DASH_MAX_LENGTH) return false;
    // Inside at the middle and along most of its length: another
    // segment's line crossing this outline has its middle inside too,
    // but little else.
    const at = (t) => {
      const x = p.x1 + t * (p.x2 - p.x1);
      const y = p.y1 + t * (p.y2 - p.y1);
      if (x < box.x1 || x > box.x2 || y < box.y1 || y > box.y2) return false;
      return inside(x, y);
    };
    if (!at(0.5)) return false;
    return LINE_SAMPLES.filter(at).length > LINE_SAMPLES.length / 2;
  });

  const pct = (p) => ({
    x1: (p.x1 / width) * 100, y1: (p.y1 / height) * 100,
    x2: (p.x2 / width) * 100, y2: (p.y2 / height) * 100,
  });

  return {
    color: seed.color,
    outline: edges.map(pct),
    line: line.map(pct),
    box: pct(box),
  };
}
