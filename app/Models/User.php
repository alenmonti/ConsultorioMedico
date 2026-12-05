<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Roles;
use App\Services\ScheduleService;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements FilamentUser, HasAvatar
{
    use HasFactory, Notifiable;

    public function getFilamentAvatarUrl(): string
    {
        return 'https://ui-avatars.com/api/?name='.$this->name.'&length=1&color=ffffff&rounded=false&background=166FA3 ';
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'surname',
        'email',
        'rol',
        'medico_id',
        'password',
        'especialidad',
        'descripcion',
        'foto_portal',
        'whatsapp',
        'monto_senia',
        'alias_pago',
        'nombre_consultorio',
        'titulo_profesional',
        'direccion_consultorio',
        'indicaciones_llegada',
        'cbu',
        'titular_cuenta',
        'resumen_diario_turnos',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'rol' => Roles::class,
            'resumen_diario_turnos' => 'boolean',
        ];
    }

    public const TITULOS_PROFESIONALES = ['Dra.' => 'Dra.', 'Dr.' => 'Dr.', 'Lic.' => 'Lic.'];

    /**
     * Nombre con título y especialidad, como aparece en los mensajes: "Dra. Ana López (Pediatría)".
     */
    public function nombreProfesional(): string
    {
        $nombre = trim(implode(' ', array_filter([$this->titulo_profesional, $this->name, $this->surname])));

        return $this->especialidad ? "{$nombre} ({$this->especialidad})" : $nombre;
    }

    /**
     * Artículo para "turno con la Dra. …" según el título; vacío si no corresponde.
     */
    public function articuloProfesional(): string
    {
        return match ($this->titulo_profesional) {
            'Dra.' => 'la ',
            'Dr.' => 'el ',
            default => '',
        };
    }

    /**
     * Nombre del consultorio para firmar mensajes y páginas; si no está cargado, el del médico.
     */
    public function nombreConsultorio(): string
    {
        return $this->nombre_consultorio ?: $this->nombreProfesional();
    }

    public function turnos()
    {
        return $this->hasMany(Turno::class, 'medico_id', 'id');
    }

    public function pacientes()
    {
        return $this->hasMany(Paciente::class);
    }

    public function horarios()
    {
        return $this->hasMany(Horario::class, 'medico_id', 'id');
    }

    public function practicas()
    {
        return $this->hasMany(Practica::class, 'medico_id', 'id');
    }

    public function medico()
    {
        return $this->belongsTo(User::class, 'medico_id', 'id');
    }

    public function horariosDisponibles($fecha, $turnoTipo = 'turno', $duracion = 20, $turnoIdExcluir = null)
    {
        return app(ScheduleService::class)->horariosDisponibles($this, $fecha, $turnoTipo, $duracion, turnoIdExcluir: $turnoIdExcluir);
    }

    public function diasNoDisponibles($desde, $hasta)
    {
        return app(ScheduleService::class)->diasNoDisponibles($this, $desde, $hasta);
    }

    public function diasSinSlots($desde, $hasta)
    {
        return app(ScheduleService::class)->diasSinSlots($this, $desde, $hasta);
    }
}
