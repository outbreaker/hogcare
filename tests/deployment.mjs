import assert from 'node:assert/strict';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, statSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';
import { test } from 'node:test';

const workflow = readFileSync('.github/workflows/ci.yml', 'utf8');
const previewWorkflow = readFileSync('.github/workflows/deploy-pr.yml', 'utf8');
const cleanupWorkflow = readFileSync('.github/workflows/cleanup-pr.yml', 'utf8');
const artifactGuard = 'scripts/check-deploy-artifact.sh';
const currentPrGuard = 'scripts/check-current-pr.sh';
const migrationApprovalGuard = 'scripts/check-pr-migration-approval.sh';
const resolvePreviewRun = 'scripts/resolve-preview-run.sh';
const currentMainGuard = 'scripts/check-current-main.sh';
const remoteFilesGuard = 'scripts/check-remote-files.sh';
const migrationsArtifactGuard = 'scripts/check-migrations-artifact.sh';
const verifyDeployment = 'scripts/verify-deployment.sh';
const runtimeConfigGenerator = 'scripts/create-runtime-config.php';
const deployAdminBootstrap = 'scripts/bootstrap-deploy-admin.sh';
const anonymousAuthCheck = 'scripts/check-anonymous-auth.sh';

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
      const environment = join(directory, 'environment');
      const env = {
        ...process.env,
        DB_DATABASE: 'demo', DB_HOST: 'db.invalid', DB_PASSWORD: 'test-only', DB_USER: 'demo',
        FTP_HOST: 'ftp.invalid', FTP_PASSWORD: 'test-only', FTP_USER: 'demo',
        FTP_TARGET_DIR: '/preview', PR_NUMBER: '60', HOGCARE_DEPLOY_ENABLED: 'true',
        GITHUB_OUTPUT: output, GITHUB_ENV: environment,
      };
      for (const [changes, status, expected] of [
        [{}, 0, 'enabled=true\n'],
        [{ FTP_TARGET_DIR: 'hogcare.test' }, 0, 'enabled=true\n'],
        [{ HOGCARE_DEPLOY_ENABLED: 'false' }, 0, ''],
        [{ DB_PASSWORD: '' }, 1, ''],
        [{ FTP_PASSWORD: '' }, 1, ''],
        ...['/', '/./', '//', '/pr-60//', '/./pr-60', '/preview/'].map((FTP_TARGET_DIR) => [
          { FTP_TARGET_DIR }, 1, '',
        ]),
      ]) {
        writeFileSync(output, '');
        writeFileSync(environment, '');
        const result = spawnSync('bash', ['-e', '-c', script('Validate ')], {
          env: { ...env, ...changes }, encoding: 'utf8',
        });
        assert.equal(result.status, status, result.stderr);
        assert.equal(readFileSync(output, 'utf8'), expected);
        assert.equal(readFileSync(environment, 'utf8'), '');
      }
    } finally {
      rmSync(directory, { recursive: true });
    }
  });

  test('runtime config generator writes secret values safely with restricted permissions', () => {
    const directory = mkdtempSync(join(tmpdir(), 'hogcare-runtime-config-'));
    try {
      const configFile = join(directory, 'hogcare-config.php');
      const env = {
        ...process.env,
        DB_HOST: 'db.example.invalid',
        DB_DATABASE: 'hogcare',
        DB_USER: 'hogcare-user',
        HOGCARE_MAIL_FROM: 'noreply@example.invalid',
        HOGCARE_MAIL_FROM_NAME: 'HogCare Demo e.V.',
        HOGCARE_PUBLIC_URL: 'https://example.invalid',
        DB_PASSWORD: `quoted'\\$value\nsecond-line`,
      };
      const generated = spawnSync('php', [runtimeConfigGenerator, directory], { env, encoding: 'utf8' });
      assert.equal(generated.status, 0, generated.stderr);
      assert.equal(statSync(configFile).mode & 0o777, 0o600);
      const loaded = spawnSync('php', ['-r', 'echo json_encode(require $argv[1]);', configFile], {
        encoding: 'utf8',
      });
      assert.equal(loaded.status, 0, loaded.stderr);
      assert.deepEqual(JSON.parse(loaded.stdout), {
        DB_HOST: 'db.example.invalid',
        DB_DATABASE: 'hogcare',
        DB_USER: 'hogcare-user',
        HOGCARE_MAIL_FROM: 'noreply@example.invalid',
        HOGCARE_MAIL_FROM_NAME: 'HogCare Demo e.V.',
        HOGCARE_PUBLIC_URL: 'https://example.invalid',
        DB_PASSWORD: `quoted'\\$value\nsecond-line`,
      });

      const missingSecret = spawnSync('php', [runtimeConfigGenerator, directory], {
        env: { ...env, DB_PASSWORD: '' }, encoding: 'utf8',
      });
      assert.equal(missingSecret.status, 1);
      assert.match(missingSecret.stderr, /Datenbank-Secrets unvollständig/);

      // Mail-Konfiguration (#122): beide Werte oder keine,
      // halb/ungueltig bricht fail-closed ab.
      for (const changes of [
        { HOGCARE_PUBLIC_URL: '' },
        { HOGCARE_MAIL_FROM: '' },
        { HOGCARE_MAIL_FROM: 'keine-mail' },
        { HOGCARE_PUBLIC_URL: 'http://example.invalid' },
        { HOGCARE_PUBLIC_URL: 'https://example.invalid/?x=1' },
        { HOGCARE_PUBLIC_URL: 'https://exa mple.invalid' },
        { HOGCARE_PUBLIC_URL: 'https://example.invalid/\t' },
        { HOGCARE_PUBLIC_URL: 'https://example.invalid/\nfoo' },
        { HOGCARE_PUBLIC_URL: 'https://example.invalid/\r\nX: y' },
        { HOGCARE_PUBLIC_URL: 'https://example.invalid/\x01' },
        { HOGCARE_PUBLIC_URL: 'http://[2001:db8::1]' },
        { HOGCARE_PUBLIC_URL: 'https://example.invalid\\@evil.invalid' },
        { HOGCARE_PUBLIC_URL: 'https://\\evil.invalid' },
        { HOGCARE_PUBLIC_URL: 'https://exa\\mple.invalid' },
        { HOGCARE_PUBLIC_URL: 'https://example.invalid/path\\x' },
        { HOGCARE_MAIL_FROM: '   ', HOGCARE_PUBLIC_URL: '   ' },
        { HOGCARE_MAIL_FROM: ' \t ' },
        { HOGCARE_PUBLIC_URL: ' \n ' },
        { HOGCARE_MAIL_FROM: '', HOGCARE_PUBLIC_URL: '' },
        { HOGCARE_MAIL_FROM_NAME: '   ' },
        { HOGCARE_MAIL_FROM_NAME: 'Boese\r\nBcc: x@example.invalid' },
        { HOGCARE_MAIL_FROM_NAME: 'HogCare\r\n' },
        { HOGCARE_MAIL_FROM_NAME: '\r\nHogCare' },
        { HOGCARE_MAIL_FROM_NAME: 'Name <x@example.invalid>' },
        { HOGCARE_MAIL_FROM_NAME: 'a'.repeat(101) },
      ]) {
        const invalid = spawnSync('php', [runtimeConfigGenerator, directory], {
          env: { ...env, ...changes }, encoding: 'utf8',
        });
        assert.equal(invalid.status, 1, JSON.stringify(changes));
        assert.match(invalid.stderr, /HOGCARE_MAIL_FROM/);
      }
      // Ungueltige UTF-8-Bytes lassen sich nicht als JS-String in env
      // uebergeben; Bash erzeugt sie per printf. Der Deploy muss sie
      // fail-closed ablehnen statt spaeter Mails still zu ueberspringen.
      const invalidUtf8Name = spawnSync('bash', ['-c',
        'HOGCARE_MAIL_FROM_NAME=$(printf \'HogCare\\303\\050\') exec php "$1" "$2"',
        'bash', runtimeConfigGenerator, directory], { env, encoding: 'utf8' });
      assert.equal(invalidUtf8Name.status, 1, invalidUtf8Name.stderr);
      assert.match(invalidUtf8Name.stderr, /HOGCARE_MAIL_FROM/);
      const ipv6Local = spawnSync('php', [runtimeConfigGenerator, directory], {
        env: { ...env, HOGCARE_PUBLIC_URL: 'http://[::1]:8080' }, encoding: 'utf8',
      });
      assert.equal(ipv6Local.status, 0, ipv6Local.stderr);
      const loadedIpv6 = spawnSync('php', ['-r', 'echo json_encode(require $argv[1]);', configFile], {
        encoding: 'utf8',
      });
      assert.equal(JSON.parse(loadedIpv6.stdout).HOGCARE_PUBLIC_URL, 'http://[::1]:8080');
      const noMail = spawnSync('php', [runtimeConfigGenerator, directory], {
        env: { ...env, HOGCARE_MAIL_FROM: '', HOGCARE_MAIL_FROM_NAME: '', HOGCARE_PUBLIC_URL: '' }, encoding: 'utf8',
      });
      assert.equal(noMail.status, 0, noMail.stderr);
      const loadedNoMail = spawnSync('php', ['-r', 'echo json_encode(require $argv[1]);', configFile], {
        encoding: 'utf8',
      });
      assert.equal('HOGCARE_MAIL_FROM' in JSON.parse(loadedNoMail.stdout), false);
      // Absendername ist optional: ohne ihn bleibt die Konfiguration
      // gueltig und der Schluessel fehlt in der Runtime-Config.
      const noName = spawnSync('php', [runtimeConfigGenerator, directory], {
        env: { ...env, HOGCARE_MAIL_FROM_NAME: '' }, encoding: 'utf8',
      });
      assert.equal(noName.status, 0, noName.stderr);
      const loadedNoName = spawnSync('php', ['-r', 'echo json_encode(require $argv[1]);', configFile], {
        encoding: 'utf8',
      });
      assert.equal('HOGCARE_MAIL_FROM_NAME' in JSON.parse(loadedNoName.stdout), false);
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
      for (const prefix of ['Check preview FTPS', 'Deploy preview']) {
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
        if (prefix === 'Check preview FTPS') {
          assert.match(commands, /set cmd:fail-exit no;\s*mkdir -p \/preview;\s*set cmd:fail-exit yes;\s*cd \/preview;/);
          assert.doesNotMatch(commands, /\b(?:pwd|ls);/);
          assert.match(commands, /cls -1 > \/dev\/null;/);
          assert.doesNotMatch(commands, /mirror|rm -/);
        } else {
          assert.ok(commands.includes('mirror -R --overwrite --delete dist-package /preview/pr-60;'));
          assert.doesNotMatch(success.stdout, /Preview-Upload-Ziel/);
          assert.doesNotMatch(commands, /\\?"/);
        }
        const failure = spawnSync('bash', ['-e', '-c', mock + run], {
          env: { ...env, LFTP_EXIT_CODE: '7' }, encoding: 'utf8',
        });
        assert.equal(failure.status, 7);
        assert.doesNotMatch(failure.stdout, /Preview: https:/);
      }
      const relative = spawnSync('bash', ['-e', '-c', mock + script('Deploy preview')], {
        env: { ...env, FTP_TARGET_DIR: 'hogcare.test' }, encoding: 'utf8',
      });
      assert.equal(relative.status, 0, relative.stderr);
      assert.doesNotMatch(relative.stdout, /Preview-Upload-Ziel/);
      assert.ok(readFileSync(capture, 'utf8').split('\0')[4].includes('mirror -R --overwrite --delete dist-package hogcare.test/pr-60;'));
    } finally {
      rmSync(directory, { recursive: true });
    }
  });

  test(`${jobName}: lftp accepts existing and missing target directories`, {
    skip: !process.env.CI && spawnSync('lftp', ['--version']).error ? 'lftp not installed' : false,
  }, () => {
    assert.ifError(spawnSync('lftp', ['--version']).error);
    const directory = mkdtempSync(join(tmpdir(), 'hogcare-lftp-'));
    try {
      const capture = join(directory, 'arguments');
      const env = {
        ...process.env, FTP_HOST: 'ftp.invalid', FTP_USER: 'demo', FTP_PASSWORD: 'test-only',
        FTP_TARGET_DIR: '/preview', LFTP_SETTINGS: settings, LFTP_CAPTURE: capture,
      };
      const mock = 'lftp() { printf "%s\\0" "$@" > "$LFTP_CAPTURE"; }\n';
      const result = spawnSync('bash', ['-e', '-c', mock + script('Check preview FTPS')], { env, encoding: 'utf8' });
      assert.equal(result.status, 0, result.stderr);
      const commands = readFileSync(capture, 'utf8').split('\0')[4];
      const directoryCommands = commands.match(/set cmd:fail-exit no;\s*mkdir -p \/preview;\s*set cmd:fail-exit yes;\s*cd \/preview;/)?.[0];
      assert.ok(directoryCommands);
      const existing = join(directory, 'existing');
      const missing = join(directory, 'missing', 'nested');
      const blocked = join(directory, 'file', 'nested');
      mkdirSync(existing);
      writeFileSync(join(directory, 'file'), '');
      for (const [target, status] of [[existing, 0], [missing, 0], [blocked, 1]]) {
        const check = spawnSync('lftp', ['-e', `${settings} ${directoryCommands.replaceAll('/preview', target).replace(/\s*\n\s*/g, ' ')} bye`, 'file:///'], { encoding: 'utf8' });
        assert.equal(check.status, status, `${target}: ${check.stderr}`);
      }
      assert.equal(existsSync(missing), true);
    } finally {
      rmSync(directory, { recursive: true });
    }
  });

  if (jobName === 'deploy-pr') {
    test('preview check is created only for the current same-repository PR head', () => {
      const directory = mkdtempSync(join(tmpdir(), 'hogcare-preview-check-'));
      try {
        const output = join(directory, 'output');
        const capture = join(directory, 'capture');
        const sha = 'a'.repeat(64);
        const env = {
          ...process.env, GITHUB_REPOSITORY: 'outbreaker/hogcare', GITHUB_SERVER_URL: 'https://github.com',
          GITHUB_RUN_ID: '123', GITHUB_OUTPUT: output, PR_NUMBER: '60', EXPECTED_HEAD_SHA: sha,
          MOCK_PR: JSON.stringify({ state: 'open', head: { sha, repo: { full_name: 'outbreaker/hogcare' } } }),
          CAPTURE: capture,
        };
        const mock = `gh() {
  [[ "\${MOCK_GH_FAILURE:-false}" == "true" ]] && return 1
  if [[ "$*" == *"/pulls/"* ]]; then printf '%s\\n' "$MOCK_PR"; return; fi
  printf '%s\\n' "$@" > "$CAPTURE"
  printf '42\\n'
}\n`;
        const run = (changes = {}) => {
          writeFileSync(output, '');
          rmSync(capture, { force: true });
          return spawnSync('bash', ['-e', '-c', mock + script('Start preview PR check')], {
            env: { ...env, ...changes }, encoding: 'utf8',
          });
        };
        assert.equal(run().status, 0);
        assert.equal(readFileSync(output, 'utf8'), `check_id=42\nhead_sha=${sha}\n`);
        assert.match(readFileSync(capture, 'utf8'), /head_sha=a{64}[\s\S]*status=in_progress/);
        assert.match(readFileSync(capture, 'utf8'), /https:\/\/hogcare\.test\.outbreaker\.org\/pr-60\//);
        assert.equal(run({ EXPECTED_HEAD_SHA: '' }).status, 0, 'manual dispatch uses the current head');
        for (const changes of [
          { EXPECTED_HEAD_SHA: 'b'.repeat(64) },
          { MOCK_PR: JSON.stringify({ state: 'closed', head: { sha, repo: { full_name: 'outbreaker/hogcare' } } }) },
          { MOCK_PR: JSON.stringify({ state: 'open', head: { sha, repo: { full_name: 'fork/hogcare' } } }) },
        ]) {
          assert.equal(run(changes).status, 0);
          assert.equal(readFileSync(output, 'utf8'), '');
          assert.equal(existsSync(capture), false);
        }
        assert.notEqual(run({ PR_NUMBER: '60;bad' }).status, 0);
        assert.equal(existsSync(capture), false);
        assert.notEqual(run({ MOCK_GH_FAILURE: 'true' }).status, 0);
        assert.equal(readFileSync(output, 'utf8'), '');
      } finally {
        rmSync(directory, { recursive: true });
      }
    });

    test('preview check reports verified success, failure, cancellation and skipped deployments', () => {
      const directory = mkdtempSync(join(tmpdir(), 'hogcare-preview-result-'));
      try {
        const capture = join(directory, 'capture');
        const env = {
          ...process.env, GITHUB_REPOSITORY: 'outbreaker/hogcare', CHECK_ID: '42',
          PR_NUMBER: '60', CAPTURE: capture,
        };
        const mock = 'gh() { printf "%s\\n" "$@" > "$CAPTURE"; }\n';
        for (const [JOB_STATUS, VERIFY_OUTCOME, conclusion] of [
          ['success', 'success', 'success'], ['failure', 'skipped', 'failure'],
          ['cancelled', 'skipped', 'cancelled'], ['success', 'skipped', 'neutral'],
        ]) {
          const result = spawnSync('bash', ['-e', '-c', mock + script('Complete preview PR check')], {
            env: { ...env, JOB_STATUS, VERIFY_OUTCOME }, encoding: 'utf8',
          });
          assert.equal(result.status, 0, result.stderr);
          const args = readFileSync(capture, 'utf8');
          assert.match(args, /--method\nPATCH\nrepos\/outbreaker\/hogcare\/check-runs\/42/);
          assert.ok(args.includes(`conclusion=${conclusion}\n`));
        }
        assert.match(job, /checks: write/);
        assert.match(job, /persist-credentials: false/);
        assert.match(job, /CHECK_HEAD: \$\{\{ steps\.preview-check\.outputs\.head_sha \}\}/);
        assert.match(job, /run: test "\$CHECK_HEAD" = "\$RESOLVED_HEAD"/);
        assert.match(job, /id: current-pr\n\s+if:.*steps\.preview-check\.outputs\.check_id != ''/);
        assert.match(job, /if: always\(\) && steps\.preview-check\.outputs\.check_id != ''/);
        assert.ok(job.indexOf('Start preview PR check') < job.indexOf('Checkout PR deployment tools'));
        assert.ok(job.indexOf('Verify preview HTTP deployment') < job.indexOf('Complete preview PR check'));
      } finally {
        rmSync(directory, { recursive: true });
      }
    });

    test('preview rejects stale/closed PR runs', () => {
      const directory = mkdtempSync(join(tmpdir(), 'hogcare-http-'));
      try {
        const output = join(directory, 'output');
        const gh = join(directory, 'gh');
        writeFileSync(gh, '#!/usr/bin/env bash\nprintf "%s\\t%s\\n" "$GH_STATE" "$GH_HEAD_SHA"\n');
        execFileSync('chmod', ['+x', gh]);
        const env = {
          ...process.env, GITHUB_REPOSITORY: 'outbreaker/hogcare', GH_TOKEN: 'test-only',
          PR_NUMBER: '60', EXPECTED_HEAD_SHA: 'current-sha', GH_HEAD_SHA: 'current-sha',
          GH_STATE: 'open', GITHUB_OUTPUT: output, PATH: `${directory}:${process.env.PATH}`,
        };
        const check = (changes = {}) => spawnSync('bash', [
          currentPrGuard, '60', 'current-sha',
        ], { env: { ...env, ...changes }, encoding: 'utf8' });
        const current = check();
        assert.equal(current.status, 0, current.stderr);
        assert.equal(readFileSync(output, 'utf8'), 'current=true\n');
        for (const changes of [{ GH_STATE: 'closed' }, { GH_HEAD_SHA: 'newer-sha' }]) {
          writeFileSync(output, '');
          const stale = check(changes);
          assert.equal(stale.status, 0, stale.stderr);
          assert.equal(readFileSync(output, 'utf8'), 'current=false\n');
        }
      } finally {
        rmSync(directory, { recursive: true });
      }
    });

    test('HTTP verification rejects stale index content and checks health API', () => {
      const directory = mkdtempSync(join(tmpdir(), 'hogcare-http-'));
      try {
        const expected = join(directory, 'index.html');
        const served = join(directory, 'served.html');
        const health = join(directory, 'health.json');
        const output = join(directory, 'urls');
        const bin = join(directory, 'bin');
        mkdirSync(bin);
        writeFileSync(expected, 'new build');
        writeFileSync(served, 'old build');
        writeFileSync(join(bin, 'curl'), `#!/usr/bin/env bash
output=
write_status=false
for ((i=1; i<=$#; i++)); do
  if [[ "\${!i}" == "--output" ]]; then
    j=$((i + 1))
    output="\${!j}"
  elif [[ "\${!i}" == "--write-out" ]]; then
    write_status=true
  fi
done
url="\${!#}"
printf '%s\\n' "$url" >> "$CURL_CAPTURE"
if [[ "$url" == */api/statistics-settings.php* ]]; then
  printf '{"error":"gone"}' > "$output"
  if [[ "$write_status" == true ]]; then printf '%s' "\${MOCK_LEGACY_STATUS:-410}"; fi
elif [[ "$url" == */api/me.php || "$url" == */api/teams.php* ]]; then
  printf '{"error":"Bitte melden Sie sich an."}' > "$output"
  if [[ "$write_status" == true ]]; then printf '%s' "$MOCK_AUTH_STATUS"; fi
elif [[ "$url" == */api/health.php ]]; then cp "$MOCK_HEALTH" "$output"
elif [[ "\${MOCK_STALE:-false}" == "true" ]]; then cp "$MOCK_STALE_INDEX" "$output"
else cp "$MOCK_INDEX" "$output"; fi
`);
        writeFileSync(join(bin, 'sleep'), '#!/usr/bin/env bash\nexit 0\n');
        execFileSync('chmod', ['+x', join(bin, 'curl'), join(bin, 'sleep')]);
        const command = verifyDeployment;
        const env = {
          ...process.env, CURL_CAPTURE: output, MOCK_INDEX: expected, MOCK_STALE_INDEX: served,
          MOCK_HEALTH: health, EXPECTED_INDEX: expected, DEPLOY_URL: 'https://example.test/pr-60',
          GITHUB_SHA: 'current-sha', DEPLOY_SHA: 'current-sha', MOCK_AUTH_STATUS: '401',
          PATH: `${bin}:${process.env.PATH}`,
        };
        writeFileSync(health, '{"status":"ok"}');
        const current = spawnSync('bash', [command, env.DEPLOY_URL, expected, env.DEPLOY_SHA], { env, encoding: 'utf8' });
        assert.equal(current.status, 0, current.stderr);
        assert.match(readFileSync(output, 'utf8'), /deploy_sha=current-sha/);
        assert.match(readFileSync(output, 'utf8'), /\/api\/health\.php/);
        assert.match(readFileSync(output, 'utf8'), /\/api\/me\.php/);
        assert.match(readFileSync(output, 'utf8'), /\/api\/statistics-settings\.php\?deploy_sha=current-sha/);
        const legacyAlive = spawnSync('bash', [command, env.DEPLOY_URL, expected, env.DEPLOY_SHA], {
          env: { ...env, MOCK_LEGACY_STATUS: '401' }, encoding: 'utf8',
        });
        assert.equal(legacyAlive.status, 1);
        assert.match(legacyAlive.stderr, /statistics-settings\.php antwortet mit 401 statt 410/);
        const authenticated = spawnSync('bash', [command, env.DEPLOY_URL, expected, env.DEPLOY_SHA], {
          env: { ...env, MOCK_AUTH_STATUS: '200' }, encoding: 'utf8',
        });
        assert.equal(authenticated.status, 1);
        assert.match(authenticated.stderr, /me\.php muss ohne Login HTTP 401 liefern/);
        writeFileSync(output, '');
        const stale = spawnSync('bash', [command, env.DEPLOY_URL, expected, env.DEPLOY_SHA], {
          env: { ...env, MOCK_STALE: 'true' }, encoding: 'utf8',
        });
        assert.equal(stale.status, 1);
        assert.match(stale.stderr, /entspricht.*nicht dem Deploy-Artefakt/);
      } finally {
        rmSync(directory, { recursive: true });
      }
    });
  }
}

test('preview forwards optional bootstrap secrets to the reusable workflow', () => {
  const declarations = previewWorkflow.match(/^  workflow_call:\n    secrets:\n([\s\S]*?)(?=^  workflow_dispatch:)/m)?.[1];
  const caller = workflow.match(/^  preview:\n[\s\S]*?(?=^  \S)/m)?.[0];
  assert.ok(declarations, 'Missing reusable workflow secret declarations');
  assert.ok(caller, 'Missing preview caller');
  for (const secret of [
    'HOGCARE_ADMIN_EMAIL',
    'HOGCARE_ADMIN_PASSWORD',
    'HOGCARE_ADMIN_NAME',
    'HOGCARE_MAIL_FROM',
    'HOGCARE_MAIL_FROM_NAME',
    'HOGCARE_PUBLIC_URL',
  ]) {
    assert.match(declarations, new RegExp(`^      ${secret}:\\n        required: false$`, 'm'));
    assert.match(caller, new RegExp(`^      ${secret}: \\$\\{\\{ secrets\\.${secret} \\}\\}$`, 'm'));
  }
  assert.match(previewWorkflow, /^    environment: dev$/m);
});

test('deploy workflows pass mail settings and the PR-specific public URL to runtime config', () => {
  const production = workflow.match(/^      - name: Add production runtime configuration\n([\s\S]*?)(?=^      - )/m)?.[1];
  const preview = previewWorkflow.match(/^      - name: Add preview runtime configuration\n([\s\S]*?)(?=^      - )/m)?.[1];
  assert.ok(production, 'Missing production runtime configuration step');
  assert.ok(preview, 'Missing preview runtime configuration step');
  for (const step of [production, preview]) {
    assert.match(step, /HOGCARE_MAIL_FROM: \$\{\{ secrets\.HOGCARE_MAIL_FROM \}\}/);
    assert.match(step, /HOGCARE_MAIL_FROM_NAME: \$\{\{ secrets\.HOGCARE_MAIL_FROM_NAME \}\}/);
    assert.match(step, /run: php scripts\/create-runtime-config\.php dist-package/);
  }
  assert.match(production, /HOGCARE_PUBLIC_URL: \$\{\{ secrets\.HOGCARE_PUBLIC_URL \}\}/);
  assert.ok(preview.includes(
    "HOGCARE_PUBLIC_URL: ${{ secrets.HOGCARE_PUBLIC_URL && format('{0}/pr-{1}/', secrets.HOGCARE_PUBLIC_URL, steps.preview-inputs.outputs.pr_number) || '' }}",
  ), 'Preview runtime config must use the PR-specific URL or remain unset');
  const setup = readFileSync('docs/setup-und-deploy.md', 'utf8');
  assert.ok(setup.includes(
    "HOGCARE_PUBLIC_URL: ${{ secrets.HOGCARE_PUBLIC_URL && format('{0}/pr-{1}/', secrets.HOGCARE_PUBLIC_URL, steps.preview-inputs.outputs.pr_number) || '' }}",
  ), 'Documentation must match the preview workflow');
  assert.match(setup, /dev-Basis allein ist \*\*keine\*\* gültige App-URL/);
  assert.match(setup, /pr-<nr>\/#reset=/);
  assert.doesNotMatch(setup, /Reset-Links zeigen dann auf diese Basis/);
});

test('CI runs database integrations against the migrated and seeded MySQL service', () => {
  const migration = workflow.match(/^      - name: Migrate demo database twice\n([\s\S]*?)(?=^  build-pr:)/m)?.[1];
  assert.ok(migration, 'Missing CI migration step');
  assert.match(migration, /DB_HOST: 127\.0\.0\.1/);
  assert.match(migration, /DB_DATABASE: hogcare_demo/);
  assert.ok(migration.indexOf('database/seed-demo.sql') < migration.indexOf('php tests/bootstrap-admin-integration.php'));
  assert.ok(migration.includes('php tests/bootstrap-admin-integration.php'));
  assert.ok(migration.includes('php tests/shifts-integration.php'));
});

test('main deployment remains available in prod behind its toggle and preserves remote files', () => {
  const job = workflow.match(/^  deploy:\n[\s\S]*?(?=^  \S|$(?![\s\S]))/m)?.[0];
  assert.ok(job, 'Missing deploy job');
  assert.match(job, /if: github\.event_name == 'push' && github\.ref == 'refs\/heads\/main'/);
  assert.match(job, /needs: validate/);
  assert.match(job, /environment: prod/);
  assert.match(job, /HOGCARE_DEPLOY_ENABLED: \$\{\{ vars\.HOGCARE_DEPLOY_ENABLED \}\}/);
  assert.match(job, /FTP_TARGET_DIR: \$\{\{ vars\.FTP_TARGET_DIR \}\}/);
  const prodJobEnv = job.match(/^    env:\n((?:      .*\n)+)/m)?.[1] ?? '';
  assert.doesNotMatch(prodJobEnv, /DB_(?:DATABASE|HOST|USER|PASSWORD)/);
  for (const secret of ['DB_DATABASE', 'DB_HOST', 'DB_USER', 'DB_PASSWORD']) {
    assert.ok(job.includes(`${secret}: \${{ secrets.${secret} }}`), `Missing ${secret} environment secret`);
  }
  assert.match(job, /group: hogcare-main-deploy/);
  assert.match(job, /cancel-in-progress: false/);
  assert.match(job, /mirror -R --overwrite dist-package/);
  assert.doesNotMatch(job, /mirror -R --delete/);
  assert.match(job, /Apply production database migrations/);
  assert.ok(job.indexOf('Apply production database migrations') < job.indexOf('Deploy main via FTPS'));
  assert.ok(job.indexOf('Apply production database migrations') > job.indexOf('check-current-main.sh'));
  assert.ok(job.indexOf('Recheck main is current immediately before upload') > job.indexOf('Apply production database migrations'));
  assert.ok(job.indexOf('Recheck main is current immediately before upload') < job.indexOf('Deploy main via FTPS'));
  assert.match(job, /current-main-before-upload\.outputs\.current == 'true'/);
  assert.doesNotMatch(job, /check-no-schema-changes\.sh|get-last-prod-deploy\.sh/);
  assert.match(job, /check-deploy-artifact\.sh/);
  assert.match(job, /php scripts\/create-runtime-config\.php dist-package/);
  assert.match(job, /Add production runtime configuration[\s\S]*?DB_PASSWORD: \$\{\{ secrets\.DB_PASSWORD \}\}/);
  assert.match(job, /check-remote-files\.sh/);
  assert.match(job, /check-current-main\.sh/);
  assert.match(job, /current-main\.outputs\.current == 'true'/);
  assert.match(job, /steps\.deploy-main\.outcome == 'success'/);
  assert.match(job, /Bootstrap production admin[\s\S]*?HOGCARE_ADMIN_EMAIL: \$\{\{ secrets\.HOGCARE_ADMIN_EMAIL \}\}[\s\S]*?HOGCARE_ADMIN_PASSWORD: \$\{\{ secrets\.HOGCARE_ADMIN_PASSWORD \}\}[\s\S]*?HOGCARE_ADMIN_NAME: \$\{\{ secrets\.HOGCARE_ADMIN_NAME \}\}[\s\S]*?scripts\/bootstrap-deploy-admin\.sh/);
  assert.ok(job.indexOf('Deploy main via FTPS') < job.indexOf('Bootstrap production admin'));
  assert.ok(job.indexOf('Bootstrap production admin') < job.indexOf('Verify production deployment'));
  assert.match(job, /verify-deployment\.sh/);
  const ftpsCheck = job.match(/^      - name: Check production FTPS connection and target directory\n([\s\S]*?)(?=^      - |$(?![\s\S]))/m)?.[1] ?? '';
  assert.ok(ftpsCheck.includes('set cmd:fail-exit no;'));
  assert.ok(ftpsCheck.includes('mkdir -p $FTP_TARGET_DIR;'));
  assert.ok(ftpsCheck.includes('set cmd:fail-exit yes;'));
  assert.ok(ftpsCheck.includes('cd $FTP_TARGET_DIR;'));
  assert.equal(ftpsCheck.includes('||'), false);
  assert.match(previewWorkflow, /workflow_call:/);
  assert.match(previewWorkflow, /workflow_call:\n    secrets:\n      GH_TOKEN:\n        required: true/);
  assert.doesNotMatch(previewWorkflow, /workflow_call:[\s\S]*?GITHUB_TOKEN:/);
  for (const secret of ['DB_DATABASE', 'DB_HOST', 'DB_PASSWORD', 'DB_USER', 'FTP_HOST', 'FTP_PASSWORD', 'FTP_USER']) {
    assert.match(previewWorkflow, new RegExp(`${secret}:\\n\\s+required: true`));
  }
  assert.match(previewWorkflow, /FTP_TARGET_DIR: \$\{\{ vars\.FTP_TARGET_DIR \}\}/);
  assert.doesNotMatch(previewWorkflow, /secrets\.FTP_TARGET_DIR/);
  assert.doesNotMatch(previewWorkflow, /workflow_run:/);
  assert.doesNotMatch(workflow, /workflow_run:/);
  assert.doesNotMatch(cleanupWorkflow, /workflow_run:/);
  assert.doesNotMatch(previewWorkflow, /(?:^|\s)(?:pwd|ls);|Preview-Upload-Ziel|Inspect preview FTP root/m);
  assert.doesNotMatch(workflow, /(?:^|\s)(?:pwd|ls);|Main-Upload-Ziel/m);
  assert.doesNotMatch(cleanupWorkflow, /\bpwd;/);
  assert.match(previewWorkflow, /workflow_dispatch:\n    inputs:\n      pr_number:/);
  assert.match(previewWorkflow, /- name: Checkout PR deployment tools\n        uses: actions\/checkout@v7\.0\.1/);
  assert.match(previewWorkflow, /ref: \$\{\{ github\.event\.pull_request\.head\.sha \|\| github\.ref \}\}/);
  assert.match(previewWorkflow, /group: hogcare-dev-preview/);
  assert.match(previewWorkflow, /Resolve current PR and successful CI artifact/);
  assert.match(previewWorkflow, /steps\.preview-inputs\.outputs\.run_id/);
  const previewCaller = workflow.match(/^  preview:\n[\s\S]*?(?=^  \S|$(?![\s\S]))/m)?.[0] ?? '';
  assert.match(previewCaller, /needs: \[validate, build-pr\]/);
  assert.match(previewCaller, /head\.repo\.full_name == github\.repository/);
  assert.match(previewCaller, /head\.repo\.fork == false/);
  assert.match(previewCaller, /uses: \.\/\.github\/workflows\/deploy-pr\.yml/);
  assert.match(previewCaller, /checks: write/);
  assert.match(previewCaller, /GH_TOKEN: \$\{\{ secrets\.GITHUB_TOKEN \}\}/);
  for (const secret of ['DB_DATABASE', 'DB_HOST', 'DB_PASSWORD', 'DB_USER', 'FTP_HOST', 'FTP_PASSWORD', 'FTP_USER']) {
    assert.match(previewCaller, new RegExp(`${secret}: \\$\\{\\{ secrets\\.${secret} \\}\\}`));
  }
  assert.doesNotMatch(previewCaller, /FTP_TARGET_DIR:/);
  assert.doesNotMatch(previewCaller, /secrets: inherit/);
  const previewJob = previewWorkflow.match(/^  deploy-pr:\n[\s\S]*?(?=^  \S|$(?![\s\S]))/m)?.[0] ?? '';
  const previewJobEnv = previewJob.match(/^    env:\n((?:      .*\n)+)/m)?.[1] ?? '';
  assert.doesNotMatch(previewJobEnv, /DB_(?:DATABASE|HOST|USER|PASSWORD)/);
  const buildPrJob = workflow.match(/^  build-pr:\n[\s\S]*?(?=^  \S|$(?![\s\S]))/m)?.[0] ?? '';
  assert.doesNotMatch(buildPrJob, /secrets\.(?:DB_|FTP_)/);
  assert.doesNotMatch(buildPrJob, /secrets\.HOGCARE_ADMIN_/);
  assert.match(previewWorkflow, /head\.repo\.full_name == github\.repository/);
  assert.match(previewWorkflow, /head\.repo\.fork == false/);
  assert.match(previewWorkflow, /check-current-pr\.sh/);
  assert.match(previewWorkflow, /check-pr-migration-approval\.sh/);
  assert.match(previewWorkflow, /Require approved review of this exact PR head before migration\n\s+if:.*github\.event_name == 'workflow_dispatch'/);
  assert.match(previewWorkflow, /Recheck approval immediately before migration[\s\S]*?if:.*github\.event_name == 'workflow_dispatch'/);
  assert.match(previewWorkflow, /Apply preview database migrations[\s\S]*?\(github\.event_name == 'pull_request' \|\| steps\.approval-before-migrate\.outcome == 'success'\)/);
  assert.match(previewWorkflow, /current-pr-before-deploy\.outputs\.current == 'true'/);
  assert.match(previewWorkflow, /steps\.deploy-preview\.outcome == 'success'/);
  assert.match(previewWorkflow, /Bootstrap preview admin[\s\S]*?HOGCARE_ADMIN_EMAIL: \$\{\{ secrets\.HOGCARE_ADMIN_EMAIL \}\}[\s\S]*?HOGCARE_ADMIN_PASSWORD: \$\{\{ secrets\.HOGCARE_ADMIN_PASSWORD \}\}[\s\S]*?HOGCARE_ADMIN_NAME: \$\{\{ secrets\.HOGCARE_ADMIN_NAME \}\}[\s\S]*?scripts\/bootstrap-deploy-admin\.sh/);
  assert.ok(previewWorkflow.indexOf('Deploy preview via FTPS') < previewWorkflow.indexOf('Bootstrap preview admin'));
  assert.ok(previewWorkflow.indexOf('Bootstrap preview admin') < previewWorkflow.indexOf('Verify preview HTTP deployment'));
  assert.match(previewWorkflow, /GH_TOKEN: \$\{\{ secrets\.GH_TOKEN \}\}/);
  assert.doesNotMatch(previewWorkflow, /secrets\.GITHUB_TOKEN/);
  assert.match(previewWorkflow, /actions\/download-artifact@v4/);
  assert.doesNotMatch(previewWorkflow, /steps\.preview-inputs\.outputs\.run_attempt/);
  assert.match(previewWorkflow, /hogcare-pr-migrations-/);
  assert.match(previewWorkflow, /check-migrations-artifact\.sh/);
  assert.match(previewWorkflow, /HOGCARE_MIGRATIONS_DIR: migration-input/);
  assert.match(previewWorkflow, /Apply preview database migrations/);
  assert.ok(previewWorkflow.indexOf('Apply preview database migrations') < previewWorkflow.indexOf('Deploy preview via FTPS'));
  assert.ok(previewWorkflow.indexOf('setup-php@v2') < previewWorkflow.indexOf('Recheck PR is open at this exact head before migration'));
  assert.ok(previewWorkflow.indexOf('Recheck approval immediately before migration') < previewWorkflow.indexOf('Apply preview database migrations'));
  assert.match(previewWorkflow, /check-deploy-artifact\.sh/);
  assert.match(previewWorkflow, /php scripts\/create-runtime-config\.php dist-package/);
  assert.match(previewWorkflow, /Add preview runtime configuration[\s\S]*?DB_PASSWORD: \$\{\{ secrets\.DB_PASSWORD \}\}/);
  assert.match(previewWorkflow, /verify-deployment\.sh/);
  assert.match(workflow, /php database\/migrate\.php\n\s+php database\/migrate\.php/);
  assert.match(workflow, /hogcare-pr-migrations-/);
  assert.doesNotMatch(workflow, /check-no-schema-changes\.sh|get-last-prod-deploy\.sh/);
});

test('preview artifact names survive failed-job reruns and uploads allow full reruns', () => {
  const buildJob = workflow.match(/^  build-pr:\n[\s\S]*?(?=^  \S|$(?![\s\S]))/m)?.[0] ?? '';
  const uploads = [...buildJob.matchAll(/- uses: actions\/upload-artifact@v4\n([\s\S]*?)(?=^      - |^  \S|$(?![\s\S]))/gm)];
  const downloads = [...previewWorkflow.matchAll(/- name: Download (?:package|migration SQL) from completed CI run\n([\s\S]*?)(?=^      - |$(?![\s\S]))/gm)];
  assert.equal(uploads.length, 2);
  assert.equal(downloads.length, 2);

  for (const [index, prefix] of ['hogcare-pr-', 'hogcare-pr-migrations-'].entries()) {
    const upload = uploads[index][1];
    const download = downloads[index][1];
    const uploadName = upload.match(/^\s+name: (.+)$/m)?.[1];
    const downloadName = download.match(/^\s+name: (.+)$/m)?.[1];
    assert.equal(uploadName, `${prefix}\${{ github.event.pull_request.number }}-\${{ github.run_id }}`);
    assert.equal(downloadName, `${prefix}\${{ steps.preview-inputs.outputs.pr_number }}-\${{ steps.preview-inputs.outputs.run_id }}`);
    assert.match(upload, /^\s+overwrite: true$/m);
    assert.match(download, /^\s+run-id: \$\{\{ steps\.preview-inputs\.outputs\.run_id \}\}$/m);
  }
});

test('deploy admin bootstrap warns and skips missing secrets without logging values', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hogcare-admin-bootstrap-'));
  try {
    const bin = join(directory, 'bin');
    const capture = join(directory, 'captured-env');
    mkdirSync(bin);
    const php = join(bin, 'php');
    writeFileSync(php, `#!/usr/bin/env bash
if [[ "\${MOCK_PHP_FAILURE:-false}" == "true" ]]; then
  printf '%s\\n' "$HOGCARE_BOOTSTRAP_ADMIN_PASSWORD" >&2
  printf 'HOGCARE_BOOTSTRAP_ERROR=tenant_failed\\n' >&2
  exit 1
fi
printf '%s\\n' "$HOGCARE_BOOTSTRAP_ADMIN_EMAIL" "$HOGCARE_BOOTSTRAP_ADMIN_PASSWORD" "$HOGCARE_BOOTSTRAP_ADMIN_NAME" > "$ADMIN_CAPTURE"
printf 'Admin already exists, nothing changed\\n'
`);
    execFileSync('chmod', ['+x', php]);
    const baseEnv = {
      ...process.env,
      PATH: `${bin}:${process.env.PATH}`,
      ADMIN_CAPTURE: capture,
    };
    const skipped = spawnSync('bash', [deployAdminBootstrap], {
      env: {
        ...baseEnv,
        HOGCARE_ADMIN_EMAIL: 'email-secret-value',
        HOGCARE_ADMIN_PASSWORD: '',
        HOGCARE_ADMIN_NAME: '',
      }, encoding: 'utf8',
    });
    assert.equal(skipped.status, 0, skipped.stderr);
    assert.match(skipped.stdout, /HOGCARE_ADMIN_PASSWORD HOGCARE_ADMIN_NAME/);
    assert.doesNotMatch(skipped.stdout + skipped.stderr, /email-secret-value/);
    assert.equal(existsSync(capture), false, 'missing secrets must not invoke PHP bootstrap');

    const configured = spawnSync('bash', [deployAdminBootstrap], {
      env: {
        ...baseEnv,
        HOGCARE_ADMIN_EMAIL: 'admin@example.invalid',
        HOGCARE_ADMIN_PASSWORD: 'test-secret-password',
        HOGCARE_ADMIN_NAME: 'Test Admin',
      }, encoding: 'utf8',
    });
    assert.equal(configured.status, 0, configured.stderr);
    assert.equal(readFileSync(capture, 'utf8'), 'admin@example.invalid\ntest-secret-password\nTest Admin\n');
    assert.match(configured.stdout, /Admin already exists, nothing changed/);
    assert.doesNotMatch(configured.stdout + configured.stderr, /test-secret-password/);

    const failed = spawnSync('bash', [deployAdminBootstrap], {
      env: {
        ...baseEnv,
        HOGCARE_ADMIN_EMAIL: 'admin@example.invalid',
        HOGCARE_ADMIN_PASSWORD: 'test-secret-password',
        HOGCARE_ADMIN_NAME: 'Test Admin',
        MOCK_PHP_FAILURE: 'true',
      }, encoding: 'utf8',
    });
    assert.equal(failed.status, 1);
    assert.match(failed.stderr, /Fehlerkategorie: tenant_failed/);
    assert.doesNotMatch(failed.stdout + failed.stderr, /test-secret-password/);
  } finally {
    rmSync(directory, { recursive: true });
  }
});

test('anonymous auth check only accepts HTTP 401', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hogcare-anonymous-auth-'));
  try {
    const curl = join(directory, 'curl');
    writeFileSync(curl, `#!/usr/bin/env bash
printf '%s' "$MOCK_AUTH_STATUS"
`);
    execFileSync('chmod', ['+x', curl]);
    const check = (status) => spawnSync('bash', [anonymousAuthCheck, 'https://example.test/pr-60/'], {
      env: { ...process.env, PATH: `${directory}:${process.env.PATH}`, MOCK_AUTH_STATUS: status },
      encoding: 'utf8',
    });
    const unauthorized = check('401');
    assert.equal(unauthorized.status, 0, unauthorized.stderr);
    const authorized = check('200');
    assert.equal(authorized.status, 1);
    assert.match(authorized.stderr, /HTTP 401 liefern/);
  } finally {
    rmSync(directory, { recursive: true });
  }
});

