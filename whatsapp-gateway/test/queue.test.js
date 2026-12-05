import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createSerialQueue, QueueFullError } from '../src/queue.js';

test('ejecuta las tareas de a una y espera la pausa entre ellas', async () => {
    let clock = 0;
    const waits = [];
    const queue = createSerialQueue({
        minGapMs: 5000,
        maxGapMs: 5000,
        now: () => clock,
        wait: async (ms) => { waits.push(ms); clock += ms; },
    });

    const order = [];
    const task = (n) => async () => { order.push(`start${n}`); clock += 1000; order.push(`end${n}`); return n; };

    const results = await Promise.all([queue.push(task(1)), queue.push(task(2))]);

    assert.deepEqual(results, [1, 2]);
    assert.deepEqual(order, ['start1', 'end1', 'start2', 'end2']);
    assert.deepEqual(waits, [5000]);
});

test('una tarea fallida no frena la cola', async () => {
    const queue = createSerialQueue({ minGapMs: 0, maxGapMs: 0 });
    await assert.rejects(queue.push(async () => { throw new Error('x'); }));
    assert.equal(await queue.push(async () => 'ok'), 'ok');
});

test('rechaza cuando hay demasiadas tareas pendientes', async () => {
    const queue = createSerialQueue({ minGapMs: 0, maxGapMs: 0, maxPending: 1 });
    let release;
    const first = queue.push(() => new Promise((r) => { release = r; }));
    await assert.rejects(queue.push(async () => 1), QueueFullError);
    release('ok');
    assert.equal(await first, 'ok');
});

test('la pausa se multiplica según el riesgo del número', async () => {
    let clock = 1000;
    const waits = [];
    const queue = createSerialQueue({
        minGapMs: 5000,
        maxGapMs: 5000,
        gapMultiplier: () => 5,
        now: () => clock,
        wait: async (ms) => { waits.push(ms); clock += ms; },
    });

    await Promise.all([queue.push(async () => 1), queue.push(async () => 2)]);
    assert.deepEqual(waits, [25000]);
});
