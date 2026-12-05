# whatsapp-gateway

Gateway HTTP → WhatsApp con [Baileys](https://github.com/WhiskeySockets/Baileys) (sin Chrome). Funciona como **dispositivo vinculado** del número del consultorio. Lo usa el botón **"Enviar directo"** de Recordatorios a través de `App\Services\WhatsAppService`.

```
Laravel (Donweb) ─HTTPS─> Cloudflare Tunnel ─> NPM (192.168.1.40:80) ─> gateway (192.168.1.40:3000) ─> WhatsApp
```

## Sesiones (multi-tenant)

Cada médico tiene **su propio número** vinculado: una sesión por médico, con id `{WHATSAPP_SESSION_PREFIX}{medico_id}` (p. ej. `medico-12`; local usa `local-medico-12` para no chocar con producción). Cada sesión guarda sus credenciales en `auth/<id>/` y tiene su propia cola anti-bloqueo. Los secretarios envían por el número de su médico; el admin, por el del médico de cada turno.

- Al arrancar se restauran las sesiones con credenciales guardadas.
- Una sesión sin vincular se crea al pedir el QR y se apaga sola si nadie lo escanea (~5 min) o si el celular la desvincula.

## API

Todas las rutas requieren `Authorization: Bearer <API_TOKEN>`. `{id}`: `^[a-z0-9][a-z0-9_-]{0,63}$`.

| Método | Ruta | Body | Respuesta |
|---|---|---|---|
| `GET` | `/sessions/{id}/status` | — | `{ "connected": true, "number": "54911..." }` (`false`/`null` si la sesión no existe) |
| `POST` | `/sessions/{id}/send` | `{ "phone": "5491112345678", "message": "texto" }` | `200 { "success": true, "id": "..." }` / `4xx-5xx { "success": false, "error": "..." }` |
| `GET` | `/sessions/{id}/qr` | — | `{ "connected": false, "qr": "data:image/png;base64,..." }` (inicia la sesión si hace falta) |

Errores de `send`: `422` número sin WhatsApp o datos inválidos, `423` riesgo crítico o bloqueo a contactos nuevos (463), `429` cola llena, `502` WhatsApp rechazó el mensaje, `503` sin número vinculado o desconectado, `504` WhatsApp no confirmó el envío (revisar el chat antes de reenviar).

Anti-bloqueo (por sesión): un mensaje por request, cola serial con pausa aleatoria (`MIN_GAP_SECONDS`–`MAX_GAP_SECONDS`) y "escribiendo…" de 2–4 s antes de cada envío. Responde recién cuando el servidor de WhatsApp confirma la recepción (ack). Los **límites por hora y por día** (20/100 por defecto) los controla Laravel (`WHATSAPP_LIMITE_HORA`, `WHATSAPP_LIMITE_DIA`, tabla `whatsapp_envios`).

## Monitor de salud (riesgo de bloqueo)

Cada número acumula un puntaje de riesgo (0–100) con las señales de posible bloqueo. Los puntos bajan a la mitad cada 6 h y el historial se guarda en `auth/<id>.health.json` (sobrevive reinicios y desvinculaciones). Al **volver a vincular** el número, arranca de cero.

| Señal | Puntos | Cuándo |
|---|---|---|
| Desconexión inesperada | +15 (+30 si se repite en 10 min) | Corte de un número vinculado (no cuenta el reinicio tras vincular) |
| 403 Forbidden | +40 | WhatsApp rechaza la conexión |
| 401 Logged out | +60 | Sesión cerrada (desvinculada desde el celular o posible bloqueo) |
| 463 Reachout timelock | +25 | WhatsApp rechaza un mensaje por bloqueo temporal a contactos nuevos |
| Mensaje fallido | +20 | WhatsApp rechaza el mensaje o no confirma el envío |

| Nivel | Puntaje | Efecto |
|---|---|---|
| Bajo | 0–29 | Normal |
| Medio | 30–59 | Pausas ×2; Laravel baja los límites al 50 % |
| Alto | 60–84 | Pausas ×5; límites al 20 % |
| Crítico | 85–100 | El gateway rechaza los envíos (`423`) hasta que baje |

`GET /sessions/{id}/status` devuelve `health: { score, level, limitFactor, signals, timelockUntil }`; Recordatorios lo muestra como "Riesgo: …". Los puntajes son heurísticos: WhatsApp no publica criterios oficiales.

## Deploy (homeserver)

Vive en `~/server/whatsapp-gateway` de `192.168.1.40`.

```bash
cp .env.example .env            # completar API_TOKEN (openssl rand -hex 32)
docker compose up -d --build
docker logs -f whatsapp-gateway
```

Las sesiones quedan en `./auth/<id>/` (sobreviven reinicios). Para actualizar Baileys: `npm update baileys` acá, copiar y `docker compose up -d --build`.

## Vincular el número

Cada **médico** vincula el suyo desde la web: Recordatorios → botón **"WhatsApp directo: desconectado"** → escanear el QR desde **WhatsApp → Dispositivos vinculados → Vincular dispositivo**. El QR se refresca solo y el modal se cierra al vincular. Secretarios y admin no pueden vincular.

La vinculación **por código** no se usa: está rota en Baileys 7.0.2 (WhatsApp cambió el aviso `link_code_companion_reg` y Baileys falla con `Invalid buffer`; issues #2600 / #2488 de WhiskeySockets/Baileys). Revisar al actualizar Baileys.

Si el celular desvincula la sesión, el gateway borra sus credenciales y la apaga: el médico vuelve a escanear el QR. WhatsApp desvincula dispositivos si el celular pasa ~14 días sin conectarse. `PAIR_ENABLED=false` deshabilita `/qr`.

## Cloudflare Access (recomendado)

En Zero Trust: crear un **Service Token** y una aplicación Self-hosted para `wsp.bewit.com.ar` con política **Service Auth** que incluya ese token. Cargar en Laravel `WHATSAPP_CF_ACCESS_CLIENT_ID` / `WHATSAPP_CF_ACCESS_CLIENT_SECRET`. Sin esos headers Cloudflare responde 403 antes de llegar al homeserver.

## Tests

```bash
npm install && npm test
```