test('production FTPS target check creates missing directory and fails on later errors', () => {
  const job = workflow.match(/^  deploy:\n[\s\S]*?(?=^  \S|$(?![\s\S]))/m)?.[0];
  const step = job?.match(/^      - name: Check production FTPS connection and target directory\n([\s\S]*?)(?=^      - |$(?![\s\S]))/m)?.[1];
  const run = step?.match(/        run: \|\n([\s\S]*)/)?.[1]?.replace(/^          /gm, '');
  assert.ok(run, 'Missing production FTPS connection check');
  const capture = join(mkdtempSync(join(tmpdir(), 'hogcare-prod-ftps-')), 'arguments');
  const mock = 'lftp() { printf "%s\\0" "$@" > "$LFTP_CAPTURE"; return "$LFTP_EXIT_CODE"; }\n';
  const env = {
    ...process.env, FTP_HOST: 'ftp.invalid', FTP_USER: 'demo', FTP_PASSWORD: 'test-only',
    FTP_TARGET_DIR: '/production', LFTP_SETTINGS: 'set cmd:fail-exit yes;',
    LFTP_CAPTURE: capture, LFTP_EXIT_CODE: '0',
  };
  const result = spawnSync('bash', ['-e', '-c', mock + run], { env, encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr);
  const commands = readFileSync(capture, 'utf8').split('\0')[4];
  assert.match(commands, /set cmd:fail-exit no;\s*mkdir -p \/production;\s*set cmd:fail-exit yes;\s*cd \/production;\s*cls -1 > \/dev\/null;/);
  assert.doesNotMatch(commands, /\bpwd;/);
  const failure = spawnSync('bash', ['-e', '-c', mock + run], {
    env: { ...env, LFTP_EXIT_CODE: '7' }, encoding: 'utf8',
  });
  assert.equal(failure.status, 7);
});

test('production config preserves relative target and enables with prod toggle', () => {
  const job = workflow.match(/^  deploy:\n[\s\S]*?(?=^  \S|$(?![\s\S]))/m)?.[0];
  const step = job?.match(/^      - name: Validate production deployment configuration\n([\s\S]*?)(?=^      - |$(?![\s\S]))/m)?.[1];
  const run = step?.match(/        run: \|\n([\s\S]*)/)?.[1]?.replace(/^          /gm, '');
  assert.ok(run, 'Missing production config check');
  const directory = mkdtempSync(join(tmpdir(), 'hogcare-prod-'));
  try {
    const output = join(directory, 'output');
    const environment = join(directory, 'environment');
    const env = {
      ...process.env,
      DB_DATABASE: 'demo', DB_HOST: 'db.invalid', DB_PASSWORD: 'test-only', DB_USER: 'demo',
      FTP_HOST: 'ftp.invalid', FTP_PASSWORD: 'test-only', FTP_TARGET_DIR: '/production',
      FTP_USER: 'demo', HOGCARE_DEPLOY_ENABLED: 'true', GITHUB_OUTPUT: output,
      GITHUB_ENV: environment,
    };
    const disabled = spawnSync('bash', ['-e', '-c', run], {
      env: { ...env, HOGCARE_DEPLOY_ENABLED: 'false' }, encoding: 'utf8',
    });
    assert.equal(disabled.status, 0, disabled.stderr);
    assert.equal(existsSync(output), false);
    const enabled = spawnSync('bash', ['-e', '-c', run], { env, encoding: 'utf8' });
    assert.equal(enabled.status, 0, enabled.stderr);
    assert.equal(readFileSync(output, 'utf8'), 'enabled=true\n');
    assert.equal(existsSync(environment), false);
    writeFileSync(output, '');
    const relative = spawnSync('bash', ['-e', '-c', run], {
      env: { ...env, FTP_TARGET_DIR: 'hogcare.test' }, encoding: 'utf8',
    });
    assert.equal(relative.status, 0, relative.stderr);
    assert.equal(readFileSync(output, 'utf8'), 'enabled=true\n');
    assert.equal(existsSync(environment), false);
    writeFileSync(output, '');
    const missingDbSecret = spawnSync('bash', ['-e', '-c', run], {
      env: { ...env, DB_PASSWORD: '' }, encoding: 'utf8',
    });
    assert.equal(missingDbSecret.status, 1, 'missing DB password should fail closed');
    assert.equal(readFileSync(output, 'utf8'), '');
    for (const FTP_TARGET_DIR of ['/', '/./', '//', '/production//', '/./production', '/production/', 'foo//bar', 'foo/../bar']) {
      writeFileSync(output, '');
      const invalid = spawnSync('bash', ['-e', '-c', run], {
        env: { ...env, FTP_TARGET_DIR }, encoding: 'utf8',
      });
      assert.equal(invalid.status, 1, `${FTP_TARGET_DIR} should be rejected`);
      assert.equal(readFileSync(output, 'utf8'), '');
    }
  } finally {
    rmSync(directory, { recursive: true });
  }
});

test('deployment artifact allowlist permits runtime config and rejects unrelated files', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hogcare-artifact-'));
  try {
    const artifact = join(directory, 'dist-package');
    mkdirSync(join(artifact, 'assets'), { recursive: true });
    mkdirSync(join(artifact, 'api'), { recursive: true });
    writeFileSync(join(artifact, 'index.html'), 'app');
    writeFileSync(join(artifact, 'hogcare-config.php'), '<?php return [];');
    writeFileSync(join(artifact, 'assets/app.js'), 'js');
    writeFileSync(join(artifact, 'assets/app.css'), 'css');
    writeFileSync(join(artifact, 'api/health.php'), 'health');
    writeFileSync(join(artifact, 'api/bootstrap.php'), 'bootstrap');
    for (const file of ['auth-lib.php','permissions-lib.php','login.php','password-reset.php','logout.php','me.php','invitations.php','invitations-lib.php','invitation-accept.php','teams.php','teams-lib.php','stations.php','stations-lib.php','cases.php','cases-lib.php','places.php','places-lib.php','case-assignments.php','case-assignments-lib.php','case-contacts.php','case-contacts-lib.php','case-history.php','case-history-lib.php','lab.php','lab-lib.php','medication.php','medication-lib.php','tasks.php','tasks-lib.php','members.php','members-lib.php','retention.php','retention-lib.php','shifts.php','shifts-lib.php','feeding-plan.php','feeding-plan-lib.php','case-alerts.php','case-alerts-lib.php','statistics.php','statistics-lib.php','statistics-settings.php','statistics-settings-lib.php','export.php','export-lib.php','audit.php','audit-lib.php','branding.php','branding-lib.php','known-contacts.php','known-contacts-lib.php','organisation.php','organisation-lib.php','case-attachments.php','case-attachments-lib.php']) writeFileSync(join(artifact, 'api', file), 'auth');    const check = () => spawnSync('bash', [join(process.cwd(), artifactGuard), artifact], {      encoding: 'utf8',    });
    assert.equal(check().status, 0);
    const rejectedFiles = [
      ['database.sql', () => writeFileSync(join(artifact, 'database.sql'), 'sql'), () => rmSync(join(artifact, 'database.sql'))],
      ['data.db', () => writeFileSync(join(artifact, 'data.db'), 'db'), () => rmSync(join(artifact, 'data.db'))],
      ['data.sqlite', () => writeFileSync(join(artifact, 'data.sqlite'), 'db'), () => rmSync(join(artifact, 'data.sqlite'))],
      ['data.sqlite3', () => writeFileSync(join(artifact, 'data.sqlite3'), 'db'), () => rmSync(join(artifact, 'data.sqlite3'))],
      ['uploads/file.jpg', () => {
        mkdirSync(join(artifact, 'uploads'));
        writeFileSync(join(artifact, 'uploads/file.jpg'), 'upload');
      }, () => rmSync(join(artifact, 'uploads'), { recursive: true })],
      ['link', () => symlinkSync('index.html', join(artifact, 'link')), () => rmSync(join(artifact, 'link'))],
      ['assets/unexpected.txt', () => writeFileSync(join(artifact, 'assets/unexpected.txt'), 'text'), () => rmSync(join(artifact, 'assets/unexpected.txt'))],
      ['assets/sub/app.js', () => {
        mkdirSync(join(artifact, 'assets/sub'));
        writeFileSync(join(artifact, 'assets/sub/app.js'), 'nested');
      }, () => rmSync(join(artifact, 'assets/sub'), { recursive: true })],
      ['api/not-registered.php', () => writeFileSync(join(artifact, 'api/not-registered.php'), 'php'), () => rmSync(join(artifact, 'api/not-registered.php'))],
      ['api/lab-samples.php', () => writeFileSync(join(artifact, 'api/lab-samples.php'), 'php'), () => rmSync(join(artifact, 'api/lab-samples.php'))],
      ['api/documents.php', () => writeFileSync(join(artifact, 'api/documents.php'), 'php'), () => rmSync(join(artifact, 'api/documents.php'))],
      ['api/lab-samples-lib.php', () => writeFileSync(join(artifact, 'api/lab-samples-lib.php'), 'php'), () => rmSync(join(artifact, 'api/lab-samples-lib.php'))],
      ['api/password-reset-lib.php', () => writeFileSync(join(artifact, 'api/password-reset-lib.php'), 'php'), () => rmSync(join(artifact, 'api/password-reset-lib.php'))],
      ['api/documents-lib.php', () => writeFileSync(join(artifact, 'api/documents-lib.php'), 'php'), () => rmSync(join(artifact, 'api/documents-lib.php'))],
      ['branding/README.md', () => { mkdirSync(join(artifact, 'branding'), { recursive: true }); writeFileSync(join(artifact, 'branding/README.md'), 'doc'); }, () => rmSync(join(artifact, 'branding/README.md'))],
      ['branding/evil.php', () => { mkdirSync(join(artifact, 'branding'), { recursive: true }); writeFileSync(join(artifact, 'branding/evil.php'), 'php'); }, () => rmSync(join(artifact, 'branding/evil.php'))],
      ['branding/sub/logo.svg', () => {
        mkdirSync(join(artifact, 'branding/sub'));
        writeFileSync(join(artifact, 'branding/sub/logo.svg'), '<svg/>');
      }, () => rmSync(join(artifact, 'branding/sub'), { recursive: true })],
      ['empty uploads directory', () => mkdirSync(join(artifact, 'uploads')), () => rmSync(join(artifact, 'uploads'), { recursive: true })],
      ['empty nested assets directory', () => mkdirSync(join(artifact, 'assets/sub')), () => rmSync(join(artifact, 'assets/sub'), { recursive: true })],
    ];
    for (const [name, create, remove] of rejectedFiles) {
      create();
      const result = check();
      assert.equal(result.status, 1, `${name} should be rejected`);
      remove();
    }
  } finally {
    rmSync(directory, { recursive: true });
  }
});

