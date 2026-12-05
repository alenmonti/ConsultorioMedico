import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createHealthMonitor } from '../src/health.js';

const HOUR = 60 * 60_000;

function monitor(opts = {}) {
    let clock = Date.parse('2026-01-01T12:00:00Z');
    const health = createHealthMonitor({ now: () => clock, ...opts });
    return { health, advance: (ms) => { clock += ms; }, now: () => clock };
}

test('sin señales el riesgo es bajo y no frena', () => {
    const { health } = monitor();
    const snap = health.snapshot();
    assert.equal(snap.score, 0);
    assert.equal(snap.level, 'low');
    assert.equal(snap.limitFactor, 1);
    assert.equal(health.gapMultiplier(), 1);
    assert.equal(health.isCritical(), false);
});

test('suma los puntos de cada señal y sube de nivel', () => {
    const { health } = monitor();
    health.record('failed');
    assert.equal(health.snapshot().score, 20);
    assert.equal(health.snapshot().level, 'low');

    health.record('timelock');
    assert.equal(health.snapshot().score, 45);
    assert.equal(health.snapshot().level, 'medium');
    assert.equal(health.gapMultiplier(), 2);
    assert.equal(health.snapshot().limitFactor, 0.5);

    health.record('forbidden');
    assert.equal(health.snapshot().level, 'critical');
    assert.equal(health.isCritical(), true);
    assert.equal(health.snapshot().limitFactor, 0);
});

test('el puntaje se topea en 100', () => {
    const { health } = monitor();
    health.record('loggedOut');
    health.record('loggedOut');
    assert.equal(health.snapshot().score, 100);
});

test('las desconexiones repetidas en 10 minutos pesan el doble', () => {
    const { health, advance } = monitor();
    health.record('disconnect');
    assert.equal(health.snapshot().score, 15);
    advance(5 * 60_000);
    health.record('disconnect');
    assert.equal(health.snapshot().score, 45);
    assert.deepEqual(health.snapshot().signals, { 'Desconexiones frecuentes': 2 });
});

test('los puntos bajan a la mitad cada 6 horas', () => {
    const { health, advance } = monitor();
    health.record('loggedOut');
    assert.equal(health.snapshot().level, 'high');
    advance(6 * HOUR);
    assert.equal(health.snapshot().score, 30);
    assert.equal(health.snapshot().level, 'medium');
    advance(12 * HOUR);
    assert.equal(health.snapshot().level, 'low');
});

test('reset vuelve a cero (número vinculado de nuevo)', () => {
    const { health } = monitor();
    health.record('loggedOut');
    health.setTimelock(new Date(Date.parse('2026-01-02T00:00:00Z')));
    health.reset();
    assert.equal(health.snapshot().score, 0);
    assert.equal(health.snapshot().timelockUntil, null);
});

test('informa el timelock solo mientras está vigente', () => {
    const { health, advance } = monitor();
    health.setTimelock('2026-01-01T14:00:00Z');
    assert.equal(health.snapshot().timelockUntil, '2026-01-01T14:00:00.000Z');
    advance(3 * HOUR);
    assert.equal(health.snapshot().timelockUntil, null);
});

test('persiste y recupera el historial desde disco', async () => {
    const file = join(await mkdtemp(join(tmpdir(), 'health-')), 'medico-1.health.json');
    const { health, now } = monitor({ file });
    health.record('forbidden');
    await new Promise((r) => setTimeout(r, 50));

    const otro = createHealthMonitor({ file, now });
    await otro.load();
    assert.equal(otro.snapshot().score, 40);
});
