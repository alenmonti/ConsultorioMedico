<?php

namespace App\Services;

use RuntimeException;

/**
 * Error al enviar por el gateway de WhatsApp. El mensaje es apto para mostrarse al usuario.
 */
class WhatsAppException extends RuntimeException {}