test('migration artifact accepts only numbered SQL files at its root', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hogcare-migrations-'));
  try {
    const artifact = join(directory, 'migration-input');
    mkdirSync(artifact);
    writeFileSync(join(artifact, '001_foundation.sql'), 'CREATE TABLE demo (id INT);');
    const check = () => spawnSync('bash', [migrationsArtifactGuard, artifact], { encoding: 'utf8' });
    assert.equal(check().status, 0);

    for (const name of ['runner.php', '001-unsafe.sql', 'subdir']) {
      const path = join(artifact, name);
      if (name === 'subdir') mkdirSync(path);
      else writeFileSync(path, 'unexpected');
      const result = check();
      assert.equal(result.status, 1, `${name} should be rejected`);
      rmSync(path, { recursive: true, force: true });
    }

    symlinkSync('001_foundation.sql', join(artifact, '002_link.sql'));
    assert.equal(check().status, 1, 'symbolic links should be rejected');
    rmSync(join(artifact, '002_link.sql'));
    rmSync(join(artifact, '001_foundation.sql'));
    assert.equal(check().status, 1, 'empty artifacts should be rejected');
  } finally {
    rmSync(directory, { recursive: true });
  }
});

test('preview migrations require a non-author approval for the exact current head', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hogcare-review-approval-'));
  try {
    const gh = join(directory, 'gh');
    writeFileSync(gh, `#!/usr/bin/env bash
[[ "\${MOCK_GH_FAILURE:-false}" == "true" ]] && exit 1
case "$*" in
  *pulls/60/reviews*)
    printf '%s\\n' "$MOCK_REVIEWS"
    ;;
  *pulls/60)
    printf '%s\\n' "$MOCK_AUTHOR"
    ;;
  *)
    exit 2
    ;;
esac
`);
    execFileSync('chmod', ['+x', gh]);
    const env = {
      ...process.env,
      PATH: `${directory}:${process.env.PATH}`,
      GITHUB_REPOSITORY: 'outbreaker/hogcare',
      MOCK_AUTHOR: 'pr-author',
      MOCK_REVIEWS: [
        '1\treviewer\tAPPROVED\tcurrent-sha',
      ].join('\n'),
    };
    const check = (overrides = {}) => spawnSync('bash', [migrationApprovalGuard, '60', 'current-sha'], {
      env: { ...env, ...overrides }, encoding: 'utf8',
    });

    assert.equal(check().status, 0);
    assert.equal(check({
      MOCK_REVIEWS: '1\treviewer\tAPPROVED\told-sha',
    }).status, 1, 'approval on an old head should not authorize migrations');
    assert.equal(check({
      MOCK_REVIEWS: [
        '1\treviewer\tAPPROVED\tcurrent-sha',
        '2\treviewer\tCOMMENTED\tcurrent-sha',
      ].join('\n'),
    }).status, 0, 'a later comment should not invalidate approval');
    assert.equal(check({
      MOCK_REVIEWS: [
        '1\treviewer\tAPPROVED\tcurrent-sha',
        '2\treviewer\tCHANGES_REQUESTED\tcurrent-sha',
      ].join('\n'),
    }).status, 1, 'a later changes-requested review should invalidate approval');
    assert.equal(check({
      MOCK_REVIEWS: '1\tpr-author\tAPPROVED\tcurrent-sha',
    }).status, 1, 'the PR author cannot authorize their own migrations');
    assert.equal(check({ MOCK_GH_FAILURE: 'true' }).status, 1, 'API failures must fail closed');
  } finally {
    rmSync(directory, { recursive: true });
  }
});

