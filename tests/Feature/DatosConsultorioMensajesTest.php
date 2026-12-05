<?php

namespace Tests\Feature;

use App\Enums\EstadosTurno;
use App\Enums\Roles;
use App\Enums\TipoTurno;
use App\Filament\Pages\PerfilPortalPage;
use App\Filament\Resources\RecordatoriosResource\Pages\ListRecordatorios;
use App\Models\Paciente;
use App\Models\Turno;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DatosConsultorioMensajesTest extends TestCase
{
    use RefreshDatabase;

    private const DATOS_LOPEZ = [
        'nombre_consultorio' => 'Consultorio López',
        'titulo_profesional' => 'Dr.',
        'direccion_consultorio' => 'Av. Rivadavia 1234, 2° B, CABA.',
        'indicaciones_llegada' => 'Anunciarse en recepción.',
        'cbu' => '1234567890123456789012',
        'titular_cuenta' => 'Pedro López',
        'alias_pago' => 'consultorio.lopez',
        'monto_senia' => 5000,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2024-06-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_los_mensajes_usan_los_datos_del_medico_del_turno(): void
    {
        $turno = $this->crearTurno($this->crearMedico(['name' => 'Pedro', 'surname' => 'López', 'especialidad' => 'Clínica'] + self::DATOS_LOPEZ));

        $aviso = ListRecordatorios::mensajeAvisoAsignacion($turno);
        $this->assertStringContainsString('su turno con el *Dr. Pedro López (Clínica)* quedó asignado', $aviso);
        $this->assertStringContainsString("*Av. Rivadavia 1234, 2° B, CABA.*\nAnunciarse en recepción.\n", $aviso);
        $this->assertStringEndsWith('*Consultorio López.*', $aviso);

        $senia = ListRecordatorios::mensajeSenia($turno);
        $this->assertStringContainsString('una seña de *$5000*', $senia);
        $this->assertStringContainsString("Alias: *consultorio.lopez*\nCBU: *1234567890123456789012*\nTitular de la cuenta: *Pedro López*\n", $senia);

        foreach ([$aviso, $senia, ListRecordatorios::mensajeRecordatorio($turno, 'TOK'), ListRecordatorios::mensajeRecordatorioSemana($turno), ListRecordatorios::mensajeCancelacionFaltaPago($turno)] as $mensaje) {
            $this->assertStringNotContainsString('Monti', $mensaje);
            $this->assertStringNotContainsString('Conesa', $mensaje);
        }
    }

    public function test_omite_los_datos_que_el_medico_no_cargo(): void
    {
        $turno = $this->crearTurno($this->crearMedico(['name' => 'Ana', 'surname' => 'Gómez']));

        $aviso = ListRecordatorios::mensajeAvisoAsignacion($turno);
        $this->assertStringContainsString("su turno con *Ana Gómez* quedó asignado correctamente.\n\n*20/06/2024 a las 10:00 hs*\nSi por algún motivo", $aviso);
        // Sin nombre de consultorio firma con el nombre del médico.
        $this->assertStringEndsWith('*Ana Gómez.*', $aviso);

        $senia = ListRecordatorios::mensajeSenia($turno);
        $this->assertStringNotContainsString('Información bancaria', $senia);
        $this->assertStringContainsString("del valor total.\n\nPor favor, envíe el comprobante", $senia);

        $semana = ListRecordatorios::mensajeRecordatorioSemana($turno);
        $this->assertStringContainsString("*20/06/2024 a las 10:00 hs*\n\nUnos días antes", $semana);
    }

    public function test_senia_usa_los_datos_del_medico_aunque_envie_un_secretario(): void
    {
        $medico = $this->crearMedico(self::DATOS_LOPEZ);
        $secretario = User::factory()->make(['rol' => Roles::Secretario, 'medico_id' => $medico->id, 'monto_senia' => null, 'alias_pago' => null]);
        $secretario->saveQuietly();
        $this->actingAs($secretario);

        $senia = ListRecordatorios::mensajeSenia($this->crearTurno($medico));

        $this->assertStringContainsString('una seña de *$5000*', $senia);
        $this->assertStringContainsString('Alias: *consultorio.lopez*', $senia);
    }

    public function test_configuracion_guarda_los_datos_del_consultorio(): void
    {
        $medico = $this->crearMedico();
        $this->actingAs($medico);

        Livewire::test(PerfilPortalPage::class)
            ->fillForm([
                'nombre_consultorio' => 'Consultorio López',
                'titulo_profesional' => 'Dr.',
                'direccion_consultorio' => 'Av. Rivadavia 1234',
                'indicaciones_llegada' => 'Anunciarse en recepción.',
                'cbu' => '1234567890123456789012',
                'titular_cuenta' => 'Pedro López',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'id' => $medico->id,
            'nombre_consultorio' => 'Consultorio López',
            'titulo_profesional' => 'Dr.',
            'direccion_consultorio' => 'Av. Rivadavia 1234',
            'cbu' => '1234567890123456789012',
            'titular_cuenta' => 'Pedro López',
        ]);
    }

    public function test_configuracion_valida_el_cbu(): void
    {
        $this->actingAs($this->crearMedico());

        Livewire::test(PerfilPortalPage::class)
            ->fillForm(['cbu' => '1234 5678'])
            ->call('save')
            ->assertHasFormErrors(['cbu' => 'regex']);
    }

    public function test_pagina_de_confirmar_turno_muestra_el_consultorio_del_medico(): void
    {
        $turno = $this->crearTurno($this->crearMedico(self::DATOS_LOPEZ), ['turno_token' => 'tok-123']);

        $this->get("/turno/confirmar/{$turno->id}?token=tok-123")
            ->assertOk()
            ->assertSee('<title>Consultorio López</title>', false)
            ->assertDontSee('Monti');
    }

    private function crearMedico(array $datos = []): User
    {
        $medico = User::factory()->make($datos + ['rol' => Roles::Medico, 'especialidad' => null]);
        $medico->saveQuietly();
        $medico->forceFill(['medico_id' => $medico->id])->saveQuietly();

        return $medico->fresh();
    }

    private function crearTurno(User $medico, array $overrides = []): Turno
    {
        $paciente = Paciente::create([
            'nombre' => 'Juan', 'apellido' => 'Pérez', 'dni' => '30111222', 'telefono' => '1122334455', 'medico_id' => $medico->id,
        ]);

        return Turno::withoutGlobalScopes()->create(array_merge([
            'paciente_id' => $paciente->id,
            'medico_id' => $medico->id,
            'fecha' => '2024-06-20',
            'hora' => '10:00',
            'estado' => EstadosTurno::Pendiente,
            'tipo' => TipoTurno::Turno,
        ], $overrides))->load('medico', 'paciente');
    }
}
