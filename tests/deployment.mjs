import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';
import { test } from 'node:test';

const workflow = readFileSync('.github/workflows/ci.yml', 'utf8');

for (const jobName of ['deploy-pr', 'deploy']) {
  const job = workflow.match(new RegExp(`^  ${jobName}:\\n[\\s\\S]*?(?=^  \\S|$(?![\\s\\S]))`, 'm'))?.[0];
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
        DB_DATABASE: 'demo', DB_HOST: 'db.invalid', DB_PASSWORD: 'test-only', DB_USER: 'demo',
        FTP_HOST: 'ftp.invalid', FTP_PASSWORD: 'test-only', FTP_USER: 'demo',
        FTP_TARGET_DIR: '/preview', PR_NUMBER: '60', HOGCARE_DEPLOY_ENABLED: 'true',
        GITHUB_OUTPUT: output,
      };
      for (const [changes, status, expected] of [
        [{}, 0, 'enabled=true\n'],
        [{ HOGCARE_DEPLOY_ENABLED: 'false' }, 0, ''],
        [{ FTP_PASSWORD: '' }, 1, ''],
        [{ FTP_TARGET_DIR: '/' }, 1, ''],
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
        ]) {
          assert.match(commands, new RegExp(`set ${setting} yes;`));
        }
        if (prefix === 'Check ') {
          assert.match(commands, /pwd;\s*ls;\s*cd \/preview;/);
          assert.doesNotMatch(commands, /cd "\/preview";/);
          assert.match(commands, /cls -1 > \/dev\/null;/);
          assert.doesNotMatch(commands, /mirror|rm -/);
        } else {
          const target = jobName === 'deploy-pr' ? '/preview/pr-60' : '/preview';
          assert.ok(commands.includes(`mirror -R --delete dist-package ${target};`));
          assert.ok(!commands.includes(`mirror -R --delete dist-package "${target}";`));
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
  }
}


test('package excludes database artifacts from public tree', () => {
  const packageScript = readFileSync('scripts/package.sh', 'utf8');
  assert.doesNotMatch(packageScript, /cp\s+-R\s+db\b/);
  assert.doesNotMatch(packageScript, /dist-package\/db/);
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
  assert.match(architecture, /PR-Cleanup prüft nur die vier FTP-Secrets/);
  assert.doesNotMatch(architecture, /Deploy und Cleanup prüfen außerdem/);
});
