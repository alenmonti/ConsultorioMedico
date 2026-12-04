<?php

namespace App\Notifications;

use App\Filament\Resources\RecordatoriosResource;
use App\Models\Paciente;
use App\Models\Turno;
use Carbon\Carbon;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Notification;

class TurnoSolicitadoNotification extends Notification
{
    private const ETIQUETAS_CAMPOS = [
        'nombre'      => 'nombre',
        'apellido'    => 'apellido',
        'telefono'    => 'teléfono',
        'obra_social' => 'obra social',
        'afiliado'    => 'nro de afiliado',
    ];

    /**
     * @param  array  $datosWeb  Datos que cargó el paciente en el portal.
     * @param  bool|null  $pacienteNuevo  true si se creó el paciente, false si se asoció a uno existente.
     * @param  string[]  $camposCompletados  Campos vacíos del paciente existente que se completaron con los datos web.
     */
    public function __construct(
        private Turno $turno,
        private array $datosWeb = [],
        private ?bool $pacienteNuevo = null,
        private array $camposCompletados = [],
    ) {}

    public function via(mixed $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(mixed $notifiable): array
    {
        $turno = $this->turno;
        $fecha = Carbon::parse($turno->fecha)->format('d/m/Y');

        $body = "Se pidió un turno desde el portal para el {$fecha} a las {$turno->hora} hs.";

        if ($this->datosWeb) {
            $body .= '<br><br>' . $this->datosPacienteHtml() . '<br><br>' . $this->estadoPacienteHtml();
        }

        return FilamentNotification::make()
            ->title('Nueva solicitud de turno')
            ->body($body)
            ->icon('heroicon-o-calendar-days')
            ->iconColor('warning')
            ->actions([
                Action::make('ver')
                    ->label('Ver turnos')
                    ->url(RecordatoriosResource::getUrl('index', ['activeTab' => 'sin_informar']))
                    ->markAsRead(),
            ])
            ->getDatabaseMessage();
    }

    private function datosPacienteHtml(): string
    {
        $d = $this->datosWeb;
        $obraSocial = config('paciente.obras_sociales')[$d['obra_social'] ?? ''] ?? ucfirst($d['obra_social'] ?? '');

        $lineas = [
            '<strong>' . e(trim(($d['apellido'] ?? '') . ', ' . ($d['nombre'] ?? ''), ', ')) . '</strong>',
            'DNI: ' . e($d['dni'] ?? '—'),
            'Obra social: ' . e($obraSocial ?: '—') . (filled($d['afiliado'] ?? null) ? ' (afiliado ' . e($d['afiliado']) . ')' : ''),
            'WhatsApp: ' . e($d['whatsapp'] ?? '—'),
        ];

        return implode('<br>', $lineas);
    }

    private function estadoPacienteHtml(): string
    {
        if ($this->pacienteNuevo === null) {
            return '';
        }

        if ($this->pacienteNuevo) {
            return '<strong>Paciente nuevo:</strong> se creó con estos datos.';
        }

        $texto = '<strong>Paciente existente:</strong> se asoció por DNI.';

        if ($this->camposCompletados) {
            $campos = collect($this->camposCompletados)
                ->map(fn ($c) => self::ETIQUETAS_CAMPOS[$c] ?? $c)
                ->implode(', ');
            $texto .= " Se completó: {$campos}.";
        }

        $paciente = Paciente::withoutGlobalScopes()->find($this->turno->paciente_id);
        $nombreWeb = mb_strtolower(trim(($this->datosWeb['apellido'] ?? '') . ' ' . ($this->datosWeb['nombre'] ?? '')));
        if ($paciente && mb_strtolower(trim("{$paciente->apellido} {$paciente->nombre}")) !== $nombreWeb) {
            $texto .= '<br>En el sistema figura como <strong>' . e("{$paciente->apellido}, {$paciente->nombre}") . '</strong>.';
        }

        return $texto;
    }
}
