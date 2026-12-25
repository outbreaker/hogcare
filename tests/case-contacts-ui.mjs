import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const editor = readFileSync('src/features/cases/ContactEditor.tsx', 'utf8');
const app = readFileSync('src/App.tsx', 'utf8');
const styles = readFileSync('src/features/cases/cases.css', 'utf8');
const globalStyles = readFileSync('src/styles.css', 'utf8');

assert.match(editor, /role="dialog" aria-modal="true"/);
assert.match(editor, /event\.key === 'Escape'/);
assert.match(editor, /Alle Angaben sind freiwillig/);
assert.match(editor, /Bitte geben Sie eine gültige E-Mail-Adresse ein/);
for (const field of ['name', 'street', 'postalCode', 'city', 'phone', 'mobile', 'email', 'relationship', 'note']) {
  assert.match(editor, new RegExp(`key: '${field}'|draft\\.${field}`), `${field} field`);
}
assert.match(app, /Kontaktperson hinzufügen/);
assert.match(app, /case-contacts\.php/);
assert.match(app, /onRemove/);
assert.match(styles, /\.cases-contact-overlay\{[^}]*place-items:center/);
assert.match(styles, /@media\(max-width:640px\)[\s\S]*?\.cases-contact-overlay\{align-items:end/);
assert.match(styles, /\.cases-contact-dialog\{[^}]*max-height:min\(88vh,760px\)/);
assert.doesNotMatch(globalStyles, /\.cases-contact-|\.contact-overlay/);
console.log('case contact UI ok');
