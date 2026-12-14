import React, { useMemo } from 'react';

import { toArray, num, pick, formatNumber, readTransformerRecords, readKva } from './data';
import KvaLabel from './KvaLabel';

const SummaryCards = ({
  cscSummary,
  lineLengths,
  scopeLabel,
  onOpen,
  canAdd = false,
  onAdd,
  areaCount,
}) => {
  const stats = useMemo(() => {
    const cscRows = toArray(cscSummary);
    const lengthRows = toArray(lineLengths);

    return {

      hvLengthKm: lengthRows.reduce(
        (sum, r) => sum + num(pick(r, 'total_km', 'totalKm')),
        0
      ),
      hvSegments: lengthRows.reduce(
        (sum, r) => sum + num(pick(r, 'segment_count', 'segmentCount')),
        0
      ),

      transformers: cscRows.reduce((sum, r) => sum + readTransformerRecords(r), 0),
      installedKva: cscRows.reduce((sum, r) => sum + readKva(r), 0),
      areaCount: areaCount ?? new Set(cscRows.map((r) => pick(r, 'area_id', 'areaId'))).size,
      cscCount: cscRows.length,
      cscsWithTransformers: cscRows.filter((r) => readTransformerRecords(r) > 0).length,
    };
  }, [areaCount, cscSummary, lineLengths]);

  const cards = [
    {
      kind: 'transformers',
      label: 'Transformers',
      value: formatNumber(stats.transformers),
      hint: `Recorded in ${stats.cscsWithTransformers} of ${stats.cscCount} CSCs`,
      accent: 'accent-1',
    },
    {
      kind: 'kva',
      label: <KvaLabel>Installed kVA</KvaLabel>,
      value: formatNumber(stats.installedKva),
      hint: 'Nameplate capacity across the fleet',
      accent: 'accent-2',
    },
    {
      kind: 'cscs',
      label: 'CSCs',
      value: formatNumber(stats.cscCount),
      hint: scopeLabel ? `In ${scopeLabel}` : 'Consumer service centres in the province',
      accent: 'accent-3',
    },
    {
      kind: 'areas',
      label: 'Areas',
      value: formatNumber(stats.areaCount),
      hint: scopeLabel ? `In ${scopeLabel}` : 'Operational areas in Uva Province',
      accent: 'accent-4',
    },
    {
      kind: 'hv',
      label: 'Length',
      value: `${formatNumber(stats.hvLengthKm, 2)} km`,
      hint: scopeLabel
        ? `Across ${formatNumber(stats.hvSegments)} segments in ${scopeLabel}`
        : `Across ${formatNumber(stats.hvSegments)} segments in all ${stats.cscCount} CSCs`,
      accent: 'accent-5',
    },
  ];

  const renderCard = (card) => {
    const isAddable = canAdd && onAdd && ['cscs', 'areas'].includes(card.kind);
    const cardContent = (
      <>
        <span className="summary-label">
          {card.label}
          {onOpen && <span className="summary-more" aria-hidden="true">Details &rarr;</span>}
        </span>
        <span className="summary-value">{card.value}</span>
        <span className="summary-hint">{card.hint}</span>
      </>
    );

    if (isAddable) {
      return (
        <div className="summary-card-shell" key={card.label}>
          <button
            type="button"
            className={`summary-card is-clickable ${card.accent}`}
            onClick={() => onOpen?.(card.kind)}
            title={`${card.label}: see the breakdown`}
          >
            {cardContent}
          </button>
          <button
            type="button"
            className="summary-card-add"
            onClick={() => onAdd(card.kind === 'cscs' ? 'csc' : 'area')}
            aria-label={card.kind === 'cscs' ? 'Add a CSC' : 'Add an area'}
            title={card.kind === 'cscs' ? 'Add a CSC' : 'Add an area'}
          >
            <span aria-hidden="true">+</span>
            <span>{card.kind === 'cscs' ? 'Add a CSC' : 'Add an area'}</span>
          </button>
        </div>
      );
    }

    if (onOpen) {
      return (
        <button
          type="button"
          className={`summary-card is-clickable ${card.accent}`}
          key={card.label}
          onClick={() => onOpen(card.kind)}
          title={`${card.label}: see the breakdown`}
        >
          {cardContent}
        </button>
      );
    }

    return (
      <div className={`summary-card ${card.accent}`} key={card.label}>
        {cardContent}
      </div>
    );
  };

  return (
    <div className="summary-cards">
      {/* Each tile opens the breakdown it was added up from. */}
      {cards.map(renderCard)}
    </div>
  );
};

export default SummaryCards;