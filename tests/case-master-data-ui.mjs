import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { CaseMasterDataSection } =
    await server.ssrLoadModule('/src/features/cases/CaseMasterDataSection.tsx');
  const detail = {
    status: 'aktiv', closureLabel: null, closedAt: null, closedByName: null,
    closureNote: null, releaseRequestedAt: null, releaseRequestedByName: null,
    intakeReason: 'Demo Grund', weightGrams: 650, sex: 'weiblich', ageClass: 'adult',
    condition: 'Demo Zustand', notes: 'Demo Notiz',
    canClose: true, canEditMasterData: true, canMarkRelease: false, masterDataVersion: 2,
    finder: { name: 'Demo Finder', findLocation: 'Demo-Ort',
      contact: 'demo@example.invalid', deliveredBy: null },
    masterDataChanges: [{ changedFields: ['notes'], reason: 'Demo Korrektur',
      actorName: 'Demo Personal', createdAt: '2026-12-27T09:00:00' }],
  };
  const base = { tenantId: 1, caseId: 2,
    closureTypes: [{ key: 'auswilderung', label: 'Auswilderung' },
      { key: 'tod', label: 'Tod' }],
    csrfToken: 'test', onCsrfToken: () => {}, onChanged: () => {} };

  const station = renderToStaticMarkup(React.createElement(CaseMasterDataSection,
    { ...base, detail }));
  assert.match(station, /Aufnahme und Fundort/);
  assert.match(station, /Demo Finder/);
  assert.match(station, /Demo-Ort/);
  assert.match(station, /Stammdaten bearbeiten/);
  assert.match(station, /Änderungsgrund \(Pflichtfeld\)/);
  assert.match(station, /Stammdaten-Historie/);
  assert.match(station, /Grund: Demo Korrektur/);
  assert.match(station, /Fall abschließen/);
  assert.match(station, /Abschlussart/);
  assert.match(station, /Auswilderung/);
  assert.match(station, /Zuweisung und Platzbelegung enden/);
  assert.match(station, /Fall endgültig abschließen/);
  assert.doesNotMatch(station, /Tierarzt/);

  const carer = renderToStaticMarkup(React.createElement(CaseMasterDataSection, {
    ...base,
    detail: { ...detail, canClose: false, canEditMasterData: false,
      canMarkRelease: true, masterDataChanges: undefined },
  }));
  assert.match(carer, /Auswilderung durchgeführt markieren/);
  assert.match(carer, /Demo Finder/, 'assigned carer finder from authorized DTO');
  assert.doesNotMatch(carer, /Stammdaten bearbeiten/);
  assert.doesNotMatch(carer, /Fall abschließen/);
  assert.doesNotMatch(carer, /Stammdaten-Historie/);

  const vet = renderToStaticMarkup(React.createElement(CaseMasterDataSection, {
    ...base,
    detail: { ...detail, canClose: false, canEditMasterData: false,
      finder: undefined, masterDataChanges: undefined },
  }));
  assert.doesNotMatch(vet, /Demo Finder/);
  assert.doesNotMatch(vet, /Aufnahme und Fundort/);
  assert.doesNotMatch(vet, /Stammdaten bearbeiten/);

  const closed = renderToStaticMarkup(React.createElement(CaseMasterDataSection, {
    ...base,
    detail: { ...detail, status: 'abgeschlossen', closureLabel: 'Auswilderung',
      closedAt: '2026-12-27T10:00:00', closedByName: 'Demo Leitung',
      closureNote: 'Demo Abschluss', canMarkRelease: false },
  }));
  assert.match(closed, /Abgeschlossen/);
  assert.match(closed, /Demo Leitung/);
  assert.match(closed, /Demo Abschluss/);
  assert.doesNotMatch(closed, /Stammdaten bearbeiten/);
  assert.doesNotMatch(closed, /Fall endgültig abschließen/);

  const component = readFileSync('src/features/cases/CaseMasterDataSection.tsx', 'utf8');
  const cases = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
  assert.match(cases, /<CaseMasterDataSection/);
  assert.match(cases, /closureTypes/);
  assert.match(component, /action: 'updateMasterData'/);
  assert.match(component, /expectedVersion: detail\.masterDataVersion/);
  assert.match(component, /action: 'close'/);
  assert.match(component, /action: 'markRelease'/);
  assert.match(component, /X-CSRF-Token/);
  assert.match(component, /csrf_invalid/);
  assert.doesNotMatch(component, /confirm\(/);
} finally {
  await server.close();
}
console.log('case master data ui tests ok');
