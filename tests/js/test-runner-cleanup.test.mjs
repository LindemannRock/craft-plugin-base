import assert from 'node:assert/strict';
import {spawn, spawnSync} from 'node:child_process';
import {chmodSync, cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync} from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

const packageRoot = path.resolve(import.meta.dirname, '../..');
const runnerSource = path.join(packageRoot, 'scripts/run-tests');

function executable(pathname, source) {
    writeFileSync(pathname, source, {mode: 0o700});
    chmodSync(pathname, 0o700);
}

function fixture(context, {phpunitExit = 0, wait = false, cleanupExit = 0, tempRoot = null} = {}) {
    const root = mkdtempSync(path.join(os.tmpdir(), 'base-test-runner-'));
    context.after(() => rmSync(root, {recursive: true, force: true}));
    const workspaceRoot = path.join(root, 'workspace');
    const fixturePackageRoot = path.join(workspaceRoot, 'plugins/base');
    const binRoot = path.join(root, 'bin');
    const cacheRoot = tempRoot ?? path.join(root, 'cache-parent');
    const logPath = path.join(root, 'runner.log');
    mkdirSync(path.join(fixturePackageRoot, 'scripts'), {recursive: true});
    mkdirSync(path.join(workspaceRoot, 'vendor/bin'), {recursive: true});
    mkdirSync(binRoot, {recursive: true});
    mkdirSync(cacheRoot, {recursive: true});
    cpSync(runnerSource, path.join(fixturePackageRoot, 'scripts/run-tests'));
    writeFileSync(path.join(cacheRoot, 'unrelated-sentinel.txt'), 'owner state\n');

    executable(path.join(workspaceRoot, 'vendor/bin/phpunit'), `#!/bin/sh
set -e
mkdir -p "$LINDEMANNROCK_BASE_TEST_CACHE_PATH/nested"
printf 'owned\\n' > "$LINDEMANNROCK_BASE_TEST_CACHE_PATH/nested/cache.bin"
${wait ? "trap 'exit 143' TERM" : ''}
printf '%s\\n' "$LINDEMANNROCK_BASE_TEST_CACHE_PATH" > "$BASE_RUNNER_TEST_LOG.tmp"
mv "$BASE_RUNNER_TEST_LOG.tmp" "$BASE_RUNNER_TEST_LOG"
${wait ? "while :; do sleep 1; done" : `exit ${phpunitExit}`}
`);
    if (cleanupExit !== 0) {
        executable(path.join(binRoot, 'rm'), `#!/bin/sh
exit ${cleanupExit}
`);
    }

    const command = '/bin/bash';
    const args = [path.join(fixturePackageRoot, 'scripts/run-tests')];
    const environment = {
        ...process.env,
        PATH: `${binRoot}:/usr/bin:/bin`,
        LINDEMANNROCK_BASE_TEST_CACHE_TEMP_ROOT: cacheRoot,
        BASE_RUNNER_TEST_LOG: logPath,
    };
    return {
        cacheRoot,
        logPath,
        run() {
            return spawnSync(command, args, {cwd: fixturePackageRoot, env: environment, encoding: 'utf8'});
        },
        startRunner() {
            // Keep the mock and its descendants in an owned group for timeout recovery.
            const child = spawn(command, args, {cwd: fixturePackageRoot, env: environment, detached: true});
            const closed = new Promise((resolve) => child.once('close', resolve));
            let failure;
            child.on('error', (error) => {
                failure = error;
            });
            child.stdout.resume();
            child.stderr.pipe(process.stderr, {end: false});
            return async () => {
                // Signal only Bash normally so the test exercises its forwarding and EXIT trap.
                const timer = setTimeout(() => {
                    failure = new Error(`Timed out stopping runner ${child.pid}`);
                    try {
                        process.kill(-child.pid, 'SIGKILL');
                    } catch (error) {
                        if (error.code !== 'ESRCH') {
                            failure = error;
                        }
                    }
                }, 2000);
                child.kill('SIGTERM');
                const status = await closed;
                clearTimeout(timer);
                if (failure) {
                    throw failure;
                }
                return status;
            };
        },
        cachePath() {
            return readFileSync(logPath, 'utf8').trim();
        },
    };
}

async function waitForRunners(fixtures, signal) {
    for (let attempt = 0; attempt < 100; attempt++) {
        signal.throwIfAborted();
        if (fixtures.every(({logPath}) => existsSync(logPath))) {
            return;
        }
        await new Promise((resolve) => setTimeout(resolve, 20));
    }
    throw new Error('Timed out waiting for runner readiness');
}

test('successful and failing test processes clean only their unique owned cache', async (context) => {
    for (const [name, phpunitExit] of [['success', 0], ['failure', 47]]) {
        await context.test(name, (subtest) => {
            const current = fixture(subtest, {phpunitExit});
            const result = current.run();
            assert.equal(result.status, phpunitExit, result.stderr);
            assert.equal(existsSync(current.cachePath()), false);
            assert.equal(readFileSync(path.join(current.cacheRoot, 'unrelated-sentinel.txt'), 'utf8'), 'owner state\n');
        });
    }
});

test('sequential and concurrent runners never share a cache directory', async (context) => {
    const sharedRoot = mkdtempSync(path.join(os.tmpdir(), 'base-shared-cache-parent-'));
    context.after(() => rmSync(sharedRoot, {recursive: true, force: true}));
    const controller = new AbortController();
    const interrupt = (signal) => controller.abort(new Error(`Interrupted by ${signal}`));
    for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
        process.on(signal, interrupt);
        context.after(() => process.off(signal, interrupt));
    }

    const first = fixture(context, {tempRoot: sharedRoot});
    const second = fixture(context, {tempRoot: sharedRoot});
    assert.equal(first.run().status, 0);
    assert.equal(second.run().status, 0);
    assert.notEqual(first.cachePath(), second.cachePath());

    const waitingFirst = fixture(context, {wait: true, tempRoot: sharedRoot});
    const waitingSecond = fixture(context, {wait: true, tempRoot: sharedRoot});
    const stops = [];
    let results;
    try {
        stops.push(waitingFirst.startRunner());
        stops.push(waitingSecond.startRunner());
        await waitForRunners([waitingFirst, waitingSecond], controller.signal);
        assert.notEqual(waitingFirst.cachePath(), waitingSecond.cachePath());
        assert.equal(existsSync(waitingFirst.cachePath()), true);
        assert.equal(existsSync(waitingSecond.cachePath()), true);
    } finally {
        results = await Promise.allSettled(stops.map((stop) => stop()));
        for (const result of results) {
            if (result.status === 'rejected') {
                throw result.reason;
            }
        }
    }
    controller.signal.throwIfAborted();
    assert.deepEqual(results.map(({value}) => value), [143, 143]);
    assert.equal(existsSync(waitingFirst.cachePath()), false);
    assert.equal(existsSync(waitingSecond.cachePath()), false);
});

test('cleanup failure preserves a primary failure and fails an otherwise successful run', async (context) => {
    for (const [name, phpunitExit, expected] of [
        ['primary failure', 47, 47],
        ['cleanup-only failure', 0, 88],
    ]) {
        await context.test(name, (subtest) => {
            const current = fixture(subtest, {phpunitExit, cleanupExit: 88});
            const result = current.run();
            assert.equal(result.status, expected);
            assert.match(result.stderr, /cache cleanup failed \(exit 88\)/);
            assert.equal(existsSync(current.cachePath()), true);
        });
    }
});
