import { access, readdir } from 'node:fs/promises';
import { join } from 'node:path';

// Ids de sesión que manda Laravel (p. ej. "medico-12"). También es el nombre de la carpeta.
export const SESSION_ID_REGEX = /^[a-z0-9][a-z0-9_-]{0,63}$/;

/**
 * Sesiones de WhatsApp por médico: cada una con su carpeta en authRoot y su propia cola,
 * así las pausas anti-bloqueo son por número.
 */
export function createSessionManager({ authRoot, logger, createClient, createQueue, createHealth }) {
    const sessions = new Map();
    // La salud vive más que la sesión: sigue aunque la sesión se apague o se desvincule.
    const healths = new Map();

    function healthFor(id) {
        let entry = healths.get(id);
        if (!entry) {
            const health = createHealth({ file: join(authRoot, `${id}.health.json`), logger: logger.child({ session: id }) });
            entry = { health, loaded: health.load() };
            healths.set(id, entry);
        }
        return entry;
    }

    function ensure(id) {
        if (!SESSION_ID_REGEX.test(id)) {
            throw new Error(`Id de sesión inválido: ${id}`);
        }

        let entry = sessions.get(id);
        if (entry) {
            return entry;
        }

        const { health, loaded } = healthFor(id);

        const wa = createClient({
            authDir: join(authRoot, id),
            logger: logger.child({ session: id }),
            health,
            onStopped: () => {
                if (sessions.get(id) === entry) {
                    sessions.delete(id);
                }
            },
        });

        entry = { wa, health, queue: createQueue(health) };
        sessions.set(id, entry);

        loaded.then(() => wa.start()).catch((err) => {
            logger.error({ err, session: id }, 'No se pudo iniciar la sesión');
            sessions.delete(id);
        });

        return entry;
    }

    return {
        ensure,

        get(id) {
            return sessions.get(id) ?? null;
        },

        // Salud de un número aunque su sesión no esté corriendo (null si nunca se usó).
        async health(id) {
            const entry = healths.get(id);
            if (!entry) {
                return null;
            }
            await entry.loaded;
            return entry.health;
        },

        get size() {
            return sessions.size;
        },

        // Al arrancar, levanta las sesiones que tienen credenciales guardadas.
        async restore() {
            const dirs = await readdir(authRoot, { withFileTypes: true }).catch(() => []);
            const restored = [];

            for (const dir of dirs) {
                if (!dir.isDirectory() || !SESSION_ID_REGEX.test(dir.name)) {
                    continue;
                }
                const hasCreds = await access(join(authRoot, dir.name, 'creds.json')).then(() => true, () => false);
                if (hasCreds) {
                    ensure(dir.name);
                    restored.push(dir.name);
                }
            }

            return restored;
        },
    };
}