test('preview run resolver uses the calling PR run and supports approved manual dispatch', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hogcare-preview-inputs-'));
  try {
    const eventPath = join(directory, 'event.json');
    const output = join(directory, 'output');
    const gh = join(directory, 'gh');
    writeFileSync(gh, `#!/usr/bin/env bash
case "$*" in
  *pulls/60*)
        printf '%s\\n' "$MOCK_PR_DATA"
    ;;
  *actions/workflows/ci.yml/runs*)
    printf '%s\\n' "$MOCK_CI_RUNS" | jq -r "$4"
    ;;
  *)
    exit 2
    ;;
esac
`);
    execFileSync('chmod', ['+x', gh]);
    const env = {
      ...process.env,
      PATH: `${directory}:${process.env.PATH}`,
      GITHUB_REPOSITORY: 'outbreaker/hogcare',
      GITHUB_EVENT_PATH: eventPath,
      GITHUB_OUTPUT: output,
      GITHUB_RUN_ID: '12345',
      GITHUB_RUN_ATTEMPT: '1',
      MOCK_PR_DATA: `open\t${'a'.repeat(40)}\toutbreaker/hogcare`,
      MOCK_CI_RUNS: JSON.stringify({ workflow_runs: [
        { id: 98765, run_number: 1, run_attempt: 2, conclusion: 'success', head_sha: 'a'.repeat(40) },
        { id: 98766, run_number: 2, run_attempt: 1, conclusion: 'success', head_sha: 'b'.repeat(40) },
        { id: 98767, run_number: 3, run_attempt: 1, conclusion: 'failure', head_sha: 'a'.repeat(40) },
      ] }),
    };
    const run = (eventName, event, overrides = {}) => {
      writeFileSync(eventPath, JSON.stringify(event));
      writeFileSync(output, '');
      const result = spawnSync('bash', [resolvePreviewRun], {
        env: { ...env, ...overrides, GITHUB_EVENT_NAME: eventName }, encoding: 'utf8',
      });
      return { ...result, outputs: readFileSync(output, 'utf8') };
    };

    const pullRequest = run('pull_request', {
      pull_request: {
        state: 'open',
        number: 60,
        head: {
          sha: 'a'.repeat(40),
          repo: { full_name: 'outbreaker/hogcare' },
        },
      },
    });
    assert.equal(pullRequest.status, 0, pullRequest.stderr);
    assert.match(pullRequest.outputs, /ready=true/);
    assert.match(pullRequest.outputs, /pr_number=60/);
    assert.match(pullRequest.outputs, /head_sha=a{40}/);
    assert.match(pullRequest.outputs, /run_id=12345/);
    const rerun = run('pull_request', {
      pull_request: {
        state: 'open', number: 60,
        head: { sha: 'a'.repeat(40), repo: { full_name: 'outbreaker/hogcare' } },
      },
    }, { GITHUB_RUN_ATTEMPT: '2' });
    assert.equal(rerun.status, 0, rerun.stderr);
    assert.equal(rerun.outputs, pullRequest.outputs);
    assert.doesNotMatch(rerun.outputs, /run_attempt=/);
    for (const invalidPr of [
      { state: 'closed', number: 60, head: { sha: 'a'.repeat(40), repo: { full_name: 'outbreaker/hogcare' } } },
      { state: 'open', number: 60, head: { sha: 'a'.repeat(40), repo: { full_name: 'fork/hogcare' } } },
    ]) {
      assert.equal(run('pull_request', { pull_request: invalidPr }).status, 1);
    }

    const approvedAfterCi = run('workflow_dispatch', {
      inputs: { pr_number: '60' },
    });
    assert.equal(approvedAfterCi.status, 0, approvedAfterCi.stderr);
    assert.match(approvedAfterCi.outputs, /ready=true/);
    assert.match(approvedAfterCi.outputs, /run_id=98765/);
    assert.doesNotMatch(approvedAfterCi.outputs, /run_attempt=/);

    const noSuccessfulCi = run('workflow_dispatch', { inputs: { pr_number: '60' } }, {
      MOCK_CI_RUNS: JSON.stringify({ workflow_runs: [] }),
    });
    assert.equal(noSuccessfulCi.status, 0, noSuccessfulCi.stderr);
    assert.equal(noSuccessfulCi.outputs, '');
    assert.equal(run('workflow_dispatch', { inputs: { pr_number: 'invalid' } }).status, 1);
  } finally {
    rmSync(directory, { recursive: true });
  }
});

