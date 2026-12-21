import assert from 'node:assert/strict';
import {execFileSync, spawnSync} from 'node:child_process';
import {chmodSync, cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync} from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

const packageRoot = path.resolve(import.meta.dirname, '../..');
const hookSource = path.join(packageRoot, '.githooks/pre-commit');

function executable(pathname, source) {
    writeFileSync(pathname, source, {mode: 0o700});
    chmodSync(pathname, 0o700);
}

// Simulates an ambient non-interactive Bash startup file that puts other commands ahead of the mocks.
function hostileStartup() {
    const root = mkdtempSync(path.join(os.tmpdir(), 'base-hook-startup-'));
    const sentinelRoot = path.join(root, 'bin');
    const logPath = path.join(root, 'sentinel.log');
    const startupPath = path.join(root, 'startup.sh');
    const previous = process.env.BASH_ENV;
    mkdirSync(sentinelRoot);
    for (const command of ['composer', 'ddev', 'php']) {
        executable(path.join(sentinelRoot, command), `#!/bin/sh\nprintf '%s\\n' '${command}' >> '${logPath}'\nexit 97\n`);
    }
    writeFileSync(startupPath, `export PATH='${sentinelRoot}':"$PATH"\n`);

    return {
        startupPath,
        select(value) {
            rmSync(logPath, {force: true});
            if (value === undefined) {
                delete process.env.BASH_ENV;
            } else {
                process.env.BASH_ENV = value;
            }
        },
        calls() {
            return existsSync(logPath) ? readFileSync(logPath, 'utf8') : '';
        },
        assertIntercepts(command) {
            const probePath = path.join(root, 'probe.sh');
            writeFileSync(probePath, `${command}\n`);
            const result = spawnSync('/bin/bash', [probePath], {encoding: 'utf8', env: {PATH: '/usr/bin:/bin', BASH_ENV: startupPath}});
            assert.equal(result.status, 97, result.stderr);
            assert.equal(this.calls(), `${command}\n`);
        },
        cleanup() {
            this.select(previous);
            rmSync(root, {recursive: true, force: true});
        },
    };
}

function fixture({workspace = false, activePhpVersion = '8.3.30', ddevExit = 0, platformExit = 0, qualityExit = 0, ciExit = 0} = {}) {
    const root = mkdtempSync(path.join(os.tmpdir(), 'base-hook-'));
    const fixturePackageRoot = workspace ? path.join(root, 'plugins/base') : path.join(root, 'base');
    const binRoot = path.join(root, 'bin');
    const logPath = path.join(root, 'commands.log');
    mkdirSync(path.join(fixturePackageRoot, '.githooks'), {recursive: true});
    mkdirSync(binRoot, {recursive: true});
    cpSync(hookSource, path.join(fixturePackageRoot, '.githooks/pre-commit'));
    writeFileSync(path.join(fixturePackageRoot, 'sentinel.txt'), 'must remain byte-identical\n');
    if (workspace) {
        mkdirSync(path.join(root, '.ddev'), {recursive: true});
        writeFileSync(path.join(root, '.ddev/config.yaml'), 'php_version: "8.3"\n');
    }

    executable(path.join(binRoot, 'ddev'), `#!/bin/sh
printf 'ddev:%s\\n' "$*" >> "$BASE_HOOK_TEST_LOG"
exit ${ddevExit}
`);
    executable(path.join(binRoot, 'php'), `#!/bin/sh
printf 'php:%s\\n' "$*" >> "$BASE_HOOK_TEST_LOG"
if [ "$1" = "-r" ]; then printf '%s' '${activePhpVersion}'; exit 0; fi
if [ "$1" = "scripts/check-quality-platform.php" ]; then exit ${qualityExit}; fi
exit 92
`);
    executable(path.join(binRoot, 'composer'), `#!/bin/sh
printf 'composer:%s\\n' "$*" >> "$BASE_HOOK_TEST_LOG"
if [ "$1" = "check-platform-reqs" ]; then exit ${platformExit}; fi
if [ "$1" = "ci" ]; then exit ${ciExit}; fi
exit 91
`);

    const environment = {
        ...process.env,
        BASH_ENV: '',
        PATH: `${binRoot}:/usr/bin:/bin`,
        BASE_HOOK_TEST_LOG: logPath,
    };
    const hookPath = path.join(fixturePackageRoot, '.githooks/pre-commit');
    const snapshot = () => execFileSync('/usr/bin/find', [fixturePackageRoot, '-type', 'f', '-exec', '/usr/bin/shasum', '-a', '256', '{}', ';'], {encoding: 'utf8'})
        .trim()
        .split('\n')
        .sort()
        .join('\n');

    return {
        root,
        packageRoot: fixturePackageRoot,
        before: snapshot(),
        run() {
            return spawnSync('/bin/bash', [hookPath], {
                cwd: fixturePackageRoot,
                encoding: 'utf8',
                env: environment,
            });
        },
        log() {
            try {
                return readFileSync(logPath, 'utf8');
            } catch {
                return '';
            }
        },
        snapshot,
        cleanup() {
            rmSync(root, {recursive: true, force: true});
        },
    };
}

