<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Datos del consultorio de cada médico que se usan en los mensajes a pacientes
     * (antes estaban fijos en el código para el consultorio Monti).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('nombre_consultorio', 120)->nullable()->after('alias_pago');
            $table->string('titulo_profesional', 10)->nullable()->after('nombre_consultorio');
            $table->string('direccion_consultorio', 200)->nullable()->after('titulo_profesional');
            $table->string('indicaciones_llegada', 300)->nullable()->after('direccion_consultorio');
            $table->string('cbu', 22)->nullable()->after('indicaciones_llegada');
            $table->string('titular_cuenta', 120)->nullable()->after('cbu');
        });

        // Los médicos existentes mandaban estos datos en sus mensajes: se conservan
        // para que no cambie nada. Cada médico los puede editar en Configuración.
        DB::table('users')->where('rol', 'medico')->update([
            'nombre_consultorio' => 'Consultorio Monti',
            'titulo_profesional' => 'Dra.',
            'direccion_consultorio' => 'Conesa 849, timbre 4F, Muñiz.',
            'indicaciones_llegada' => 'Al llegar, toque el timbre para que puedan bajar a abrirle.',
            'cbu' => '0140029803505567741050',
            'titular_cuenta' => 'Mailin Monti',
        ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'nombre_consultorio',
                'titulo_profesional',
                'direccion_consultorio',
                'indicaciones_llegada',
                'cbu',
                'titular_cuenta',
            ]);
        });
    }
};
