<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registro de los mensajes enviados por el WhatsApp directo de cada médico.
     * Se usa para los límites por hora y por día.
     */
    public function up(): void
    {
        Schema::create('whatsapp_envios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medico_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('turno_id')->nullable()->constrained('turnos')->nullOnDelete();
            $table->string('telefono', 20);
            $table->string('message_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['medico_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_envios');
    }
};
