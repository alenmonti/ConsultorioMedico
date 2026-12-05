// Cola serial: procesa un envío por vez y deja una pausa aleatoria entre
// el final de un envío y el comienzo del siguiente (anti-bloqueo).

export const randomBetween = (min, max) => min + Math.random() * (max - min);

export const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

export class QueueFullError extends Error {}

export function createSerialQueue({
    minGapMs,
    maxGapMs,
    maxPending = 5,
    // Multiplica la pausa según el riesgo de bloqueo del número.
    gapMultiplier = () => 1,
    now = Date.now,
    wait = sleep,
} = {}) {
    let tail = Promise.resolve();
    let pending = 0;
    let lastFinishedAt = 0;

    return {
        get pending() {
            return pending;
        },

        push(task) {
            if (pending >= maxPending) {
                return Promise.reject(new QueueFullError('Hay demasiados mensajes en cola, probá en unos segundos.'));
            }

            pending++;

            const run = async () => {
                const multiplier = gapMultiplier();
                const gap = randomBetween(minGapMs, maxGapMs) * (Number.isFinite(multiplier) ? multiplier : 1);
                const remaining = lastFinishedAt + gap - now();
                if (lastFinishedAt > 0 && remaining > 0) {
                    await wait(remaining);
                }

                try {
                    return await task();
                } finally {
                    lastFinishedAt = now();
                    pending--;
                }
            };

            const result = tail.then(run);
            // La cola sigue aunque una tarea falle.
            tail = result.catch(() => {});

            return result;
        },
    };
}
