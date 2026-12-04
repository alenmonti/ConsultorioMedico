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
use Livewire\Livewire;
use Tests\TestCase;

class RecordatoriosWhatsAppModalTest extends TestCase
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
            'nombre' => 'Ana', 'apellido' => 'López', 'dni' => '30111222', 'telefono' => '1122334455', 'medico_id' => $this->medico->id,
        ]);

        $this->actingAs($this->medico);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_informar_senia_precarga_el_mensaje_y_envia_el_texto_editado(): void
    {
        $turno = $this->crearTurno('2024-06-20');

        $component = Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->mountTableAction('informar_senia', $turno);

        $mensaje = $component->get('mountedTableActionsData.0.mensaje');
        $this->assertStringContainsString('Hola Ana López', $mensaje);
        $this->assertStringContainsString('20/06/2024', $mensaje);

        $component
            ->setTableActionData(['mensaje' => 'Mensaje editado a mano'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertNotNull($turno->fresh()->senia_informada_at);
        $js = str_replace('\/', '/', implode(' ', $component->effects['xjs'] ?? []));
        $this->assertStringContainsString('https://api.whatsapp.com/send?phone=5491122334455&text=Mensaje%20editado%20a%20mano', $js);
    }

    public function test_no_permite_enviar_mensaje_vacio_ni_marca_como_enviado(): void
    {
        $turno = $this->crearTurno('2024-06-20');

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->callTableAction('informar_senia', $turno, ['mensaje' => ''])
            ->assertHasTableActionErrors(['mensaje' => 'required']);

        $this->assertNull($turno->fresh()->senia_informada_at);
    }

    public function test_recordatorio_guarda_el_token_de_los_links_del_mensaje(): void
    {
        $turno = $this->crearTurno('2024-06-11');

        $component = Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'recordatorio')
            ->mountTableAction('enviar_recordatorio', $turno);

        $token = $component->get('mountedTableActionsData.0.token');
        $mensaje = $component->get('mountedTableActionsData.0.mensaje');

        $this->assertNotEmpty($token);
        $this->assertStringContainsString("/turno/confirmar/{$turno->id}?token={$token}", $mensaje);
        // Abrir el modal no debe marcar nada
        $this->assertNull($turno->fresh()->turno_token);

        $component->callMountedTableAction()->assertHasNoTableActionErrors();

        $turno->refresh();
        $this->assertSame($token, $turno->turno_token);
        $this->assertNotNull($turno->recordatorio_enviado_at);
    }

    public function test_cancelar_falta_pago_cancela_y_usa_el_mensaje(): void
    {
        $turno = $this->crearTurno('2024-06-20', ['senia_informada_at' => now()->subDays(3)]);

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'informados')
            ->callTableAction('cancelar_falta_pago', $turno, ['mensaje' => 'Turno cancelado por seña'])
            ->assertHasNoTableActionErrors();

        $this->assertSame(EstadosTurno::Cancelado, $turno->fresh()->estado);
    }

    public function test_ir_a_whatsapp_precarga_recordatorio_de_senia_y_no_cambia_estado(): void
    {
        $turno = $this->crearTurno('2024-06-20', ['senia_informada_at' => now()->subDay()]);

        $component = Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'informados')
            ->mountTableAction('ver_whatsapp_senia', $turno);

        $this->assertStringContainsString('comprobante de la seña', $component->get('mountedTableActionsData.0.mensaje'));

        $component->callMountedTableAction()->assertHasNoTableActionErrors();

        $turno->refresh();
        $this->assertNull($turno->senia_pagada_at);
        $this->assertSame(EstadosTurno::Pendiente, $turno->estado);
        $this->assertStringContainsString('api.whatsapp.com', implode(' ', $component->effects['xjs'] ?? []));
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
