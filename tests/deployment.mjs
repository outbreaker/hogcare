import assert from 'node:assert/strict';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';
import { test } from 'node:test';

const workflow = readFileSync('.github/workflows/ci.yml', 'utf8');
const previewWorkflow = readFileSync('.github/workflows/deploy-pr.yml', 'utf8');

for (const jobName of ['deploy-pr']) {
  const job = previewWorkflow.match(new RegExp(`^  ${jobName}:\\n[\\s\\S]*?(?=^  \\S|$(?![\\s\\S]))`, 'm'))?.[0];
  assert.ok(job, `Missing ${jobName} job`);
  const settings = job.match(/      LFTP_SETTINGS: >-\n((?:        .*\n)+)/)?.[1].trim().replace(/\s*\n\s*/g, ' ');
  assert.ok(settings, 'Missing FTPS settings');
  const steps = [...job.matchAll(/^      - name: (.+)\n([\s\S]*?)(?=^      - |$(?![\s\S]))/gm)];
  function script(prefix) {
    const step = steps.find(([, name]) => name.startsWith(prefix));
    assert.ok(step, `Missing ${prefix} step`);
    const run = step[2].match(/        run: \|\n([\s\S]*)/)?.[1];
    assert.ok(run, `Missing ${prefix} script`);
    return run.replace(/^          /gm, '');
  }

  test(`${jobName}: configuration gates FTPS access`, () => {
    const directory = mkdtempSync(join(tmpdir(), 'hogcare-deploy-'));
    try {
      const output = join(directory, 'output');
      const env = {
        ...process.env,
        FTP_HOST: 'ftp.invalid', FTP_PASSWORD: 'test-only', FTP_USER: 'demo',
        FTP_TARGET_DIR: '/preview', PR_NUMBER: '60', HOGCARE_DEPLOY_ENABLED: 'true',
        GITHUB_OUTPUT: output,
      };
      for (const [changes, status, expected] of [
        [{}, 0, 'enabled=true\n'],
        [{ HOGCARE_DEPLOY_ENABLED: 'false' }, 0, ''],
        [{ FTP_PASSWORD: '' }, 1, ''],
        ...['/', '/./', '//', '/pr-60//', '/./pr-60'].map((FTP_TARGET_DIR) => [
          { FTP_TARGET_DIR }, 1, '',
        ]),
      ]) {
        writeFileSync(output, '');
        const result = spawnSync('bash', ['-e', '-c', script('Validate ')], {
          env: { ...env, ...changes }, encoding: 'utf8',
        });
        assert.equal(result.status, status, result.stderr);
        assert.equal(readFileSync(output, 'utf8'), expected);
      }
    } finally {
      rmSync(directory, { recursive: true });
    }
  });

  test(`${jobName}: FTPS commands require TLS and propagate client failures`, () => {
    const directory = mkdtempSync(join(tmpdir(), 'hogcare-ftps-'));
    try {
      const capture = join(directory, 'arguments');
      const env = {
        ...process.env,
        FTP_HOST: 'ftp.invalid', FTP_USER: 'demo', FTP_PASSWORD: 'test-only',
        FTP_TARGET_DIR: '/preview', PR_NUMBER: '60', LFTP_SETTINGS: settings,
        LFTP_CAPTURE: capture, LFTP_EXIT_CODE: '0',
      };
      const mock = 'lftp() { printf "%s\\0" "$@" > "$LFTP_CAPTURE"; return "$LFTP_EXIT_CODE"; }\n';
      for (const prefix of ['Check ', 'Deploy ']) {
        const run = script(prefix);
        const success = spawnSync('bash', ['-e', '-c', mock + run], { env, encoding: 'utf8' });
        assert.equal(success.status, 0, success.stderr);
        const args = readFileSync(capture, 'utf8').split('\0');
        assert.equal(args[2], 'ftp://ftp.invalid:21');
        const commands = args[4];
        for (const setting of [
          'cmd:fail-exit', 'ftp:ssl-force', 'ftp:ssl-protect-data', 'ssl:verify-certificate',
          'net:timeout 20', 'net:max-retries 1',
        ]) {
          assert.ok(commands.includes(`set ${setting}${setting.startsWith('net:') ? ';' : ' yes;'}`));
        }
        if (prefix === 'Check ') {
          assert.match(commands, /pwd;\s*ls;\s*cd "\/preview";/);
          assert.match(commands, /cls -1 > \/dev\/null;/);
          assert.doesNotMatch(commands, /mirror|rm -/);
        } else {
          assert.ok(commands.includes('mirror -R --delete dist-package "/preview/pr-60";'));
        }
        const failure = spawnSync('bash', ['-e', '-c', mock + run], {
          env: { ...env, LFTP_EXIT_CODE: '7' }, encoding: 'utf8',
        });
        assert.equal(failure.status, 7);
        assert.doesNotMatch(failure.stdout, /Preview: https:/);
      }
    } finally {
      rmSync(directory, { recursive: true });
    }
  });

  if (jobName === 'deploy-pr') {
    test('preview FTP root diagnostic reports target presence without listing filenames', () => {
      const run = script('Inspect ');
      const env = {
        ...process.env,
        FTP_HOST: 'ftp.invalid', FTP_USER: 'demo', FTP_PASSWORD: 'test-only',
        FTP_TARGET_DIR: '/preview/subdir', LFTP_SETTINGS: settings,
      };
      const mock = 'lftp() { printf "%s\\n" "$LFTP_LISTING"; return "$LFTP_EXIT_CODE"; }\n';
      for (const [listing, expected] of [['preview\nprivate-name', 'vorhanden.'], ['private-name', 'nicht gefunden.']]) {
        const result = spawnSync('bash', ['-e', '-c', mock + run], {
          env: { ...env, LFTP_LISTING: listing, LFTP_EXIT_CODE: '0' }, encoding: 'utf8',
        });
        assert.equal(result.status, 0, result.stderr);
        assert.ok(result.stdout.includes(expected));
        assert.doesNotMatch(result.stdout, /private-name/);
      }
      const failure = spawnSync('bash', ['-e', '-c', mock + run], {
        env: { ...env, LFTP_LISTING: '', LFTP_EXIT_CODE: '7' }, encoding: 'utf8',
      });
      assert.equal(failure.status, 7);
    });

    test('preview checks both the page and health API after uploading', () => {
      const run = script('Verify preview HTTP');
      const directory = mkdtempSync(join(tmpdir(), 'hogcare-http-'));
      try {
        const capture = join(directory, 'urls');
        const env = { ...process.env, PR_NUMBER: '60', CURL_CAPTURE: capture };
        const mock = `curl() {
          printf '%s\\n' "$*" >> "$CURL_CAPTURE"
          if [[ -n "\${CURL_FAIL_URL:-}" && "$*" == *"$CURL_FAIL_URL"* ]]; then return 22; fi
        }\n`;
        const success = spawnSync('bash', ['-e', '-c', mock + run], { env, encoding: 'utf8' });
        assert.equal(success.status, 0, success.stderr);
        assert.match(readFileSync(capture, 'utf8'), /https:\/\/hogcare\.test\.outbreaker\.org\/pr-60\//);
        assert.match(readFileSync(capture, 'utf8'), /https:\/\/hogcare\.test\.outbreaker\.org\/pr-60\/api\/health\.php/);
        const failure = spawnSync('bash', ['-e', '-c', mock + run], {
          env: { ...env, CURL_FAIL_URL: '/api/health.php' }, encoding: 'utf8',
        });
        assert.equal(failure.status, 22);
      } finally {
        rmSync(directory, { recursive: true });
      }
    });

    test('preview rejects linked files, database files, and runtime storage', () => {
      const run = script('Reject unsafe preview artifact');
      const directory = mkdtempSync(join(tmpdir(), 'hogcare-artifact-'));
      try {
        const artifact = join(directory, 'dist-package');
        mkdirSync(artifact);
        writeFileSync(join(artifact, 'index.html'), 'app');
        const valid = spawnSync('bash', ['-e', '-c', run], {
          cwd: directory, encoding: 'utf8',
        });
        assert.equal(valid.status, 0, valid.stderr);
        writeFileSync(join(directory, 'linked-target'), 'target');
        const rejectedFiles = [
          ['link', () => symlinkSync('../linked-target', join(artifact, 'link')), () => rmSync(join(artifact, 'link'))],
          ['database.sql', () => writeFileSync(join(artifact, 'database.sql'), 'schema'), () => rmSync(join(artifact, 'database.sql'))],
          ['db/schema.php', () => {
            mkdirSync(join(artifact, 'db'));
            writeFileSync(join(artifact, 'db/schema.php'), 'schema');
          }, () => rmSync(join(artifact, 'db'), { recursive: true })],
          ['uploads/file.jpg', () => {
            mkdirSync(join(artifact, 'uploads'));
            writeFileSync(join(artifact, 'uploads/file.jpg'), 'upload');
          }, () => rmSync(join(artifact, 'uploads'), { recursive: true })],
          ['storage/file.jpg', () => {
            mkdirSync(join(artifact, 'storage'));
            writeFileSync(join(artifact, 'storage/file.jpg'), 'storage');
          }, () => rmSync(join(artifact, 'storage'), { recursive: true })],
          ['attachments/file.pdf', () => {
            mkdirSync(join(artifact, 'attachments'));
            writeFileSync(join(artifact, 'attachments/file.pdf'), 'attachment');
          }, () => rmSync(join(artifact, 'attachments'), { recursive: true })],
        ];
        for (const [name, create, remove] of rejectedFiles) {
          create();
          const invalid = spawnSync('bash', ['-e', '-c', run], {
            cwd: directory, encoding: 'utf8',
          });
          assert.equal(invalid.status, 1, `${name} should be rejected`);
          remove();
        }
      } finally {
        rmSync(directory, { recursive: true });
      }
    });
  }
}

test('main deployment is disabled until release, migrations, and rollback are tested', () => {
  const job = workflow.match(/^  deploy:\n[\s\S]*?(?=^  \S|$(?![\s\S]))/m)?.[0];
  assert.ok(job, 'Missing deploy job');
  assert.match(job, /^    if: \$\{\{ false \}\}$/m);
  assert.match(job, /group: hogcare-main-deploy/);
  assert.match(job, /cancel-in-progress: false/);
  assert.doesNotMatch(job, /FTP_(?:HOST|PASSWORD|TARGET_DIR|USER)|mirror\s+-R|DB_(?:DATABASE|HOST|PASSWORD|USER)/);
  assert.match(previewWorkflow, /workflow_run:\n    workflows: \["CI and deployment"\]/);
  assert.doesNotMatch(workflow, /secrets\.(?:DB_|FTP_)/);
  assert.match(previewWorkflow, /workflow_run\.head_repository\.full_name == github\.repository/);
  assert.match(previewWorkflow, /actions\/download-artifact@v4/);
});

test('preview cleanup rejects noncanonical paths and bounds FTPS operations', () => {
  const cleanup = readFileSync('.github/workflows/cleanup-pr.yml', 'utf8');
  const step = cleanup.match(/^      - name: Delete only this PR preview via FTPS\n([\s\S]*?)(?=^      - |$(?![\s\S]))/m)?.[1];
  const run = step?.match(/        run: \|\n([\s\S]*)/)?.[1]?.replace(/^          /gm, '');
  assert.ok(run, 'Missing cleanup script');
  assert.match(cleanup, /pull_request_target:/);
  assert.doesNotMatch(cleanup, /pull_request:\n/);
  const env = {
    ...process.env, FTP_HOST: 'ftp.invalid', FTP_USER: 'demo', FTP_PASSWORD: 'test-only',
    FTP_TARGET_DIR: '/preview', PR_NUMBER: '60', HOGCARE_DEPLOY_ENABLED: 'true',
  };
  for (const FTP_TARGET_DIR of ['/', '/./', '//', '/pr-60//', '/./pr-60']) {
    const result = spawnSync('bash', ['-e', '-c', run], {
      env: { ...env, FTP_TARGET_DIR }, encoding: 'utf8',
    });
    assert.equal(result.status, 1, `${FTP_TARGET_DIR} should be rejected`);
  }
  const capture = join(mkdtempSync(join(tmpdir(), 'hogcare-cleanup-')), 'lftp');
  const mocks = `sudo() { return 0; }
lftp() { printf '%s\\n' "$*" > "$LFTP_CAPTURE"; }
`;
  const valid = spawnSync('bash', ['-e', '-c', mocks + run], {
    env: { ...env, LFTP_CAPTURE: capture }, encoding: 'utf8',
  });
  assert.equal(valid.status, 0, valid.stderr);
  const command = readFileSync(capture, 'utf8');
  assert.match(command, /net:timeout 20/);
  assert.match(command, /net:max-retries 1/);
  assert.match(command, /cd "\/preview"; rm -rf "pr-60"/);
  assert.match(cleanup, /timeout-minutes: 5/);
});


test('package excludes database artifacts and runtime storage from public tree', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hogcare-package-'));
  try {
    mkdirSync(join(directory, 'dist'), { recursive: true });
    mkdirSync(join(directory, 'public/api'), { recursive: true });
    mkdirSync(join(directory, 'public/uploads'), { recursive: true });
    mkdirSync(join(directory, 'public/storage'), { recursive: true });
    mkdirSync(join(directory, 'db'), { recursive: true });
    writeFileSync(join(directory, 'dist/index.html'), 'app');
    writeFileSync(join(directory, 'public/api/health.php'), 'health');
    writeFileSync(join(directory, 'public/uploads/runtime.txt'), 'upload');
    writeFileSync(join(directory, 'public/storage/runtime.txt'), 'storage');
    writeFileSync(join(directory, 'db/schema.sql'), 'schema');
    execFileSync('bash', [join(process.cwd(), 'scripts/package.sh')], { cwd: directory });
    assert.equal(existsSync(join(directory, 'dist-package/index.html')), true);
    assert.equal(existsSync(join(directory, 'dist-package/api/health.php')), true);
    assert.equal(existsSync(join(directory, 'dist-package/db')), false);
    assert.equal(existsSync(join(directory, 'dist-package/uploads')), false);
    assert.equal(existsSync(join(directory, 'dist-package/storage')), false);
  } finally {
    rmSync(directory, { recursive: true });
  }
});

