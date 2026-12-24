import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

// Der Runner erkennt Tests automatisch; die bisherige Kette aus package.json
// muss vollständig enthalten bleiben, damit kein Test still wegfällt.
const listed = execFileSync('node', ['scripts/run-tests.mjs', '--list'], {
  encoding: 'utf8',
}).trim().split('\n');

const previouslyChained = [
  'tests/smoke.mjs',
  'tests/branding.mjs',
  'tests/deployment.mjs',
  'tests/health.php',
  'tests/auth.php',
  'tests/roles.php',
  'tests/invitations.php',
  'tests/teams.php',
  'tests/stations.php',
  'tests/migrations.php',
  'tests/audit.php',
  'tests/cases.php',
  'tests/places.php',
];
for (const testPath of previouslyChained) {
  assert.ok(listed.includes(testPath), `${testPath} fehlt in der Testerkennung`);
}
assert.ok(listed.includes('tests/test-runner.mjs'), 'Runner-Test selbst fehlt');
// Integrationstests brauchen die isolierte CI-Datenbank und laufen getrennt.
assert.ok(
  !listed.some((testPath) => testPath.endsWith('-integration.php')),
  'Integrationstests dürfen nicht in der lokalen Erkennung laufen',
);
assert.deepEqual(listed, [...listed].sort(), 'Testreihenfolge muss sortiert sein');
assert.equal(new Set(listed).size, listed.length, 'Keine doppelten Tests');

const packageJson = JSON.parse(readFileSync('package.json', 'utf8'));
assert.equal(packageJson.scripts.test, 'node scripts/run-tests.mjs');
console.log('test-runner ok');
