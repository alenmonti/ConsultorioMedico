<?php

namespace Tests\Feature;

use App\Enums\EstadosTurno;
use App\Enums\Roles;
use App\Enums\TipoTurno;
use App\Filament\Resources\RecordatoriosResource\Pages\ListRecordatorios;
use App\Models\Paciente;
use App\Models\Turno;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecordatorioSemanaTabTest extends TestCase
{
    use RefreshDatabase;

    private User $medico;

    private Paciente $paciente;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2024-06-10 10:00:00'); // lunes

        $this->medico = User::factory()->make(['rol' => Roles::Medico]);
        $this->medico->saveQuietly();
        $this->medico->forceFill(['medico_id' => $this->medico->id])->saveQuietly();
        $this->medico = $this->medico->fresh();

        $this->paciente = Paciente::create([
            'nombre' => 'Test', 'apellido' => 'Paciente', 'dni' => '99887766', 'medico_id' => $this->medico->id,
        ]);

        $this->actingAs($this->medico);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_incluye_turnos_despues_de_la_ventana_de_48hs_y_hasta_7_dias(): void
    {
        // Lunes 10: ventana 48hs = mar 11 y mié 12. Semana = jue 13 a lun 17.
        $jueves = $this->crearTurno('2024-06-13');
        $lunesSiguiente = $this->crearTurno('2024-06-17');

        $ids = $this->query()->pluck('id');

        $this->assertTrue($ids->contains($jueves->id));
        $this->assertTrue($ids->contains($lunesSiguiente->id));
    }

    public function test_excluye_turnos_en_ventana_de_48hs_y_mas_alla_de_7_dias(): void
    {
        $this->crearTurno('2024-06-11');
        $this->crearTurno('2024-06-12');
        $this->crearTurno('2024-06-18');

        $this->assertCount(0, $this->query()->get());
    }

    public function test_salta_domingo_al_calcular_ventana_de_48hs(): void
    {
        Carbon::setTestNow('2024-06-14 10:00:00'); // viernes: 48hs = sáb 15 y lun 17

        $lunes = $this->crearTurno('2024-06-17');
        $martes = $this->crearTurno('2024-06-18');
        $viernes = $this->crearTurno('2024-06-21');

        $ids = $this->query()->pluck('id');

        $this->assertFalse($ids->contains($lunes->id));
        $this->assertTrue($ids->contains($martes->id));
        $this->assertTrue($ids->contains($viernes->id));
    }

    public function test_excluye_ya_enviados_y_no_pendientes(): void
    {
        $this->crearTurno('2024-06-13', ['recordatorio_semana_enviado_at' => now()]);
        $this->crearTurno('2024-06-14', ['recordatorio_enviado_at' => now()]);
        $this->crearTurno('2024-06-15', ['estado' => EstadosTurno::Cancelado]);

        $this->assertCount(0, $this->query()->get());
    }

    private function query()
    {
        return ListRecordatorios::queryRecordatorioSemana(Turno::query());
    }

    private function crearTurno(string $fecha, array $overrides = []): Turno
    {
        return Turno::create(array_merge([
            'paciente_id' => $this->paciente->id,
            'medico_id' => $this->medico->id,
            'fecha' => $fecha,
            'hora' => '10:00',
            'estado' => EstadosTurno::Pendiente,
            'tipo' => TipoTurno::Turno,
        ], $overrides));
    }
}
