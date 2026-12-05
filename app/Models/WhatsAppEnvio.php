<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mensaje enviado por el WhatsApp directo de un médico (ver WhatsAppService).
 */
class WhatsAppEnvio extends Model
{
    protected $table = 'whatsapp_envios';

    public const UPDATED_AT = null;

    protected $fillable = [
        'medico_id',
        'user_id',
        'turno_id',
        'telefono',
        'message_id',
    ];

    public function medico(): BelongsTo
    {
        return $this->belongsTo(User::class, 'medico_id');
    }

    public function turno(): BelongsTo
    {
        return $this->belongsTo(Turno::class);
    }
}
