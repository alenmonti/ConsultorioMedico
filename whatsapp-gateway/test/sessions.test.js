import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, mkdir, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createSessionManager } from '../src/sessions.js';

const logger = { info() {}, error() {}, warn() {}, child() { return this; } };

function setup(authRoot = '/no-existe') {
    const created = [];
    const manager = createSessionManager({
        authRoot,
        logger,
        createQueue: () => ({}),
        createHealth: () => ({ load: async () => {}, snapshot: () => ({ score: 0 }) }),
        createClient: (opts) => {
            const client = { opts, started: false, start: async () => { client.started = true; } };
            created.push(client);
            return client;
        },
    });
    return { manager, created };
}

test('ensure crea la sesión una sola vez, con su carpeta propia', () => {
    const { manager, created } = setup('/auth');
    const a = manager.ensure('medico-1');
    assert.equal(manager.ensure('medico-1'), a);
    manager.ensure('medico-2');

    assert.equal(created.length, 2);
    assert.equal(created[0].opts.authDir, join('/auth', 'medico-1'));
    assert.ok(created[0].opts.health);
    assert.equal(manager.size, 2);
});

test('ensure rechaza ids inválidos', () => {
    const { manager } = setup();
    assert.throws(() => manager.ensure('../etc'));
    assert.throws(() => manager.ensure(''));
});

test('la sesión arranca después de cargar la salud', async () => {
    const { manager, created } = setup();
    manager.ensure('medico-1');
    await new Promise((r) => setImmediate(r));
    assert.equal(created[0].started, true);
});

test('una sesión detenida se quita, se recrea al volver a pedirla y conserva la salud', async () => {
    const { manager, created } = setup();
    manager.ensure('medico-1');
    const health = created[0].opts.health;
    created[0].opts.onStopped();

    assert.equal(manager.get('medico-1'), null);
    assert.equal(await manager.health('medico-1'), health);
    manager.ensure('medico-1');
    assert.equal(created.length, 2);
    assert.equal(created[1].opts.health, health);
});

test('restore levanta solo las carpetas con credenciales', async () => {
    const root = await mkdtemp(join(tmpdir(), 'gw-'));
    await mkdir(join(root, 'medico-1'));
    await writeFile(join(root, 'medico-1', 'creds.json'), '{}');
    await mkdir(join(root, 'medico-2'));
    await writeFile(join(root, 'suelto.json'), '{}');

    const { manager } = setup(root);
    assert.deepEqual(await manager.restore(), ['medico-1']);
    assert.notEqual(manager.get('medico-1'), null);
    assert.equal(manager.get('medico-2'), null);
});
