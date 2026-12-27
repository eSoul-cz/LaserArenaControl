import assert from 'node:assert/strict';
import { execSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { setImmediate } from 'node:timers/promises';

// CI runs these checks side by side in one workspace, in a random order, on a checkout without generated texts:
// each generates the texts itself, and one may do it while another reads them.
const { scripts } = JSON.parse(readFileSync('package.json', 'utf8'));
const generated = () =>
    readdirSync('temp/texts', { recursive: true, withFileTypes: true })
        .filter((entry) => entry.isFile() && !/\.(lock|watch|tmp|bak)$/.test(entry.name))
        .map((entry) => join(entry.parentPath, entry.name))
        .sort();
const identity = (file) => `${file} ${statSync(file).ino} ${statSync(file).mtimeMs}`;

test('the checks that read the texts may generate them while another one reads', { timeout: 120_000 }, async () => {
    const generators = ['test', 'tsc', 'storybook:build'].map((script) => {
        assert.ok(scripts[`pre${script}`], `"pnpm run ${script}" does not generate the texts it reads`);
        return scripts[`pre${script}`];
    });
    execSync(generators[0]);
    const before = generated().map(identity);
    const texts = new Map(generated().map((file) => [file, readFileSync(file, 'utf8')]));

    let running = true;
    const runs = Promise.all(
        generators.map(async (command) => {
            for (let run = 0; run < 8; run++) {
                const [code] = await once(spawn(command, { shell: true, stdio: ['ignore', 'ignore', 'inherit'] }), 'exit');
                assert.equal(code, 0, command);
            }
        }),
    ).finally(() => {
        running = false;
    });
    while (running) {
        for (const [file, content] of texts) assert.equal(readFileSync(file, 'utf8'), content, `${file} changed under a reader`);
        await setImmediate();
    }
    await runs;

    // Unchanged texts are not written again: a watcher or a half-done read sees nothing happen.
    assert.deepEqual(generated().map(identity), before);
});
