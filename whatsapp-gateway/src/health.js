import { readFile, writeFile } from 'node:fs/promises';

/**
 * Monitor de salud de un número: acumula señales de posible bloqueo de WhatsApp en un puntaje
 * de riesgo que se va descontando con el tiempo, y define cuánto frenar los envíos.
 *
 * Los puntajes son heurísticos (WhatsApp no publica nada oficial): sirven de freno de mano.
 */

export const SIGNALS = {
    // Corte inesperado de un número vinculado. Si se repite en poco tiempo, pesa el doble.
    disconnect: { points: 15, label: 'Desconexiones frecuentes' },
    disconnectRepeated: { points: 30, label: 'Desconexiones frecuentes' },
    // 403: WhatsApp rechaza la conexión activamente.
    forbidden: { points: 40, label: 'WhatsApp rechazó la conexión (403)' },
    // 401: sesión cerrada (desvinculada desde el celular o posible bloqueo temporal).
    loggedOut: { points: 60, label: 'Sesión cerrada por WhatsApp (401)' },
    // 463: bloqueo temporal para escribir a contactos nuevos.
    timelock: { points: 25, label: 'Bloqueo temporal para contactos nuevos (463)' },
    // Mensaje rechazado o sin confirmación.
    failed: { points: 20, label: 'Mensajes fallidos' },
};

export const LEVELS = [
    // max: puntaje máximo del nivel; gapMultiplier: pausa entre mensajes; limitFactor: límites de Laravel.
    { level: 'low', max: 29, gapMultiplier: 1, limitFactor: 1 },
    { level: 'medium', max: 59, gapMultiplier: 2, limitFactor: 0.5 },
    { level: 'high', max: 84, gapMultiplier: 5, limitFactor: 0.2 },
    { level: 'critical', max: 100, gapMultiplier: Infinity, limitFactor: 0 },
];

const HOUR = 60 * 60_000;
const REPEATED_DISCONNECT_WINDOW_MS = 10 * 60_000;
// Eventos tan viejos ya no suman (0.5^(48/6) < 0.4 %).
const MAX_EVENT_AGE_MS = 48 * HOUR;

export function createHealthMonitor({
    file = null,
    halfLifeMs = 6 * HOUR,
    now = Date.now,
    logger = null,
} = {}) {
    let events = [];
    let timelock = null;

    function prune() {
        const limit = now() - MAX_EVENT_AGE_MS;
        events = events.filter((e) => e.at >= limit);
    }

    function persist() {
        if (!file) {
            return;
        }
        writeFile(file, JSON.stringify({ events, timelock }))
            .catch((err) => logger?.error({ err }, 'No se pudo guardar la salud del número'));
    }

    function score() {
        const t = now();
        const total = events.reduce((sum, e) => sum + e.points * 0.5 ** ((t - e.at) / halfLifeMs), 0);
        return Math.min(100, Math.round(total));
    }

    function levelInfo() {
        const s = score();
        return LEVELS.find((l) => s <= l.max) ?? LEVELS.at(-1);
    }

    function activeTimelock() {
        if (!timelock?.until || timelock.until <= now()) {
            return null;
        }
        return timelock;
    }

    return {
        async load() {
            if (!file) {
                return;
            }
            try {
                const data = JSON.parse(await readFile(file, 'utf8'));
                events = Array.isArray(data.events) ? data.events : [];
                timelock = data.timelock ?? null;
                prune();
            } catch {
                // Sin historial previo.
            }
        },

        record(type, detail = {}) {
            let signal = type;
            if (type === 'disconnect') {
                const recent = events.some((e) => e.type.startsWith('disconnect') && now() - e.at < REPEATED_DISCONNECT_WINDOW_MS);
                signal = recent ? 'disconnectRepeated' : 'disconnect';
            }

            const { points } = SIGNALS[signal];
            events.push({ type: signal, points, at: now(), ...detail });
            prune();
            persist();

            const info = levelInfo();
            logger?.warn({ signal, points, score: score(), level: info.level }, 'Señal de riesgo de bloqueo');
        },

        setTimelock(until) {
            timelock = until ? { until: new Date(until).getTime() } : null;
            persist();
        },

        // Al volver a vincular el número se empieza de cero.
        reset() {
            events = [];
            timelock = null;
            persist();
        },

        gapMultiplier() {
            return levelInfo().gapMultiplier;
        },

        isCritical() {
            return levelInfo().level === 'critical';
        },

        snapshot() {
            prune();
            const t = now();
            const signals = {};
            for (const e of events) {
                if (t - e.at <= 24 * HOUR) {
                    const label = SIGNALS[e.type]?.label ?? e.type;
                    signals[label] = (signals[label] ?? 0) + 1;
                }
            }
            const info = levelInfo();
            const lock = activeTimelock();

            return {
                score: score(),
                level: info.level,
                limitFactor: info.limitFactor,
                signals,
                timelockUntil: lock ? new Date(lock.until).toISOString() : null,
            };
        },
    };
}