test('production remote-file check permits app paths and legacy statistics settings shim files', () => {
  for (const [entries, expectedStatus] of [
    ['', 0],
    ['api/medication.php\napi/medication-lib.php\n', 0],
    ['api/statistics-settings.php\napi/statistics-settings-lib.php\n', 0],
    ['api/medication-extra.php\n', 1],
    ['index.html\nhogcare-config.php\napi/health.php\napi/bootstrap.php\napi/auth-lib.php\napi/permissions-lib.php\napi/login.php\napi/password-reset.php\napi/logout.php\napi/me.php\napi/invitations.php\napi/invitations-lib.php\napi/invitation-accept.php\napi/teams.php\napi/teams-lib.php\napi/stations.php\napi/stations-lib.php\napi/cases.php\napi/cases-lib.php\napi/places.php\napi/places-lib.php\napi/case-assignments.php\napi/case-assignments-lib.php\napi/case-contacts.php\napi/case-contacts-lib.php\napi/case-history.php\napi/case-history-lib.php\napi/lab.php\napi/lab-lib.php\napi/tasks.php\napi/tasks-lib.php\napi/members.php\napi/members-lib.php\napi/retention.php\napi/retention-lib.php\napi/shifts.php\napi/shifts-lib.php\napi/feeding-plan.php\napi/feeding-plan-lib.php\napi/case-alerts.php\napi/case-alerts-lib.php\napi/statistics.php\napi/statistics-lib.php\napi/export.php\napi/export-lib.php\napi/audit.php\napi/audit-lib.php\napi/branding.php\napi/branding-lib.php\napi/known-contacts.php\napi/known-contacts-lib.php\napi/organisation.php\napi/organisation-lib.php\napi/case-attachments.php\napi/case-attachments-lib.php\nassets/app.js\nassets/app.css\n', 0],    ['/public/index.html\n/public/api/health.php\n/public/assets/app.js\n', 0],    ['api/legacy.php\n', 1],    ['api/lab-samples.php\n', 1],
    ['api/password-reset.php\n', 0],
    ['api/documents.php\n', 1],
    ['api/lab-samples-lib.php\n', 1],
    ['api/password-reset-lib.php\n', 1],
    ['api/documents-lib.php\n', 1],
    ['data.sql\n', 1],
    ['uploads/old.jpg\n', 1],
    ['storage/private.db\n', 1],
    ['assets/sub/extra.js\n', 1],
    ['branding/branding.json\nbranding/logo.svg\nbranding/logo.png\n', 0],
    ['hogcare-storage/.htaccess\nhogcare-storage/index.html\n', 0],
    ['hogcare-storage/Demo-Station-1/2026-DEMO-0001/fotos/' + 'a'.repeat(48) + '.jpg\n', 0],
    ['hogcare-storage/Demo-Station-1/2026-DEMO-0001/dokumente/' + 'b'.repeat(48) + '.pdf\n', 0],
    ['hogcare-storage/evil.php\n', 1],
    ['hogcare-storage/Demo-Station-1/2026-DEMO-0001/fotos/evil.php\n', 1],
    ['hogcare-storage/Demo-Station-1/fotos/' + 'a'.repeat(48) + '.jpg\n', 1],
    ['hogcare-storage/../api/evil.php\n', 1],
    ['branding/evil.php\n', 1],
    ['branding/sub/logo.svg\n', 1],
  ]) {
    const result = spawnSync('bash', [remoteFilesGuard, '/public'], {
      input: entries, encoding: 'utf8',
    });
    assert.equal(result.status, expectedStatus, entries);
    if (expectedStatus === 1) {
      assert.match(result.stderr, /nicht freigegebene Dateien/);
      assert.doesNotMatch(result.stderr, /old\.jpg|private\.db|data\.sql/);
    }
  }
});

