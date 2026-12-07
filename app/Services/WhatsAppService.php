<?php

namespace App\Services;

use App\Models\WhatsAppEnvio;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente del gateway propio de WhatsApp (whatsapp-gateway/, corre en el homeserver).
 *
 * Cada médico tiene su propio número vinculado (una sesión en el gateway); sus secretarios
 * envían por el número del médico. Los límites por hora y por día son por médico.
 */
class WhatsAppService
{
    private const STATUS_CACHE_SECONDS = 30;

    // El gateway espera entre mensajes y simula "escribiendo…" antes de enviar,
    // así que un envío puede tardar ~30 s si hay otro en curso.
    private const SEND_TIMEOUT_SECONDS = 45;

    public function isConfigured(): bool
    {
        return config('services.whatsapp.habilitado')
            && filled(config('services.whatsapp.url')) && filled(config('services.whatsapp.token'));
    }

    /**
     * Envía el mensaje por el número del médico y lo registra. Solo vuelve cuando
     * WhatsApp confirmó la recepción. Devuelve el id del mensaje.
     *
     * @throws WhatsAppException
     */
    public function send(int $medicoId, string $phone, string $message, ?int $turnoId = null): string
    {
        if (! $this->isConfigured()) {
            throw new WhatsAppException('El envío directo de WhatsApp no está configurado.');
        }

        $this->verificarLimites($medicoId);

        $phone = $this->normalizePhone($phone);

        try {
            $response = $this->request(self::SEND_TIMEOUT_SECONDS)->post($this->path($medicoId, 'send'), [
                'phone' => $phone,
                'message' => $message,
            ]);
        } catch (ConnectionException $e) {
            Log::error('WhatsApp gateway inaccesible', ['medico_id' => $medicoId, 'phone' => $phone, 'error' => $e->getMessage()]);
            $this->forgetStatus($medicoId);

            throw new WhatsAppException('No se pudo contactar al servidor de WhatsApp.', previous: $e);
        }

        if (! $response->successful() || ! $response->json('success')) {
            Log::error('WhatsApp send failed', [
                'medico_id' => $medicoId,
                'phone' => $phone,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            if (in_array($response->status(), [401, 403, 423, 502, 503, 504], true)) {
                $this->forgetStatus($medicoId);
            }

            throw new WhatsAppException($this->errorMessage($response->status(), $response->json('error')));
        }

        $messageId = (string) $response->json('id');

        WhatsAppEnvio::create([
            'medico_id' => $medicoId,
            'user_id' => auth()->id(),
            'turno_id' => $turnoId,
            'telefono' => $phone,
            'message_id' => $messageId,
        ]);

        return $messageId;
    }

    /**
     * Mensajes enviados y restantes del médico: últimos 60 minutos y día calendario.
     * Los límites se reducen según el riesgo de bloqueo que informa el gateway
     * (medio: 50 %, alto: 20 %, crítico: 0).
     *
     * @return array{hora: int, dia: int, limite_hora: int, limite_dia: int, restantes_hora: int, restantes_dia: int, riesgo: string}
     */
    public function uso(int $medicoId): array
    {
        $salud = $this->salud($medicoId);
        $factor = (float) ($salud['limitFactor'] ?? 1);

        $limiteHora = (int) floor(config('services.whatsapp.limite_hora') * $factor);
        $limiteDia = (int) floor(config('services.whatsapp.limite_dia') * $factor);

        $inicioDelDia = Carbon::now(config('services.whatsapp.zona_horaria'))
            ->startOfDay()
            ->setTimezone(config('app.timezone'));

        $envios = WhatsAppEnvio::query()->where('medico_id', $medicoId);

        $hora = (clone $envios)->where('created_at', '>=', now()->subHour())->count();
        $dia = (clone $envios)->where('created_at', '>=', $inicioDelDia)->count();

        return [
            'hora' => $hora,
            'dia' => $dia,
            'limite_hora' => $limiteHora,
            'limite_dia' => $limiteDia,
            'restantes_hora' => max(0, $limiteHora - $hora),
            'restantes_dia' => max(0, $limiteDia - $dia),
            'riesgo' => $salud['level'] ?? 'low',
        ];
    }

    /**
     * Motivo por el que el médico no puede enviar ahora por límite o riesgo, o null si puede.
     */
    public function motivoLimite(int $medicoId): ?string
    {
        $uso = $this->uso($medicoId);
        $reducido = $uso['riesgo'] === 'low' ? '' : ' (reducido por riesgo de bloqueo)';

        return match (true) {
            $uso['riesgo'] === 'critical' => 'Riesgo crítico de bloqueo: los envíos directos están pausados hasta que baje.',
            $uso['restantes_dia'] === 0 => "Se alcanzó el límite de {$uso['limite_dia']} mensajes por día{$reducido}.",
            $uso['restantes_hora'] === 0 => "Se alcanzó el límite de {$uso['limite_hora']} mensajes por hora{$reducido}.",
            default => null,
        };
    }

    /**
     * Riesgo de bloqueo del número según el gateway, o null si no hay datos.
     *
     * @return array{score: int, level: string, limitFactor: float, signals: array<string, int>, timelockUntil: ?string}|null
     */
    public function salud(int $medicoId): ?array
    {
        $salud = $this->status($medicoId)['health'] ?? null;

        return is_array($salud) && isset($salud['level']) ? $salud : null;
    }

    /**
     * QR actual para vincular el número del médico (WhatsApp → Dispositivos vinculados →
     * Vincular dispositivo). Si la sesión no existe, el gateway la crea.
     *
     * @return array{connected: bool, qr: ?string} qr es un data URL de imagen PNG
     *
     * @throws WhatsAppException
     */
    public function qr(int $medicoId): array
    {
        if (! $this->isConfigured()) {
            throw new WhatsAppException('El envío directo de WhatsApp no está configurado.');
        }

        try {
            $response = $this->request(10)->get($this->path($medicoId, 'qr'));
        } catch (ConnectionException $e) {
            throw new WhatsAppException('No se pudo contactar al servidor de WhatsApp.', previous: $e);
        }

        if (! $response->successful()) {
            throw new WhatsAppException($this->errorMessage($response->status(), $response->json('error')));
        }

        $conectado = $response->json('connected') === true;
        $qr = $response->json('qr');

        if ($conectado) {
            $this->forgetStatus($medicoId);
        }

        return [
            'connected' => $conectado,
            'qr' => is_string($qr) && str_starts_with($qr, 'data:image/png;base64,') ? $qr : null,
        ];
    }

    /**
     * Estado de la conexión del número del médico, cacheado unos segundos.
     *
     * @return array{connected: bool, number: ?string, health: ?array}
     */
    public function status(int $medicoId, bool $fresh = false): array
    {
        if (! $this->isConfigured()) {
            return ['connected' => false, 'number' => null, 'health' => null];
        }

        if ($fresh) {
            $this->forgetStatus($medicoId);
        }

        return Cache::remember($this->statusCacheKey($medicoId), self::STATUS_CACHE_SECONDS, function () use ($medicoId) {
            try {
                $response = $this->request(5)->get($this->path($medicoId, 'status'));
            } catch (ConnectionException) {
                return ['connected' => false, 'number' => null, 'health' => null];
            }

            return [
                'connected' => $response->successful() && $response->json('connected') === true,
                'number' => $response->json('number'),
                'health' => $response->successful() ? $response->json('health') : null,
            ];
        });
    }

    public function sessionId(int $medicoId): string
    {
        return config('services.whatsapp.session_prefix') . $medicoId;
    }

    public function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        // Ya viene con código de país (54) y el 9 de celulares.
        if (strlen($digits) === 13 && str_starts_with($digits, '549')) {
            return $digits;
        }

        // Con código de país pero sin el 9.
        if (strlen($digits) === 12 && str_starts_with($digits, '54')) {
            return '549' . substr($digits, 2);
        }

        // Formato guardado en pacientes: código de área + número, opcionalmente con el 0 adelante.
        return '549' . ltrim($digits, '0');
    }

    /**
     * @throws WhatsAppException
     */
    private function verificarLimites(int $medicoId): void
    {
        if ($motivo = $this->motivoLimite($medicoId)) {
            throw new WhatsAppException($motivo);
        }
    }

    private function path(int $medicoId, string $accion): string
    {
        return '/sessions/' . rawurlencode($this->sessionId($medicoId)) . '/' . $accion;
    }

    private function statusCacheKey(int $medicoId): string
    {
        return 'whatsapp.gateway.status.' . $this->sessionId($medicoId);
    }

    private function forgetStatus(int $medicoId): void
    {
        Cache::forget($this->statusCacheKey($medicoId));
    }

    private function request(int $timeout): PendingRequest
    {
        $headers = array_filter([
            'CF-Access-Client-Id' => config('services.whatsapp.cf_access_client_id'),
            'CF-Access-Client-Secret' => config('services.whatsapp.cf_access_client_secret'),
        ]);

        return Http::baseUrl(rtrim(config('services.whatsapp.url'), '/'))
            ->withToken(config('services.whatsapp.token'))
            ->withHeaders($headers)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout($timeout);
    }

    private function errorMessage(int $status, ?string $error): string
    {
        return match (true) {
            $status === 401, $status === 403 => 'El servidor de WhatsApp rechazó las credenciales.',
            $status === 429 => 'Hay otros mensajes enviándose. Probá de nuevo en unos segundos.',
            filled($error) => $error,
            default => "El servidor de WhatsApp respondió con error ({$status}).",
        };
    }
}
