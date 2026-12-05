import { timingSafeEqual } from 'node:crypto';
import express from 'express';
import QRCode from 'qrcode';
import { QueueFullError } from './queue.js';
import { SESSION_ID_REGEX } from './sessions.js';

const PHONE_REGEX = /^\d{10,15}$/;
const MAX_MESSAGE_LENGTH = 4_000;

function tokenMatches(received, expected) {
    const a = Buffer.from(received);
    const b = Buffer.from(expected);
    return a.length === b.length && timingSafeEqual(a, b);
}

const digits = (value) => String(value ?? '').replace(/\D/g, '');

/**
 * App HTTP del gateway. Recibe el administrador de sesiones por parámetro
 * para poder testearla sin conexión real.
 */
export function createApp({ sessions, apiToken, pairEnabled = true, logger }) {
    if (!apiToken) {
        throw new Error('API_TOKEN es obligatorio');
    }

    const app = express();
    app.disable('x-powered-by');
    app.use(express.json({ limit: '32kb' }));

    app.use((req, res, next) => {
        const header = req.get('authorization') ?? '';
        const token = header.startsWith('Bearer ') ? header.slice(7) : '';

        if (!token || !tokenMatches(token, apiToken)) {
            return res.status(401).json({ success: false, error: 'No autorizado' });
        }

        next();
    });

    const router = express.Router();

    router.param('id', (req, res, next, id) => {
        if (!SESSION_ID_REGEX.test(id)) {
            return res.status(422).json({ success: false, error: 'Sesión inválida' });
        }
        next();
    });

    router.get('/:id/status', async (req, res) => {
        const session = sessions.get(req.params.id);
        if (session) {
            return res.json(session.wa.status());
        }

        const health = await sessions.health(req.params.id);
        res.json({ connected: false, number: null, health: health ? health.snapshot() : null });
    });

    router.post('/:id/send', async (req, res) => {
        const { id } = req.params;
        const phone = digits(req.body?.phone);
        const message = typeof req.body?.message === 'string' ? req.body.message.trim() : '';

        if (!PHONE_REGEX.test(phone)) {
            return res.status(422).json({ success: false, error: 'Teléfono inválido' });
        }
        if (!message || message.length > MAX_MESSAGE_LENGTH) {
            return res.status(422).json({ success: false, error: 'Mensaje vacío o demasiado largo' });
        }

        const session = sessions.get(id);
        if (!session) {
            return res.status(503).json({ success: false, error: 'No hay un WhatsApp vinculado para este médico.' });
        }

        try {
            const { id: messageId } = await session.queue.push(() => session.wa.send(phone, message));
            logger.info({ session: id, phone, messageId }, 'Mensaje enviado');
            res.json({ success: true, id: messageId });
        } catch (err) {
            const status = err instanceof QueueFullError ? 429 : (err.status ?? 500);
            logger.error({ session: id, phone, status, err: err.message }, 'Error al enviar');
            res.status(status).json({
                success: false,
                error: status === 500 ? 'Error interno al enviar el mensaje' : err.message,
            });
        }
    });

    // Inicia la sesión si no está corriendo y devuelve el QR actual para vincular.
    router.get('/:id/qr', async (req, res) => {
        if (!pairEnabled) {
            return res.status(403).json({ error: 'La vinculación está deshabilitada (PAIR_ENABLED=false).' });
        }

        const { wa } = sessions.ensure(req.params.id);
        const { connected } = wa.status();
        const qr = connected ? null : wa.qr();

        res.json({
            connected,
            qr: qr ? await QRCode.toDataURL(qr, { margin: 1, width: 320 }) : null,
        });
    });

    app.use('/sessions', router);

    app.use((req, res) => {
        res.status(404).json({ success: false, error: 'Ruta inexistente' });
    });

    // JSON mal formado y otros errores de express.
    app.use((err, req, res, next) => {
        res.status(err.status ?? 500).json({ success: false, error: 'Request inválido' });
    });

    return app;
}
