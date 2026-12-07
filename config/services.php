<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'whatsapp' => [
        // Interruptor del envío directo por el gateway (botón "Enviar directo", estado,
        // contador y vinculación por QR). Apagado: Recordatorios solo abre el chat de WhatsApp.
        'habilitado' => (bool) env('WHATSAPP_HABILITADO', false),
        'url' => env('WHATSAPP_API_URL', 'https://wsp.bewit.com.ar'),
        'token' => env('WHATSAPP_API_TOKEN', ''),
        // Service token de Cloudflare Access (opcional) para el hostname del gateway.
        'cf_access_client_id' => env('WHATSAPP_CF_ACCESS_CLIENT_ID'),
        'cf_access_client_secret' => env('WHATSAPP_CF_ACCESS_CLIENT_SECRET'),
        // Cada médico tiene su sesión en el gateway: "{prefijo}{medico_id}". Usar un prefijo
        // distinto por entorno (local/producción) si comparten el mismo gateway.
        'session_prefix' => env('WHATSAPP_SESSION_PREFIX', 'medico-'),
        // Límites anti-bloqueo por número: últimos 60 minutos y día calendario.
        'limite_hora' => (int) env('WHATSAPP_LIMITE_HORA', 20),
        'limite_dia' => (int) env('WHATSAPP_LIMITE_DIA', 100),
        'zona_horaria' => env('WHATSAPP_ZONA_HORARIA', 'America/Argentina/Buenos_Aires'),
    ],

];
