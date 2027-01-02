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
    canClose: true, canReopen: false, canEditMasterData: true, canMarkRelease: false, masterDataVersion: 2,
    finder: { name: 'Demo Finder', findLocation: 'Demo-Ort',
      contact: 'demo@example.invalid', deliveredBy: null },
    masterDataChanges: [{ id: 7, kind: 'update', changedFields: ['notes', 'weightGrams'],
      reason: 'Demo Korrektur', actorName: 'Demo Personal', createdAt: '2026-12-27T09:00:00',
      previousValues: { intakeReason: 'Demo Grund', weightGrams: 600, sex: 'weiblich',
        ageClass: 'adult', condition: 'Demo Zustand', notes: 'Demo alte Notiz' },
      newValues: { intakeReason: 'Demo Grund', weightGrams: 650, sex: 'weiblich',
        ageClass: 'adult', condition: 'Demo Zustand', notes: 'Demo Notiz' },
      resultVersion: 2, rolledBackChangeId: null, canRollback: true }],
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
  // #261: Station/Admin sehen die leere Kontaktperson-Karte mit
  // Hinzufuegen-Button, damit sie Daten eingeben koennen.
  assert.match(station, /<h4>Kontaktperson<\/h4>/);
  assert.match(station, /Keine Kontaktperson gespeichert\./);
  assert.match(station, /aria-label="Kontaktperson hinzufügen"/);
  // #185: Bearbeiten/Abschluss/Rollback nur per FormSheet-Overlay;
  // in der Akte stehen nur die Ausloeser, keine Inline-Formulare.
  assert.match(station, />Stammdaten bearbeiten<\/button>/);
  assert.doesNotMatch(station, /Änderungsgrund \(Pflichtfeld\)/);
  assert.doesNotMatch(station, /<textarea/);
  assert.match(station, /Stammdaten-Historie/);
  // Historie eingeklappt, ohne Grund-Zeile (Nutzerfund 01.01.2027).
  assert.match(station, /<details class="cases-master-history">/);
  assert.doesNotMatch(station, /<details class="cases-master-history" open/);
  assert.doesNotMatch(station, /Grund: Demo Korrektur/);
  assert.match(station, /Notizen: Demo alte Notiz → Demo Notiz/);
  assert.match(station, /Gewicht: 600 g → 650 g/);
  assert.match(station, /Stand vor dieser Änderung wiederherstellen/);
  // Rollback-Button oeffnet das FormSheet; Label nennt die konkrete
  // Aenderung statt nur "dieser". Kein verstecktes Inline-Formular.
  assert.match(station, /aria-haspopup="dialog"/);
  assert.doesNotMatch(station, /cases-rollback-form-7/);
  assert.match(station, /aria-label="Stand vor Änderung vom [^"]*\(Notizen, Gewicht\) wiederherstellen"/);
  assert.match(station, /class="[^"]*cases-close-action[^"]*"[^>]*aria-label="Fall abschließen"/);
  assert.doesNotMatch(station, /Abschlussart/);
  assert.doesNotMatch(station, /Fall endgültig abschließen/);
  assert.doesNotMatch(station, /Tierarzt/);

  // Berechtigte Sicht ohne Eintraege: Historie mit Leerzustand.
  // Ohne masterDataChanges (keine Berechtigung) bleibt sie versteckt.
  const emptyHistory = renderToStaticMarkup(React.createElement(CaseMasterDataSection, {
    ...base, detail: { ...detail, masterDataChanges: [] },
  }));
  assert.match(emptyHistory, /Stammdaten-Historie/);
  assert.match(emptyHistory, /Noch keine Stammdaten-Änderungen\./);
  assert.doesNotMatch(emptyHistory, /Stand vor dieser Änderung wiederherstellen/);

  const carer = renderToStaticMarkup(React.createElement(CaseMasterDataSection, {
    ...base,
    detail: { ...detail, canClose: false, canEditMasterData: false,
      canMarkRelease: true, masterDataChanges: undefined },
  }));
  assert.match(carer, />Auswilderung markieren<\/button>/);
  assert.match(carer, /Demo Finder/, 'assigned carer finder from authorized DTO');
  assert.doesNotMatch(carer, /Stammdaten bearbeiten/);
  assert.doesNotMatch(carer, /Fall abschließen/);
  assert.doesNotMatch(carer, /Stammdaten-Historie/);
  assert.doesNotMatch(carer, /Noch keine Stammdaten-Änderungen/);
  assert.doesNotMatch(carer, /wiederherstellen/);
  // #261: Paeppler ohne Kontaktperson sehen keine Karte, keinen
  // Leertext und keine Kontakt-Buttons.
  assert.doesNotMatch(carer, /<h4>Kontaktperson<\/h4>/);
  assert.doesNotMatch(carer, /Keine Kontaktperson gespeichert/);
  assert.doesNotMatch(carer, /aria-label="Kontaktperson (hinzufügen|bearbeiten|entfernen)"/);

  // #261: Paeppler mit vorhandener Kontaktperson lesen sie nur.
  const carerWithContact = renderToStaticMarkup(React.createElement(CaseMasterDataSection, {
    ...base,
    detail: { ...detail, canClose: false, canEditMasterData: false,
      canMarkRelease: true, masterDataChanges: undefined,
      contactPerson: { name: 'Demo Kontaktperson', street: null, postalCode: null,
        city: 'Demo-Ort', phone: '01234 567890', mobile: null,
        email: 'kontakt@example.invalid', relationship: null, note: null } },
  }));
  assert.match(carerWithContact, /<h4>Kontaktperson<\/h4>/);
  assert.match(carerWithContact, /Demo Kontaktperson/);
  assert.match(carerWithContact, /kontakt@example\.invalid/);
  assert.doesNotMatch(carerWithContact, /aria-label="Kontaktperson (hinzufügen|bearbeiten|entfernen)"/);
  assert.doesNotMatch(carerWithContact, /Keine Kontaktperson gespeichert/);

  // Station mit Kontaktperson darf bearbeiten/entfernen.
  const stationWithContact = renderToStaticMarkup(React.createElement(CaseMasterDataSection, {
    ...base,
    detail: { ...detail, contactPerson: { name: 'Demo Kontaktperson', street: null,
      postalCode: null, city: 'Demo-Ort', phone: null, mobile: null,
      email: null, relationship: null, note: null } },
  }));
  assert.match(stationWithContact, /aria-label="Kontaktperson bearbeiten"/);
  assert.match(stationWithContact, /aria-label="Kontaktperson entfernen"/);

  const vet = renderToStaticMarkup(React.createElement(CaseMasterDataSection, {
    ...base,
    detail: { ...detail, canClose: false, canEditMasterData: false,
      finder: undefined, masterDataChanges: undefined },
  }));
  assert.doesNotMatch(vet, /Demo Finder/);
  assert.doesNotMatch(vet, /Stammdaten-Historie/);
  assert.doesNotMatch(vet, /Noch keine Stammdaten-Änderungen/);
  assert.doesNotMatch(vet, /Aufnahme und Fundort/);
  assert.doesNotMatch(vet, /Stammdaten bearbeiten/);

  // Strukturierte Kontakt-/Ueberbringer-Angaben (#159) nur vorhandene
  // Felder; Legacy-Freitext daneben beide anzeigen (Copilot #175),
  // nicht hinter den strukturierten Angaben verstecken.
  const structured = renderToStaticMarkup(React.createElement(CaseMasterDataSection, {
    ...base,
    detail: { ...detail, finder: { name: 'Demo Finder', findLocation: 'Demo-Ort',
      contact: 'Legacy Kontaktfreitext', deliveredBy: 'Legacy Ueberbringerfreitext',
      contactDetails: { name: 'Demo Kontakt', street: null, postalCode: '12345',
        city: 'Demo-Stadt', phone: null, mobile: null,
        email: 'kontakt@example.invalid', relationship: null, note: null },
      deliveredByDetails: { name: 'Demo Ueberbringer', street: null, postalCode: null,
        city: null, phone: '01234 567890', mobile: null, email: null,
        relationship: null, note: null } } },
  }));
  assert.match(structured, /Demo Kontakt/);
  assert.match(structured, /12345 Demo-Stadt/);
  assert.match(structured, /kontakt@example\.invalid/);
  assert.match(structured, /Demo Ueberbringer/);
  assert.match(structured, /01234 567890/);
  assert.match(structured, /Legacy Kontaktfreitext/, 'legacy contact shown beside structured');
  assert.match(structured, /Legacy Ueberbringerfreitext/, 'legacy deliveredBy shown beside structured');
  assert.match(station, /demo@example\.invalid/, 'legacy contact freetext still shown');

  const closed = renderToStaticMarkup(React.createElement(CaseMasterDataSection, {
    ...base,
    detail: { ...detail, status: 'abgeschlossen', closureLabel: 'Auswilderung',
      closedAt: '2026-12-27T10:00:00', closedByName: 'Demo Leitung',
      closureNote: 'Demo Abschluss', canClose: false, canReopen: true,
      canMarkRelease: false },
  }));
  assert.match(closed, /Abgeschlossen/);
  assert.match(closed, /Demo Leitung/);
  assert.match(closed, /Demo Abschluss/);
  assert.doesNotMatch(closed, /Stammdaten bearbeiten/);
  assert.doesNotMatch(closed, /Fall endgültig abschließen/);
  assert.match(closed, /aria-label="Fall wieder öffnen"/);
  assert.doesNotMatch(closed, /Stand vor dieser Änderung wiederherstellen/);
  // #261: Abgeschlossen ohne Kontaktperson keine leere Karte/Buttons.
  assert.doesNotMatch(closed, /<h4>Kontaktperson<\/h4>/);
  assert.doesNotMatch(closed, /Keine Kontaktperson gespeichert/);
  assert.doesNotMatch(closed, /aria-label="Kontaktperson (hinzufügen|bearbeiten|entfernen)"/);

  const component = readFileSync('src/features/cases/CaseMasterDataSection.tsx', 'utf8');
  const cases = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
  assert.match(cases, /<CaseMasterDataSection/);
  assert.match(cases, /closureTypes/);
  assert.match(component, /action: 'updateMasterData'/);
  assert.match(component, /action: 'rollbackMasterData'/);
  assert.match(component, /Wiederherstellungsgrund \(Pflichtfeld\)/);
  assert.match(component, /Historie bleibt vollständig erhalten/);
  // FormSheet-Muster (#176/#185) fuer Bearbeiten, Rollback, Abschluss
  // und Auswilderung; Kontaktperson-Editor bleibt unveraendert.
  assert.match(component, /import FormSheet from '..\/..\/FormSheet'/);
  assert.match(component, /<FormSheet open title="Stammdaten bearbeiten"/);
  assert.match(component, /<FormSheet open title="Stammdaten wiederherstellen"/);
  assert.match(component, /<FormSheet open title="Fall abschließen"/);
  // Grünes Abschließen, Bestätigung im Popup (Checkbox + Endgültig).
  assert.match(component, /icon="check" label="Fall abschließen"/);
  assert.match(component, /className="cases-close-submit"/);
  assert.match(component, /closureConfirmed/);
  assert.match(component, /<FormSheet open title="Auswilderung markieren" dirty=\{false\} busy=\{busy\}/);
  assert.match(component, /dirty=\{rollbackReason !== ''\} busy=\{busy\}/);
  assert.match(component, /dirty=\{closureType !== '' \|\| closureNote !== '' \|\| closureConfirmed\}/);
  assert.match(component, /querySelector<HTMLButtonElement>\('\.form-sheet-close'\)\?\.click\(\)/);
  assert.match(component, /<ContactEditor open=\{contactEditorOpen\}/);
  // 409 schliesst das Rollback-Formular (kein Weitersenden gegen
  // die neue Version) und gibt den Fokus an den Button zurueck.
  assert.match(component, /if \(status === 409\) onConflict\?\.\(\)/);
  assert.match(component, /\(\) => closeRollback\(changeId\)/);
  assert.match(component, /rollbackButtons\.current\.get\(changeId\)\?\.focus\(\)/);
  assert.match(component, /expectedVersion: detail\.masterDataVersion/);
  assert.match(component, /action: 'close'/);
  assert.match(component, /<FormSheet open title="Fall wieder öffnen"/);
  assert.match(component, /action: 'reopen'/);
  assert.match(component, /reopenConfirmed/);
  const casesCss = readFileSync('src/features/cases/cases.css', 'utf8');
  assert.match(casesCss,
    /\.cases-master-form label\.cases-close-confirm\{display:flex;[^}]*align-items:flex-start/,
    'Checkbox und Text in einer Zeile');
  assert.match(component, /action: 'markRelease'/);
  // markRelease-409 (case_closed) setzt den Sheet-State zurück,
  // damit der Fehler außerhalb sichtbar wird.
  assert.match(component, /action: 'markRelease' \},\s*\n\s*'Auswilderung markiert\.[^']*',\s*\n\s*\(\) => setSheet\(null\)\)/);
  assert.match(component, /X-CSRF-Token/);
  assert.match(component, /csrf_invalid/);
  assert.doesNotMatch(component, /confirm\(/);
} finally {
  await server.close();
}
console.log('case master data ui tests ok');
