import { mkdir } from 'node:fs/promises';
import pino from 'pino';
import { createApp } from './app.js';
import { createHealthMonitor } from './health.js';
import { createSerialQueue } from './queue.js';
import { createSessionManager } from './sessions.js';
import { createWhatsApp } from './whatsapp.js';

const logger = pino({ level: process.env.LOG_LEVEL ?? 'info' });

const port = Number(process.env.PORT ?? 3000);
const authRoot = process.env.AUTH_DIR ?? './auth';
const seconds = (name, fallback) => Number(process.env[name] ?? fallback) * 1000;

await mkdir(authRoot, { recursive: true });

const sessions = createSessionManager({
    authRoot,
    logger,
    createClient: createWhatsApp,
    createHealth: createHealthMonitor,
    createQueue: (health) => createSerialQueue({
        gapMultiplier: () => health.gapMultiplier(),
        minGapMs: seconds('MIN_GAP_SECONDS', 5),
        maxGapMs: seconds('MAX_GAP_SECONDS', 12),
        maxPending: Number(process.env.MAX_PENDING ?? 3),
    }),
});

const app = createApp({
    sessions,
    apiToken: process.env.API_TOKEN,
    pairEnabled: process.env.PAIR_ENABLED !== 'false',
    logger,
});

const restored = await sessions.restore();
logger.info({ sessions: restored }, 'Sesiones restauradas');

app.listen(port, () => logger.info({ port }, 'Gateway escuchando'));