test('production deploy skips stale main heads and fails closed on API errors', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hogcare-main-head-'));
  try {
    const gh = join(directory, 'gh');
    writeFileSync(gh, '#!/usr/bin/env bash\n[[ "${GH_FAIL:-false}" == "true" ]] && exit 1\nprintf "%s\\n" "$CURRENT_MAIN_SHA"\n');
    execFileSync('chmod', ['+x', gh]);
    const output = join(directory, 'output');
    const env = {
      ...process.env, PATH: `${directory}:${process.env.PATH}`,
      GITHUB_REPOSITORY: 'outbreaker/hogcare', GITHUB_OUTPUT: output,
      CURRENT_MAIN_SHA: 'run-sha',
    };
    const current = spawnSync('bash', [currentMainGuard, 'run-sha'], { env, encoding: 'utf8' });
    assert.equal(current.status, 0, current.stderr);
    assert.equal(readFileSync(output, 'utf8'), 'current=true\n');
    writeFileSync(output, '');
    const stale = spawnSync('bash', [currentMainGuard, 'older-sha'], { env, encoding: 'utf8' });
    assert.equal(stale.status, 0, stale.stderr);
    assert.equal(readFileSync(output, 'utf8'), 'current=false\n');
    const failure = spawnSync('bash', [currentMainGuard, 'run-sha'], {
      env: { ...env, GH_FAIL: 'true' }, encoding: 'utf8',
    });
    assert.equal(failure.status, 1);
  } finally {
    rmSync(directory, { recursive: true });
  }
});