function assertReadOnly(current) {
    assert.equal(current.snapshot(), current.before);
    const unexpected = readdirSync(current.packageRoot).filter((name) => name !== '.githooks' && name !== 'sentinel.txt');
    assert.deepEqual(unexpected, []);
}

test('workspace routes composer ci only through the configured DDEV runtime', () => {
    const current = fixture({workspace: true});
    try {
        const result = current.run();
        assert.equal(result.status, 0, result.stderr);
        assert.match(current.log(), /^ddev:exec cd plugins\/base && php -r /m);
        assert.match(current.log(), /pre-commit using DDEV PHP .*PHP_VERSION/);
        assert.match(current.log(), /&& composer ci$/m);
        assert.doesNotMatch(current.log(), /^(?:php|composer):/m);
        assert.doesNotMatch(current.log(), /phpunit|npm|node|quality-gate|\bact\b|--fix/i);
        assertReadOnly(current);
    } finally {
        current.cleanup();
    }
});

test('workspace DDEV failure propagates without host fallback or mutation', () => {
    const current = fixture({workspace: true, ddevExit: 37});
    try {
        const result = current.run();
        assert.equal(result.status, 37);
        assert.match(result.stderr, /failed in DDEV \(exit 37\)/);
        assert.doesNotMatch(current.log(), /^(?:php|composer):/m);
        assertReadOnly(current);
    } finally {
        current.cleanup();
    }
});

test('standalone validates platform and installed quality tools before composer ci', () => {
    const current = fixture();
    try {
        const result = current.run();
        assert.equal(result.status, 0, result.stderr);
        assert.match(current.log(), /^composer:check-platform-reqs --no-interaction$/m);
        assert.match(current.log(), /^php:scripts\/check-quality-platform\.php$/m);
        assert.match(current.log(), /^composer:ci$/m);
        assert.doesNotMatch(current.log(), /^ddev:/m);
        assert.doesNotMatch(current.log(), /phpunit|npm|node|quality-gate|\bact\b|--fix/i);
        assertReadOnly(current);
    } finally {
        current.cleanup();
    }
});

test('standalone validation and composer ci failures preserve their exact statuses', async (context) => {
    for (const [name, options, expected, pattern] of [
        ['platform', {platformExit: 42}, 42, /platform validation failed \(exit 42\)/],
        ['quality platform', {activePhpVersion: '8.5.9', qualityExit: 79}, 79, /incompatible with active PHP 8\.5\.9 \(exit 79\)/],
        ['composer ci', {ciExit: 43}, 43, /pre-commit checks failed \(exit 43\)/],
    ]) {
        await context.test(name, () => {
            const current = fixture(options);
            try {
                const result = current.run();
                assert.equal(result.status, expected);
                assert.match(result.stderr, pattern);
                assertReadOnly(current);
            } finally {
                current.cleanup();
            }
        });
    }
});

test('hook fixtures use only mocked commands regardless of inherited Bash startup', async (context) => {
    const startup = hostileStartup();
    try {
        startup.assertIntercepts('composer');
        for (const [name, value, options, expected, pattern] of [
            ['unset startup', undefined, {}, 0, /^composer:ci$/m],
            ['empty startup', '', {}, 0, /^composer:ci$/m],
            ['populated startup', startup.startupPath, {}, 0, /^composer:ci$/m],
            ['populated startup in the workspace', startup.startupPath, {workspace: true}, 0, /^ddev:exec /m],
            ['populated startup with platform failure', startup.startupPath, {platformExit: 42}, 42, /^composer:check-platform-reqs /m],
            ['populated startup with quality platform failure', startup.startupPath, {qualityExit: 79}, 79, /^php:scripts\/check-quality-platform\.php$/m],
            ['populated startup with composer ci failure', startup.startupPath, {ciExit: 43}, 43, /^composer:ci$/m],
        ]) {
            await context.test(name, () => {
                startup.select(value);
                const current = fixture(options);
                try {
                    const result = current.run();
                    assert.equal(startup.calls(), '');
                    assert.equal(result.status, expected, result.stderr);
                    assert.match(current.log(), pattern);
                    assertReadOnly(current);
                } finally {
                    current.cleanup();
                }
            });
        }
    } finally {
        startup.cleanup();
    }
});
