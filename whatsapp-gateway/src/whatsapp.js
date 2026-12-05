import { readdir, rm } from 'node:fs/promises';
import { join } from 'node:path';
import makeWASocket, {
    Browsers,
    DisconnectReason,
    fetchLatestBaileysVersion,
    useMultiFileAuthState,
} from 'baileys';
import { randomBetween, sleep } from './queue.js';

const MESSAGE_ERROR = 0;
const SERVER_ACK = 2;
// Rechazo de WhatsApp: no se puede escribir a contactos nuevos por un tiempo.
const REACHOUT_TIMELOCKED = '463';

export class SendError extends Error {
    constructor(message, status = 500) {
        super(message);
        this.status = status;
    }
}

/**
 * Una conexión de WhatsApp como dispositivo vinculado (una por sesión/médico):
 * persiste la sesión en authDir y reconecta sola.
 *
 * Una sesión sin vincular se apaga (onStopped) cuando vence el QR o si el celular la
 * desvincula, para no dejar sockets abiertos de médicos que no usan el envío directo.
 * Se vuelve a crear al pedir el QR.
 *
 * La vinculación por código (requestPairingCode) no se usa: está rota en Baileys 7.0.2
 * porque WhatsApp cambió el aviso link_code_companion_reg.
 */
export function createWhatsApp({
    authDir,
    logger,
    health,
    onStopped = () => {},
    ackTimeoutMs = 10_000,
    typingMs = [2_000, 4_000],
}) {
    let sock = null;
    let connected = false;
    let stopped = false;
    // Último QR emitido (rota cada qrTimeout).
    let currentQr = null;
    let reconnectDelay = 2_000;
    // id de mensaje → { resolve, reject } mientras se espera la confirmación de WhatsApp.
    const ackWaiters = new Map();
    // Confirmaciones que llegaron antes de que se empezara a esperarlas: id → null (ok) | código de error.
    const earlyAcks = new Map();
    // La próxima conexión abierta es una vinculación nueva (se escaneó el QR).
    let newLogin = false;

    // Se borra el contenido y no la carpeta (puede ser un volumen montado).
    async function clearAuth() {
        const files = await readdir(authDir).catch(() => []);
        await Promise.all(files.map((file) => rm(join(authDir, file), { recursive: true, force: true })));
    }

    function stop(reason) {
        if (stopped) {
            return;
        }
        stopped = true;
        connected = false;
        currentQr = null;
        logger.info({ reason }, 'Sesión detenida');
        sock?.end(undefined);
        onStopped();
    }

    async function connect() {
        if (stopped) {
            return;
        }

        const { state, saveCreds } = await useMultiFileAuthState(authDir);

        let version;
        try {
            ({ version } = await fetchLatestBaileysVersion());
        } catch {
            // Si no se puede consultar, Baileys usa su versión por defecto.
        }

        sock = makeWASocket({
            auth: state,
            version,
            logger: logger.child({ module: 'baileys' }, { level: 'warn' }),
            browser: Browsers.ubuntu('Chrome'),
            // Más tiempo por QR (por defecto 20 s): unos 5 minutos en total para escanearlo.
            qrTimeout: 60_000,
            markOnlineOnConnect: false,
            syncFullHistory: false,
        });

        sock.ev.on('creds.update', saveCreds);

        sock.ev.on('messages.update', (updates) => {
            for (const { key, update } of updates) {
                if (!key.fromMe || update.status === undefined || update.status === null) {
                    continue;
                }

                let result;
                if (update.status >= SERVER_ACK) {
                    result = null;
                } else if (update.status === MESSAGE_ERROR) {
                    result = String(update.messageStubParameters?.[0] ?? 'desconocido');
                } else {
                    continue;
                }

                const waiter = ackWaiters.get(key.id);
                if (waiter) {
                    result === null ? waiter.resolve() : waiter.reject(result);
                } else if (!earlyAcks.has(key.id)) {
                    earlyAcks.set(key.id, result);
                    setTimeout(() => earlyAcks.delete(key.id), 60_000).unref();
                }
            }
        });

        sock.ev.on('connection.update', ({ connection, lastDisconnect, qr, isNewLogin, reachoutTimeLock }) => {
            if (isNewLogin) {
                newLogin = true;
            }

            if (reachoutTimeLock) {
                const until = reachoutTimeLock.isActive ? reachoutTimeLock.timeEnforcementEnds : null;
                health.setTimelock(until);
                if (until) {
                    logger.warn({ until }, 'WhatsApp bloqueó temporalmente los mensajes a contactos nuevos');
                }
            }

            if (qr) {
                currentQr = qr;
                logger.info('Sesión sin vincular: QR disponible');
            }

            if (connection === 'open') {
                connected = true;
                currentQr = null;
                reconnectDelay = 2_000;
                logger.info({ number: currentNumber() }, 'WhatsApp conectado');

                // Número recién vinculado: el historial de riesgo anterior ya no aplica.
                if (newLogin) {
                    newLogin = false;
                    health.reset();
                }

                // Consulta si hay un bloqueo temporal vigente (lo informa por connection.update).
                sock.fetchAccountReachoutTimelock?.().catch(() => {});
            }

            if (connection === 'close') {
                connected = false;
                currentQr = null;

                if (stopped) {
                    return;
                }

                const code = lastDisconnect?.error?.output?.statusCode;
                const linked = Boolean(state.creds.me) && Boolean(state.creds.account);

                if (linked) {
                    if (code === DisconnectReason.forbidden) {
                        health.record('forbidden');
                    } else if (code === DisconnectReason.loggedOut) {
                        health.record('loggedOut');
                    } else if (code !== DisconnectReason.restartRequired) {
                        health.record('disconnect', { code });
                    }
                }

                // Desvinculada desde el celular, o vinculación a medio hacer: con esas credenciales
                // el próximo intento sería un login y WhatsApp respondería 401.
                if (code === DisconnectReason.loggedOut || (state.creds.me && !linked)) {
                    logger.warn({ code }, 'Sesión desvinculada: hay que volver a escanear el QR');
                    clearAuth()
                        .catch((err) => logger.error({ err }, 'No se pudo borrar la sesión'))
                        .finally(() => stop('desvinculada'));
                    return;
                }

                // Nadie escaneó el QR a tiempo.
                if (!linked && code === DisconnectReason.timedOut) {
                    stop('QR vencido');
                    return;
                }

                logger.warn({ code }, 'Conexión cerrada, reconectando');
                scheduleReconnect(code === DisconnectReason.restartRequired ? 0 : reconnectDelay);
                reconnectDelay = Math.min(reconnectDelay * 2, 60_000);
            }
        });
    }

    function scheduleReconnect(delay) {
        setTimeout(() => {
            connect().catch((err) => {
                logger.error({ err }, 'Error al reconectar');
                scheduleReconnect(reconnectDelay);
            });
        }, delay);
    }

    function currentNumber() {
        const id = sock?.user?.id;
        return id ? id.split(':')[0].split('@')[0] : null;
    }

    // Espera la confirmación de WhatsApp. Rechaza con el código de error si WhatsApp rechazó el mensaje.
    function waitForAck(id) {
        if (earlyAcks.has(id)) {
            const result = earlyAcks.get(id);
            earlyAcks.delete(id);
            return result === null ? Promise.resolve() : Promise.reject(result);
        }

        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => {
                ackWaiters.delete(id);
                reject('timeout');
            }, ackTimeoutMs);

            const done = (fn) => (value) => {
                clearTimeout(timer);
                ackWaiters.delete(id);
                fn(value);
            };

            ackWaiters.set(id, { resolve: done(resolve), reject: done(reject) });
        });
    }

    function ackError(code) {
        if (code === 'timeout') {
            health.record('failed', { reason: 'timeout' });
            return new SendError('WhatsApp no confirmó el envío a tiempo. Revisá el chat antes de reenviar.', 504);
        }

        if (code === REACHOUT_TIMELOCKED) {
            health.record('timelock');
            sock?.fetchAccountReachoutTimelock?.().catch(() => {});
            return new SendError('WhatsApp bloqueó temporalmente los mensajes a contactos nuevos desde este número. Probá más tarde o enviá desde el celular.', 423);
        }

        health.record('failed', { reason: code });
        return new SendError(`WhatsApp rechazó el mensaje (error ${code}).`, 502);
    }

    return {
        start: connect,

        status() {
            return { connected, number: connected ? currentNumber() : null, health: health.snapshot() };
        },

        // QR para vincular desde WhatsApp → Dispositivos vinculados → Vincular dispositivo.
        qr() {
            return connected ? null : currentQr;
        },

        async send(phone, message) {
            if (!connected) {
                throw new SendError('WhatsApp no está conectado en el gateway.', 503);
            }

            if (health.isCritical()) {
                throw new SendError('Riesgo crítico de bloqueo: los envíos directos están pausados hasta que baje.', 423);
            }

            const [result] = (await sock.onWhatsApp(phone)) ?? [];
            if (!result?.exists) {
                throw new SendError(`El número ${phone} no tiene WhatsApp.`, 422);
            }

            const jid = result.jid;

            await sock.presenceSubscribe(jid).catch(() => {});
            await sock.sendPresenceUpdate('composing', jid).catch(() => {});
            await sleep(randomBetween(...typingMs));
            await sock.sendPresenceUpdate('paused', jid).catch(() => {});

            let sent;
            try {
                sent = await sock.sendMessage(jid, { text: message });
            } catch (err) {
                health.record('failed', { reason: 'send' });
                throw err;
            }
            const id = sent?.key?.id;

            if ((sent?.status ?? 0) < SERVER_ACK) {
                try {
                    await waitForAck(id);
                } catch (code) {
                    throw ackError(code);
                }
            }

            return { id };
        },
    };
}