test('local setup serves packaged app instead of public API directory', () => {
  const setup = readFileSync('docs/setup-und-deploy.md', 'utf8');
  assert.match(setup, /bash scripts\/package\.sh\nphp -S 127\.0\.0\.1:8080 -t dist-package/);
  assert.doesNotMatch(setup, /php -S 127\.0\.0\.1:8080 -t public/);
});

test('configuration names match active environments and no stale workflow templates remain', () => {
  const envExample = readFileSync('.env.example', 'utf8');
  assert.match(envExample, /^DB_DATABASE=/m);
  assert.doesNotMatch(envExample, /^DB_NAME=/m);
  assert.equal(existsSync('docs/workflows/ci.yml'), false);
  assert.equal(existsSync('docs/workflows/cleanup-pr.yml'), false);
  const architecture = readFileSync('docs/architektur-und-betrieb.md', 'utf8');
  assert.match(architecture, /PR-CI bekommt keine Deploy-Secrets/);
  assert.match(architecture, /pull_request_target/);
});

test('deployment documentation states production and shared-preview rollback limits', () => {
  const setup = readFileSync('docs/setup-und-deploy.md', 'utf8');
  assert.match(setup, /Main-Deploy ist zusätzlich im Workflow hart deaktiviert/);
  assert.match(setup, /keinen automatischen Produktions-Deploy.*keinen automatischen Produktions-Code- oder Datenbank-Rollback/);
  assert.match(setup, /Preview-Cleanup entfernt.*Test-DB und das gemeinsame Test-Storage werden nicht automatisch zurückgedreht/);
  assert.match(setup, /Issue #11 wird damit nicht geschlossen/);
});
