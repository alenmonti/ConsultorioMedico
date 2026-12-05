<?php

namespace App\Http\Controllers\Portal;

use App\Enums\EstadosTurno;
use App\Enums\Roles;
use App\Enums\TipoTurno;
use App\Http\Controllers\Controller;
use App\Models\Paciente;
use App\Models\Practica;
use App\Models\Turno;
use App\Models\User;
use App\Notifications\TurnoSolicitadoNotification;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PortalTurnosController extends Controller
{
    public function index()
    {
        return view('portal.turnos', [
            'obrasSociales' => config('paciente.obras_sociales'),
        ]);
    }

    public function medicos()
    {
        $medicos = User::where('portal_turnos_activo', true)
            ->where('rol', Roles::Medico->value)
            ->select('id', 'name', 'surname', 'especialidad', 'descripcion', 'foto_portal', 'whatsapp')
            ->get()
            ->map(fn ($u) => [
                'id'          => $u->id,
                'nombre'      => $u->name . ' ' . $u->surname,
                'especialidad'=> $u->especialidad,
                'descripcion' => $u->descripcion,
                'foto'        => $u->foto_portal ? asset('storage/' . $u->foto_portal) : null,
                'whatsapp'    => $u->whatsapp,
            ]);

        return response()->json($medicos);
    }

    public function semana(Request $request, ScheduleService $schedule)
    {
        $request->validate([
            'medico_id' => $this->reglaMedicoDelPortal(),
            'desde'     => 'required|date',
        ]);

        $medico = User::findOrFail($request->medico_id);
        $desde  = Carbon::parse($request->desde)->startOfWeek(Carbon::MONDAY);
        $hasta  = $desde->copy()->endOfWeek(Carbon::SUNDAY);

        $diasNoDisponibles = $schedule->diasNoDisponibles($medico, $desde->format('Y-m-d'), $hasta->format('Y-m-d'), ignorarCancelados: true, portal: true);
        $mesesAbiertos     = $schedule->mesesAbiertos($medico, $desde->format('Y-m-d'), $hasta->format('Y-m-d'));

        $dias = [];
        $cursor = $desde->copy();
        $hoy = Carbon::today();

        while ($cursor <= $hasta) {
            $fechaStr   = $cursor->format('Y-m-d');
            $diaNombre  = $this->diaSemana($cursor->dayOfWeek);
            $pasado     = $cursor->lt($hoy);

            if ($pasado) {
                $estado = 'pasado';
                $slots = 0;
            } elseif (in_array($fechaStr, $diasNoDisponibles)) {
                // Un mes todavía no abierto siempre es 'cerrado', tenga o no horarios configurados.
                $mesAbierto = in_array("{$cursor->year}-{$cursor->month}", $mesesAbiertos, true);
                $horarioDelDia = $mesAbierto && $medico->horarios()
                    ->where('anio', $cursor->year)
                    ->where('mes', $cursor->month)
                    ->where('dia', $diaNombre)
                    ->where('activo_sistema', true)
                    ->where('activo_portal', true)
                    ->exists();
                $estado = $horarioDelDia ? 'lleno' : 'cerrado';
                $slots = 0;
            } else {
                $disponibles = $schedule->horariosDisponibles($medico, $fechaStr, ignorarCancelados: true, portal: true);
                $slots = count($disponibles);
                $estado = $slots <= 3 ? 'pocos' : 'libre';
            }

            $dias[] = [
                'fecha'  => $fechaStr,
                'nombre' => $this->nombreDia($cursor->dayOfWeek),
                'numero' => $cursor->day,
                'estado' => $estado,
                'slots'  => $slots,
            ];

            $cursor->addDay();
        }

        return response()->json([
            'semana_label'  => $desde->isoFormat('D MMM') . '–' . $hasta->isoFormat('D MMM'),
            'desde'         => $desde->format('Y-m-d'),
            'hasta'         => $hasta->format('Y-m-d'),
            'dias'          => $dias,
        ]);
    }

    public function disponibilidad(Request $request, ScheduleService $schedule)
    {
        $request->validate([
            'medico_id' => $this->reglaMedicoDelPortal(),
        ]);

        $medico = User::findOrFail($request->medico_id);
        $desde  = Carbon::today();
        $tope   = $desde->copy()->addMonths(6);

        $mesesAbiertos = $schedule->mesesAbiertos($medico, $desde->format('Y-m-d'), $tope->format('Y-m-d'));

        if (empty($mesesAbiertos)) {
            $hasta = $desde->copy()->endOfMonth();
        } else {
            [$anio, $mes] = explode('-', collect($mesesAbiertos)->sort()->last());
            $hasta = Carbon::createFromDate((int) $anio, (int) $mes, 1)->endOfMonth();
        }

        $data = $schedule->disponibilidadCompleta($medico, $desde->format('Y-m-d'), $hasta->format('Y-m-d'));

        return response()->json($data);
    }

    public function horarios(Request $request, ScheduleService $schedule)
    {
        $request->validate([
            'medico_id' => $this->reglaMedicoDelPortal(),
            'fecha'     => 'required|date',
        ]);

        $medico = User::findOrFail($request->medico_id);
        $slots  = $schedule->horariosDisponibles($medico, $request->fecha, ignorarCancelados: true);

        $manana = [];
        $tarde  = [];

        foreach (array_keys($slots) as $hora) {
            $h = (int) explode(':', $hora)[0];
            if ($h < 13) {
                $manana[] = $hora;
            } else {
                $tarde[] = $hora;
            }
        }

        $label = Carbon::parse($request->fecha)->isoFormat('dddd D [de] MMMM');

        return response()->json([
            'fecha_label' => mb_strtoupper($label),
            'manana'      => $manana,
            'tarde'       => $tarde,
        ]);
    }

    public function reservar(Request $request)
    {
        $data = $request->validate([
            'medico_id' => $this->reglaMedicoDelPortal(),
            'fecha'     => 'required|date|after_or_equal:today',
            'hora'      => 'required|date_format:H:i',
            'nombre'      => 'required|string|max:120',
            'apellido'    => 'required|string|max:120',
            'dni'         => ['required', 'regex:/^\d{7,8}$/'],
            'obra_social' => 'required|string|max:80',
            'afiliado'    => 'nullable|string|max:40',
            'whatsapp'    => ['required', 'regex:/^\d{10,11}$/'],
        ]);

        $data['nombre'] = trim($data['nombre']);
        $data['apellido'] = trim($data['apellido']);
        $data['obra_social'] = $this->normalizarObraSocial($data['obra_social']);
        $data['afiliado'] = $data['obra_social'] === 'particular' ? null : (trim($data['afiliado'] ?? '') ?: null);

        $medico = User::findOrFail($data['medico_id']);

        // Verify slot is still available (ignoring cancelled turnos)
        $disponibles = app(ScheduleService::class)->horariosDisponibles($medico, $data['fecha'], ignorarCancelados: true);
        if (!isset($disponibles[$data['hora']])) {
            return response()->json([
                'message' => 'Ese horario ya fue tomado por otra persona. Por favor, elegí otro horario.',
                'code'    => 'slot_taken',
            ], 409);
        }

        $notas = "Reserva web — Nombre: {$data['nombre']} {$data['apellido']} | DNI: {$data['dni']} | WhatsApp: {$data['whatsapp']}";

        $consulta = Practica::withoutGlobalScopes()
            ->where('medico_id', $medico->id)
            ->whereRaw('LOWER(nombre) = ?', ['consulta'])
            ->first();

        try {
            $paciente = null;
            $turno = DB::transaction(function () use ($medico, $data, $consulta, $notas, &$paciente) {
                // Remove any cancelled turno that occupies this slot
                Turno::withoutGlobalScopes()
                    ->where('medico_id', $medico->id)
                    ->where('fecha', $data['fecha'])
                    ->where('hora', $data['hora'])
                    ->where('estado', EstadosTurno::Cancelado)
                    ->delete();

                $paciente = $this->resolverPaciente($medico, $data);

                return Turno::withoutGlobalScopes()->create([
                    'medico_id'   => $medico->id,
                    'paciente_id' => $paciente->id,
                    'practica_id' => $consulta?->id,
                    'fecha'       => $data['fecha'],
                    'hora'        => $data['hora'],
                    'estado'      => EstadosTurno::Pendiente,
                    'tipo'        => TipoTurno::Turno,
                    'notas'       => $notas,
                    'origen'      => 'web',
                ]);
            });

            $medico->notify(new TurnoSolicitadoNotification(
                turno: $turno,
                datosWeb: $data,
                pacienteNuevo: $paciente->wasRecentlyCreated,
                camposCompletados: array_keys(array_diff_key($paciente->getChanges(), array_flip(['updated_at', 'created_at']))),
            ));
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE constraint failed') || $e->getCode() === '23000') {
                return response()->json([
                    'message' => 'Alguien más reservó este horario recién. Por favor, elegí otro horario.',
                    'code'    => 'slot_taken',
                ], 409);
            }
            throw $e;
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Solo médicos con el portal activo: los demás usuarios (médicos con el portal apagado,
     * secretarios, admin) no se pueden consultar ni reservar aunque se conozca su id.
     */
    private function reglaMedicoDelPortal(): array
    {
        return [
            'required',
            'integer',
            Rule::exists('users', 'id')
                ->where('rol', Roles::Medico->value)
                ->where('portal_turnos_activo', true),
        ];
    }

    private function diaSemana(int $dayOfWeek): string
    {
        return match ($dayOfWeek) {
            0 => 'domingo',
            1 => 'lunes',
            2 => 'martes',
            3 => 'miercoles',
            4 => 'jueves',
            5 => 'viernes',
            6 => 'sabado',
        };
    }

    private function nombreDia(int $dayOfWeek): string
    {
        return match ($dayOfWeek) {
            0 => 'DOM',
            1 => 'LUN',
            2 => 'MAR',
            3 => 'MIÉ',
            4 => 'JUE',
            5 => 'VIE',
            6 => 'SÁB',
        };
    }

    /**
     * Busca el paciente del médico por DNI. Si existe, solo completa los campos vacíos
     * (no pisa datos cargados por el consultorio). Si no existe, lo crea.
     */
    private function resolverPaciente(User $medico, array $data): Paciente
    {
        $paciente = Paciente::withoutGlobalScopes()
            ->where('medico_id', $medico->id)
            ->where('dni', $data['dni'])
            ->first();

        $datosWeb = [
            'nombre'      => $data['nombre'],
            'apellido'    => $data['apellido'],
            'telefono'    => $data['whatsapp'],
            'obra_social' => $data['obra_social'],
            'afiliado'    => $data['afiliado'],
        ];

        if (! $paciente) {
            return Paciente::withoutGlobalScopes()->create($datosWeb + [
                'dni'       => $data['dni'],
                'medico_id' => $medico->id,
            ]);
        }

        foreach ($datosWeb as $campo => $valor) {
            if (blank($paciente->{$campo}) && filled($valor)) {
                $paciente->{$campo} = $valor;
            }
        }
        $paciente->save();

        return $paciente;
    }

    /**
     * Mapea la obra social elegida a la clave de config/paciente.php si coincide
     * (por clave o por etiqueta); si es una "Otra" libre, la guarda tal cual en minúsculas.
     */
    private function normalizarObraSocial(string $obraSocial): string
    {
        $obraSocial = trim($obraSocial);
        $lista = config('paciente.obras_sociales');

        foreach ($lista as $clave => $etiqueta) {
            if (mb_strtolower($obraSocial) === $clave || mb_strtolower($obraSocial) === mb_strtolower($etiqueta)) {
                return $clave;
            }
        }

        return mb_strtolower($obraSocial);
    }
}