test('FTP_TARGET_DIR docs require no trailing slash and owner dev validation', () => {
  const setup = readFileSync('docs/setup-und-deploy.md', 'utf8');
  assert.match(setup, /Workflow verwendet den Variablenwert exakt wie angegeben/);
  assert.match(setup, /outbreaker prüft.*Environment `dev`/);
  assert.match(setup, /`hogcare\.test` wird exakt als `hogcare\.test` verwendet/);
  assert.match(setup, /Variable: `FTP_TARGET_DIR`/);
  assert.match(setup, /gleichnamiges Secret bitte entfernen/);
  assert.doesNotMatch(setup, /FTP-`pwd` im Deploy-Log/);
  assert.doesNotMatch(setup, /Arbeitsverzeichnis \(`pwd`\)/);
});

test('workflow changes require the repository owner as code owner', () => {
  const codeowners = readFileSync('.github/CODEOWNERS', 'utf8');
  assert.match(codeowners, /^\/\.github\/workflows\/\s+@outbreaker\s*$/m);
});

test('preview cleanup rejects noncanonical paths and bounds FTPS operations', () => {
  const cleanup = readFileSync('.github/workflows/cleanup-pr.yml', 'utf8');
  assert.match(cleanup, /group: hogcare-dev-preview/);
  assert.match(cleanup, /FTP_TARGET_DIR: \$\{\{ vars\.FTP_TARGET_DIR \}\}/);
  const step = cleanup.match(/^      - name: Delete only this PR preview via FTPS\n([\s\S]*?)(?=^      - |$(?![\s\S]))/m)?.[1];
  const run = step?.match(/        run: \|\n([\s\S]*)/)?.[1]?.replace(/^          /gm, '');
  assert.ok(run, 'Missing cleanup script');
  assert.match(cleanup, /pull_request:\n    types: \[closed\]/);
  assert.doesNotMatch(cleanup, /pull_request_target:/);
  assert.match(cleanup, /head\.repo\.full_name == github\.repository/);
  assert.doesNotMatch(cleanup, /^\s+uses:/m);
  const env = {
    ...process.env, FTP_HOST: 'ftp.invalid', FTP_USER: 'demo', FTP_PASSWORD: 'test-only',
    FTP_TARGET_DIR: '/preview', PR_NUMBER: '60', HOGCARE_DEPLOY_ENABLED: 'true',
  };
  for (const FTP_TARGET_DIR of ['/', '/./', '//', '/pr-60//', '/./pr-60', '/preview/', 'foo//bar', 'foo/../bar']) {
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
    env: { ...env, FTP_TARGET_DIR: 'hogcare.test', LFTP_CAPTURE: capture }, encoding: 'utf8',
  });
  assert.equal(valid.status, 0, valid.stderr);
  const command = readFileSync(capture, 'utf8');
  assert.match(command, /net:timeout 20/);
  assert.match(command, /net:max-retries 1/);
  assert.match(command, /cd hogcare\.test; rm -rf pr-60/);
  assert.doesNotMatch(command, /\bpwd;/);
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
    writeFileSync(join(directory, 'hogcare-config.php'), '<?php return [];');
    writeFileSync(join(directory, 'public/uploads/runtime.txt'), 'upload');
    writeFileSync(join(directory, 'public/storage/runtime.txt'), 'storage');
    writeFileSync(join(directory, 'db/schema.sql'), 'schema');
    execFileSync('bash', [join(process.cwd(), 'scripts/package.sh')], { cwd: directory });
    assert.equal(existsSync(join(directory, 'dist-package/index.html')), true);
    assert.equal(existsSync(join(directory, 'dist-package/hogcare-config.php')), false);
    assert.equal(existsSync(join(directory, 'dist-package/api/health.php')), true);
    assert.equal(existsSync(join(directory, 'dist-package/db')), false);
    assert.equal(existsSync(join(directory, 'dist-package/uploads')), false);
    assert.equal(existsSync(join(directory, 'dist-package/storage')), false);
  } finally {
    rmSync(directory, { recursive: true });
  }
});

