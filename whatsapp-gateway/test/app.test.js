import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createApp } from '../src/app.js';
import { createSerialQueue } from '../src/queue.js';
import { SendError } from '../src/whatsapp.js';

const logger = { info() {}, error() {}, warn() {}, child() { return this; } };
const TOKEN = 'secreto';

function fakeWa(overrides = {}) {
    const sent = [];
    return {
        sent,
        status: () => ({ connected: true, number: '5491100000000' }),
        qr: () => '2@abc,def,ghi',
        send: async (phone, message) => {
            sent.push({ phone, message });
            return { id: 'ABC123' };
        },
        ...overrides,
    };
}

// Administrador de sesiones falso: `running` son las sesiones activas.
function fakeSessions(running = {}) {
    const entries = new Map(Object.entries(running).map(([id, wa]) => [id, { wa, queue: createSerialQueue({ minGapMs: 0, maxGapMs: 0 }) }]));
    const ensured = [];
    return {
        ensured,
        get: (id) => entries.get(id) ?? null,
        health: async (id) => (id === 'medico-viejo' ? { snapshot: () => ({ score: 40, level: 'medium' }) } : null),
        ensure(id) {
            ensured.push(id);
            if (!entries.has(id)) {
                entries.set(id, { wa: fakeWa({ status: () => ({ connected: false, number: null }) }), queue: createSerialQueue({ minGapMs: 0, maxGapMs: 0 }) });
            }
            return entries.get(id);
        },
    };
}

async function withServer(sessions, fn, opts = {}) {
    const app = createApp({ sessions, apiToken: TOKEN, logger, ...opts });
    const server = app.listen(0);
    await new Promise((r) => server.once('listening', r));
    const base = `http://127.0.0.1:${server.address().port}`;
    const call = (method, path, body, token = TOKEN) => fetch(base + path, {
        method,
        headers: {
            'content-type': 'application/json',
            ...(token ? { authorization: `Bearer ${token}` } : {}),
        },
        body: body ? JSON.stringify(body) : undefined,
    });
    try {
        await fn(call);
    } finally {
        server.close();
    }
}

test('rechaza requests sin token o con token incorrecto', async () => {
    await withServer(fakeSessions({ 'medico-1': fakeWa() }), async (call) => {
        assert.equal((await call('GET', '/sessions/medico-1/status', null, null)).status, 401);
        assert.equal((await call('GET', '/sessions/medico-1/status', null, 'otro')).status, 401);
    });
});

test('rechaza ids de sesión inválidos', async () => {
    await withServer(fakeSessions(), async (call) => {
        assert.equal((await call('GET', '/sessions/..%2Fetc/status')).status, 422);
        assert.equal((await call('GET', '/sessions/Medico%201/qr')).status, 422);
    });
});

test('GET status devuelve el estado de la sesión, o desconectado si no existe', async () => {
    await withServer(fakeSessions({ 'medico-1': fakeWa() }), async (call) => {
        assert.deepEqual(await (await call('GET', '/sessions/medico-1/status')).json(), { connected: true, number: '5491100000000' });
        assert.deepEqual(await (await call('GET', '/sessions/medico-2/status')).json(), { connected: false, number: null, health: null });
    });
});

test('POST send envía por la sesión del médico', async () => {
    const uno = fakeWa();
    const dos = fakeWa();
    await withServer(fakeSessions({ 'medico-1': uno, 'medico-2': dos }), async (call) => {
        const res = await call('POST', '/sessions/medico-2/send', { phone: '549 11 1234-5678', message: 'Hola' });
        assert.equal(res.status, 200);
        assert.deepEqual(await res.json(), { success: true, id: 'ABC123' });
        assert.deepEqual(dos.sent, [{ phone: '5491112345678', message: 'Hola' }]);
        assert.equal(uno.sent.length, 0);
    });
});

test('POST send sin sesión vinculada responde 503', async () => {
    await withServer(fakeSessions(), async (call) => {
        const res = await call('POST', '/sessions/medico-9/send', { phone: '5491112345678', message: 'Hola' });
        assert.equal(res.status, 503);
        assert.equal((await res.json()).success, false);
    });
});

test('POST send valida teléfono y mensaje', async () => {
    const wa = fakeWa();
    await withServer(fakeSessions({ 'medico-1': wa }), async (call) => {
        assert.equal((await call('POST', '/sessions/medico-1/send', { phone: '123', message: 'Hola' })).status, 422);
        assert.equal((await call('POST', '/sessions/medico-1/send', { phone: '5491112345678', message: '  ' })).status, 422);
        assert.equal(wa.sent.length, 0);
    });
});

test('POST send propaga el error del cliente con success false', async () => {
    const wa = fakeWa({ send: async () => { throw new SendError('El número no tiene WhatsApp.', 422); } });
    await withServer(fakeSessions({ 'medico-1': wa }), async (call) => {
        const res = await call('POST', '/sessions/medico-1/send', { phone: '5491112345678', message: 'Hola' });
        assert.equal(res.status, 422);
        assert.deepEqual(await res.json(), { success: false, error: 'El número no tiene WhatsApp.' });
    });
});

test('POST send oculta errores internos inesperados', async () => {
    const wa = fakeWa({ send: async () => { throw new Error('stack interno'); } });
    await withServer(fakeSessions({ 'medico-1': wa }), async (call) => {
        const res = await call('POST', '/sessions/medico-1/send', { phone: '5491112345678', message: 'Hola' });
        assert.equal(res.status, 500);
        assert.equal((await res.json()).error, 'Error interno al enviar el mensaje');
    });
});

test('GET qr inicia la sesión y devuelve el QR como imagen', async () => {
    const sessions = fakeSessions();
    await withServer(sessions, async (call) => {
        const body = await (await call('GET', '/sessions/medico-3/qr')).json();
        assert.equal(body.connected, false);
        assert.match(body.qr, /^data:image\/png;base64,/);
        assert.deepEqual(sessions.ensured, ['medico-3']);
    });
});

test('GET qr no devuelve QR si ya está conectado', async () => {
    await withServer(fakeSessions({ 'medico-1': fakeWa() }), async (call) => {
        assert.deepEqual(await (await call('GET', '/sessions/medico-1/qr')).json(), { connected: true, qr: null });
    });
});

test('GET qr se puede deshabilitar', async () => {
    const sessions = fakeSessions();
    await withServer(sessions, async (call) => {
        assert.equal((await call('GET', '/sessions/medico-1/qr')).status, 403);
        assert.equal(sessions.ensured.length, 0);
    }, { pairEnabled: false });
});

test('GET status informa la salud aunque la sesión esté apagada', async () => {
    await withServer(fakeSessions(), async (call) => {
        const body = await (await call('GET', '/sessions/medico-viejo/status')).json();
        assert.deepEqual(body, { connected: false, number: null, health: { score: 40, level: 'medium' } });
    });
});

test('POST send con riesgo crítico responde 423', async () => {
    const wa = fakeWa({ send: async () => { throw new SendError('Riesgo crítico de bloqueo: los envíos directos están pausados hasta que baje.', 423); } });
    await withServer(fakeSessions({ 'medico-1': wa }), async (call) => {
        const res = await call('POST', '/sessions/medico-1/send', { phone: '5491112345678', message: 'Hola' });
        assert.equal(res.status, 423);
        assert.match((await res.json()).error, /Riesgo crítico/);
    });
});
