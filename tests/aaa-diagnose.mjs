import { spawnSync } from 'node:child_process';
const suspects = [
  ['php', 'tests/permission-matrix.php'],
  ['php', 'tests/permissions-ui.php'],
  ['node', 'tests/permissions-view-ui.mjs'],
  ['node', 'tests/deployment.mjs'],
  ['node', 'tests/members-ui.mjs'],
  ['node', 'tests/statistics-settings-ui.mjs'],
  ['php', 'tests/roles.php'],
  ['node', 'tests/smoke.mjs'],
  ['node', 'tests/icon-buttons-ui.mjs'],
  ['node', 'tests/branding-admin-ui.mjs'],
  ['node', 'tests/audit-ui.mjs'],
  ['node', 'tests/export-ui.mjs'],
  ['node', 'tests/retention-ui.mjs'],
  ['node', 'tests/date-locale.mjs'],
  ['node', 'tests/form-sheet-ui.mjs'],
  ['node', 'tests/case-tabs-ui.mjs'],
];
let failed = 0;
for (const [cmd, file] of suspects) {
  const r = spawnSync(cmd === 'php' ? (process.env.PHP_BINARY || 'php') : process.execPath,
    file.endsWith('.mjs') && cmd === 'node' ? [file] : [file],
    { encoding: 'utf8', timeout: 120000 });
  const out = `${r.stdout ?? ''}\n${r.stderr ?? ''}`.trim().slice(-1500);
  console.log(`::error title=DIAG ${file} status=${r.status}::${Buffer.from(out).toString('base64')}`);
  if (r.status !== 0) failed++;
}
console.log(`diagnose failed=${failed}`);
process.exit(failed ? 1 : 0);