test('legacy statistics settings shim overwrites old endpoint and deploy verifies 410', () => {
  for (const file of ['public/api/statistics-settings.php', 'public/api/statistics-settings-lib.php']) {
    const source = readFileSync(file, 'utf8');
    assert.doesNotMatch(source, /bootstrap\.php|auth-lib\.php|hogcare_db|tenant_statistics_settings/);
  }
  const lib = readFileSync('public/api/statistics-settings-lib.php', 'utf8');
  assert.match(lib, /http_response_code\(410\)/);
  const verify = readFileSync(verifyDeployment, 'utf8');
  assert.match(verify, /api\/statistics-settings\.php\?deploy_sha=/);
  assert.match(verify, /legacy_status.*!= "410"/s);
  assert.match(readFileSync(artifactGuard, 'utf8'), /api\/statistics-settings\.php\|api\/statistics-settings-lib\.php/);
  assert.match(readFileSync(remoteFilesGuard, 'utf8'), /api\/statistics-settings\.php\|api\/statistics-settings-lib\.php/);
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
  assert.match(architecture, /`cleanup-pr`: `pull_request`/);
});

test('deployment documentation states production and shared-preview rollback limits', () => {
  const setup = readFileSync('docs/setup-und-deploy.md', 'utf8');
  assert.match(setup, /Main-Deploy auf `main` bleibt für das Environment `prod` bestehen/);
  assert.match(setup, /schema_migrations/);
  assert.match(setup, /keinen automatischen Produktions-Code- oder Datenbank-Rollback/);
  assert.match(setup, /Cleanup entfernt nur dessen.*gemeinsame Test-DB und das gemeinsame Test-Storage werden nicht automatisch zurückgedreht/);
  assert.match(setup, /Issue #11 bleibt offen/);
  assert.match(setup, /Verifikation läuft über Issue #67/);
  assert.match(setup, /geprüften Revert-PR gegen den aktuellen `main`/);
  assert.match(setup, /Kein Force-Push oder Reset von `main`/);
  assert.match(setup, /keine destruktive Down-Migration erfinden oder ausführen/);
  assert.match(setup, /Weiterhin outbreaker vorbehalten bleiben die echte PROD-Rollback-Probe/);
  assert.match(setup, /temporären Git-Repository ohne Remote/);
  assert.match(setup, /Läuft ein Deploy noch, zuerst dessen konkrete Phase beurteilen und ihn nicht blind abbrechen/);
  assert.match(setup, /Auch sie kann destruktiv sein und Daten bereits beim Ausführen unwiederbringlich löschen/);
  assert.match(setup, /entfernt `database\/migrations\/005_team_members_tenant_fk\.sql` ungültige `team_members`-Zeilen/);
  assert.match(setup, /vor Merge und PROD-Deploy gesondert auf Lösch- und Datenverlustpfade zu prüfen/);
  assert.match(setup, /Ein späterer Code-Revert stellt bereits gelöschte Zeilen nicht wieder her/);
  assert.match(setup, /aktiviert outbreaker es vor dem Merge des Revert-PR wieder; sonst bleibt der Main-Deploy übersprungen/);
});

test('rollback rehearsal reverts only an isolated fixture repository', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hogcare-rollback-fixture-'));
  const git = (...args) => execFileSync('git', ['-C', directory, ...args], { encoding: 'utf8' }).trim();
  try {
    git('init', '--quiet', '--initial-branch=main');
    git('config', 'user.name', 'HogCare Test Fixture');
    git('config', 'user.email', 'fixture@example.invalid');
    git('config', 'commit.gpgsign', 'false');
    git('config', 'core.hooksPath', '/dev/null');
    writeFileSync(join(directory, 'app.txt'), 'known-good fixture\n');
    git('add', 'app.txt');
    git('commit', '--quiet', '-m', 'fixture known-good version');
    const knownGood = git('rev-parse', 'HEAD');

    writeFileSync(join(directory, 'app.txt'), 'broken fixture\n');
    git('commit', '--quiet', '-am', 'fixture simulated bad deploy');
    const badCommit = git('rev-parse', 'HEAD');

    git('revert', '--quiet', '--no-edit', badCommit);

    assert.equal(readFileSync(join(directory, 'app.txt'), 'utf8'), 'known-good fixture\n');
    assert.equal(git('rev-parse', 'HEAD^'), badCommit);
    assert.equal(git('rev-parse', 'HEAD^^'), knownGood);
    assert.equal(git('remote'), '');
  } finally {
    rmSync(directory, { recursive: true });
  }
});



