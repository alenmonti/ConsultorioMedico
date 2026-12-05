<?php

namespace App\Models;

use App\Models\Scopes\DelMedicoDelPaciente;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HistoriaClinica extends Model
{
    use HasFactory;

    public $table = 'historias_clinicas';

    protected $fillable = [
        'paciente_id',
        'fecha',

        'antecedentes',
        'toxicos',//
        'quirurgicos',//
        'alergias',//
        'vacunacion',//
        'medicacion',//

        'motivo',
        'examen_fisico',
        'evolucion',
        'diagnostico',
        'estudios',
        'tratamiento',
        'imagenes', //
        
        'resultados',
    ];

    protected $casts = [
        'imagenes' => 'array',
    ];

    protected static function booted(): void
    {
        // Cada médico ve solo las historias de sus pacientes.
        static::addGlobalScope(DelMedicoDelPaciente::class);
    }

    public function paciente()
    {
        return $this->belongsTo(Paciente::class);
    }
}
