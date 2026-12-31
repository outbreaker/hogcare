#!/usr/bin/env node
// Automatische Testerkennung statt handgepflegter Kette in package.json:
// Neue Testdateien unter tests/ laufen ohne weitere Registrierung mit.
// Ausgenommen sind *-integration.php: Sie brauchen die isolierte CI-Datenbank
// und werden in der CI getrennt nach den Migrationen ausgeführt.
import { readdirSync, readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const testsDir = join(root, 'tests');

function discoverTests() {
  return readdirSync(testsDir)
    .filter((name) => name.endsWith('.mjs') || name.endsWith('.php'))
    .filter((name) => !name.endsWith('-integration.php'))
    .sort()
    .map((name) => join('tests', name));
}

function commandFor(testPath) {
  if (testPath.endsWith('.php')) {
    return [process.env.PHP_BINARY || 'php', [testPath]];
  }
  const source = readFileSync(join(root, testPath), 'utf8');
  const usesNodeTest = /from\s+['"]node:test['"]/.test(source);
  return [process.execPath, usesNodeTest ? ['--test', testPath] : [testPath]];
}

const args = process.argv.slice(2);
if (args.length > 1 || (args.length === 1 && args[0] !== '--list')) {
  console.error('Verwendung: node scripts/run-tests.mjs [--list]');
  process.exit(2);
}

const tests = discoverTests();
if (tests.length === 0) {
  console.error('Keine Tests unter tests/ gefunden.');
  process.exit(1);
}

if (args[0] === '--list') {
  console.log(tests.join('\n'));
  process.exit(0);
}

for (const testPath of tests) {
  console.log(`\n== ${testPath}`);
  const [command, commandArgs] = commandFor(testPath);
  const result = spawnSync(command, commandArgs, { cwd: root, stdio: 'inherit' });
  if (result.error) {
    console.error(`${testPath}: ${result.error.message}`);
    process.exit(1);
  }
  if (result.status !== 0) {
    console.error(`::error title=Test fehlgeschlagen::${testPath} (Exit ${result.status ?? 'Signal'})`);
    console.error(`${testPath} fehlgeschlagen (Exit ${result.status ?? 'Signal'}).`);
    process.exit(result.status ?? 1);
  }
}
console.log(`\nAlle ${tests.length} Testdateien erfolgreich.`);
