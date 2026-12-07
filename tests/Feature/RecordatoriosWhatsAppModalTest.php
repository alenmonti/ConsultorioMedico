<?php

namespace Tests\Feature;

use App\Enums\EstadosTurno;
use App\Enums\Roles;
use App\Enums\TipoTurno;
use App\Filament\Resources\RecordatoriosResource\Pages\ListRecordatorios;
use App\Models\Paciente;
use App\Models\Turno;
use App\Models\User;
use App\Models\WhatsAppEnvio;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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

        // Por defecto sin gateway: los tests de envío directo lo configuran.
        config(['services.whatsapp.url' => 'https://wsp.test', 'services.whatsapp.token' => '']);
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

    public function test_ir_a_whatsapp_solo_abre_el_chat_sin_mensaje_ni_modal(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        $turno = $this->crearTurno('2024-06-20', ['senia_informada_at' => now()->subDay()]);

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'informados')
            ->assertTableActionHasUrl('ver_whatsapp_senia', 'https://api.whatsapp.com/send?phone=5491122334455', $turno)
            ->assertTableActionShouldOpenUrlInNewTab('ver_whatsapp_senia', $turno);

        $turno->refresh();
        $this->assertNull($turno->senia_pagada_at);
        $this->assertSame(EstadosTurno::Pendiente, $turno->estado);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/send'));
    }

    public function test_enviar_directo_manda_el_texto_editado_por_la_sesion_del_medico_y_lo_registra(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        $turno = $this->crearTurno('2024-06-20');
        $sesion = "medico-{$this->medico->id}";

        $component = Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->mountTableAction('informar_senia', $turno)
            ->setTableActionData(['mensaje' => 'Mensaje editado a mano'])
            ->callMountedTableAction(['directo' => true])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Mensaje enviado por WhatsApp');

        $this->assertNotNull($turno->fresh()->senia_informada_at);
        Http::assertSent(fn (Request $request) => $request->url() === "https://wsp.test/sessions/{$sesion}/send"
            && $request['phone'] === '5491122334455'
            && $request['message'] === 'Mensaje editado a mano');
        // No abre WhatsApp Web
        $this->assertStringNotContainsString('api.whatsapp.com', implode(' ', $component->effects['xjs'] ?? []));

        $this->assertDatabaseHas('whatsapp_envios', [
            'medico_id' => $this->medico->id,
            'user_id' => $this->medico->id,
            'turno_id' => $turno->id,
            'telefono' => '5491122334455',
            'message_id' => 'MSG1',
        ]);
    }

    public function test_enviar_directo_fallido_no_marca_nada_ni_cuenta_y_deja_el_modal_abierto(): void
    {
        $this->configurarGateway(['success' => false, 'error' => 'El número no tiene WhatsApp.'], 422);
        $turno = $this->crearTurno('2024-06-20');

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->mountTableAction('informar_senia', $turno)
            ->callMountedTableAction(['directo' => true])
            ->assertNotified('No se pudo enviar directo')
            ->assertTableActionMounted('informar_senia');

        $this->assertNull($turno->fresh()->senia_informada_at);
        $this->assertDatabaseCount('whatsapp_envios', 0);
    }

    public function test_enviar_directo_recordatorio_guarda_el_token_solo_si_sale(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        $turno = $this->crearTurno('2024-06-11');

        $component = Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'recordatorio')
            ->mountTableAction('enviar_recordatorio', $turno);

        $token = $component->get('mountedTableActionsData.0.token');

        $component->callMountedTableAction(['directo' => true])->assertHasNoTableActionErrors();

        $turno->refresh();
        $this->assertSame($token, $turno->turno_token);
        $this->assertNotNull($turno->recordatorio_enviado_at);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/send')
            && str_contains($request['message'], "token={$token}"));
    }

    public function test_cancelar_falta_pago_directo_fallido_no_cancela(): void
    {
        $this->configurarGateway(['success' => false, 'error' => 'WhatsApp no está conectado en el gateway.'], 503);
        $turno = $this->crearTurno('2024-06-20', ['senia_informada_at' => now()->subDays(3)]);

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'informados')
            ->mountTableAction('cancelar_falta_pago', $turno)
            ->callMountedTableAction(['directo' => true]);

        $this->assertSame(EstadosTurno::Pendiente, $turno->fresh()->estado);
    }

    public function test_limite_por_hora_bloquea_el_envio_directo(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        config(['services.whatsapp.limite_hora' => 2]);
        $this->registrarEnvios($this->medico, 2, now()->subMinutes(30));
        $turno = $this->crearTurno('2024-06-20');

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->assertSee('Esta hora: 2/2')
            ->mountTableAction('informar_senia', $turno)
            ->assertSee('quedan 0 de 2 esta hora')
            ->callMountedTableAction(['directo' => true])
            ->assertNotified('No se pudo enviar directo');

        $this->assertNull($turno->fresh()->senia_informada_at);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/send'));
    }

    public function test_los_envios_de_hace_mas_de_una_hora_no_cuentan_para_el_limite_por_hora(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        config(['services.whatsapp.limite_hora' => 2]);
        // Hace 90 minutos sigue siendo el mismo día (son las 10:00).
        $this->registrarEnvios($this->medico, 2, now()->subMinutes(90));
        $turno = $this->crearTurno('2024-06-20');

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->assertSee('Esta hora: 0/2 · Hoy: 2/100')
            ->mountTableAction('informar_senia', $turno)
            ->callMountedTableAction(['directo' => true])
            ->assertNotified('Mensaje enviado por WhatsApp');
    }

    public function test_limite_por_dia_usa_el_dia_de_argentina(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        config(['services.whatsapp.limite_dia' => 3]);
        // Independiente de app.timezone: el día se cuenta en hora de Argentina.
        Carbon::setTestNow(Carbon::parse('2024-06-10 10:00:00', 'America/Argentina/Buenos_Aires'));
        $argentina = fn (string $fecha) => Carbon::parse($fecha, 'America/Argentina/Buenos_Aires')->setTimezone(config('app.timezone'));
        // Ayer 23:30: no cuenta para hoy.
        $this->registrarEnvios($this->medico, 5, $argentina('2024-06-09 23:30:00'));
        // Hoy 06:00.
        $this->registrarEnvios($this->medico, 3, $argentina('2024-06-10 06:00:00'));

        $uso = app(WhatsAppService::class)->uso($this->medico->id);

        $this->assertSame(3, $uso['dia']);
        $this->assertSame(0, $uso['restantes_dia']);
        $this->assertSame('Se alcanzó el límite de 3 mensajes por día.', app(WhatsAppService::class)->motivoLimite($this->medico->id));
    }

    public function test_los_limites_son_por_medico(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        config(['services.whatsapp.limite_hora' => 1]);
        $otroMedico = $this->crearMedico();
        $this->registrarEnvios($otroMedico, 1, now()->subMinutes(5));
        $turno = $this->crearTurno('2024-06-20');

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->assertSee('Esta hora: 0/1')
            ->mountTableAction('informar_senia', $turno)
            ->callMountedTableAction(['directo' => true])
            ->assertNotified('Mensaje enviado por WhatsApp');
    }

    public function test_secretario_envia_por_el_numero_de_su_medico(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        $secretario = $this->crearSecretario();
        $this->actingAs($secretario);
        $turno = $this->crearTurno('2024-06-20');

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->assertSee('WhatsApp directo: conectado')
            ->mountTableAction('informar_senia', $turno)
            ->callMountedTableAction(['directo' => true])
            ->assertNotified('Mensaje enviado por WhatsApp');

        Http::assertSent(fn (Request $request) => $request->url() === "https://wsp.test/sessions/medico-{$this->medico->id}/send");
        $this->assertDatabaseHas('whatsapp_envios', ['medico_id' => $this->medico->id, 'user_id' => $secretario->id]);
    }

    public function test_admin_envia_por_el_numero_del_medico_del_turno_y_no_ve_el_header(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        $this->actingAs($this->crearAdmin());
        $turno = $this->crearTurno('2024-06-20');

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->assertDontSee('WhatsApp directo:')
            ->mountTableAction('informar_senia', $turno)
            ->callMountedTableAction(['directo' => true])
            ->assertNotified('Mensaje enviado por WhatsApp');

        Http::assertSent(fn (Request $request) => $request->url() === "https://wsp.test/sessions/medico-{$this->medico->id}/send");
    }

    public function test_prefijo_de_sesion_configurable(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        config(['services.whatsapp.session_prefix' => 'local-medico-']);

        app(WhatsAppService::class)->send($this->medico->id, '1122334455', 'Hola');

        Http::assertSent(fn (Request $request) => $request->url() === "https://wsp.test/sessions/local-medico-{$this->medico->id}/send");
    }

    public function test_riesgo_medio_reduce_los_limites_a_la_mitad(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1'], salud: $this->salud('medium', 0.5, 40, ['Mensajes fallidos' => 2]));

        Livewire::test(ListRecordatorios::class)
            ->assertSee('Riesgo: medio')
            ->assertSee('Esta hora: 0/10 · Hoy: 0/50')
            ->assertSee('Mensajes fallidos: 2');
    }

    public function test_riesgo_alto_bloquea_al_llegar_al_limite_reducido(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1'], salud: $this->salud('high', 0.2, 70));
        $this->registrarEnvios($this->medico, 4, now()->subMinutes(10));
        $turno = $this->crearTurno('2024-06-20');

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->assertSee('Riesgo: alto')
            ->assertSee('Esta hora: 4/4')
            ->mountTableAction('informar_senia', $turno)
            ->callMountedTableAction(['directo' => true])
            ->assertNotified('No se pudo enviar directo');

        $this->assertSame(
            'Se alcanzó el límite de 4 mensajes por hora (reducido por riesgo de bloqueo).',
            app(WhatsAppService::class)->motivoLimite($this->medico->id),
        );
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/send'));
    }

    public function test_riesgo_critico_pausa_el_envio_directo(): void
    {
        $this->configurarGateway(['success' => true, 'id' => 'MSG1'], salud: $this->salud('critical', 0, 90));
        $turno = $this->crearTurno('2024-06-20');

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->assertSee('Riesgo: crítico')
            ->mountTableAction('informar_senia', $turno)
            ->callMountedTableAction(['directo' => true])
            ->assertNotified('No se pudo enviar directo');

        $this->assertNull($turno->fresh()->senia_informada_at);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/send'));
        $this->assertStringContainsString('Riesgo crítico', app(WhatsAppService::class)->motivoLimite($this->medico->id));
    }

    public function test_indicador_avisa_el_bloqueo_de_contactos_nuevos(): void
    {
        $salud = $this->salud('low', 1, 25, ['Bloqueo temporal para contactos nuevos (463)' => 1]);
        $salud['timelockUntil'] = '2024-06-10T18:30:00.000Z';
        $this->configurarGateway(['success' => true, 'id' => 'MSG1'], salud: $salud);

        Livewire::test(ListRecordatorios::class)
            ->assertSee('Riesgo: bajo · contactos nuevos bloqueados')
            // El tooltip va como JSON dentro del HTML.
            ->assertSeeHtml('hasta el 10\\/06 15:30');
    }

    public function test_boton_enviar_directo_solo_aparece_con_gateway_configurado(): void
    {
        $turno = $this->crearTurno('2024-06-20');

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->mountTableAction('informar_senia', $turno)
            ->assertDontSee('Enviar directo')
            ->assertDontSee('WhatsApp directo:');

        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->assertSee('WhatsApp directo: conectado')
            ->assertSee('Esta hora: 0/20 · Hoy: 0/100')
            ->mountTableAction('informar_senia', $turno)
            ->assertSee('Enviar directo')
            ->assertSee('quedan 20 de 20 esta hora y 100 de 100 hoy');
    }

    public function test_envio_directo_deshabilitado_oculta_todo_aunque_el_gateway_este_configurado(): void
    {
        $turno = $this->crearTurno('2024-06-20');
        $this->configurarGateway(['success' => true, 'id' => 'MSG1']);
        config(['services.whatsapp.habilitado' => false]);

        Livewire::test(ListRecordatorios::class)
            ->set('activeTab', 'sin_informar')
            ->assertDontSee('WhatsApp directo:')
            ->assertDontSee('Esta hora:')
            ->mountTableAction('informar_senia', $turno)
            ->assertSee('Enviar por WhatsApp')
            ->assertDontSee('Enviar directo');

        Http::assertNothingSent();
    }

    public function test_indicador_muestra_desconectado(): void
    {
        $this->configurarGateway(['success' => true], 200, connected: false);

        Livewire::test(ListRecordatorios::class)
            ->assertSee('WhatsApp directo: desconectado');
    }

    public function test_medico_vincula_su_numero_con_el_qr_y_el_modal_cierra_al_conectarse(): void
    {
        config(['services.whatsapp.token' => 'token']);
        $conectado = false;
        $qrUrl = "wsp.test/sessions/medico-{$this->medico->id}/qr";
        Http::fake([
            'wsp.test/sessions/*/status' => fn () => Http::response(['connected' => false, 'number' => null]),
            $qrUrl => function () use (&$conectado) {
                return Http::response(['connected' => $conectado, 'qr' => $conectado ? null : 'data:image/png;base64,QRUNO']);
            },
        ]);

        $component = Livewire::test(ListRecordatorios::class)
            ->mountAction('estado_whatsapp_directo')
            ->assertSet('qrVinculacion', 'data:image/png;base64,QRUNO')
            ->assertSee('data:image/png;base64,QRUNO');

        // Todavía desconectado: el polling no cierra el modal.
        $component->call('verificarVinculacionWhatsApp')->assertActionMounted('estado_whatsapp_directo');

        // Se escaneó el QR desde el celular.
        $conectado = true;

        $component->call('verificarVinculacionWhatsApp')
            ->assertSet('qrVinculacion', null)
            ->assertActionNotMounted('estado_whatsapp_directo')
            ->assertNotified('WhatsApp vinculado');

        Http::assertSent(fn (Request $request) => $request->url() === "https://{$qrUrl}");
    }

    public function test_secretario_y_admin_no_pueden_vincular(): void
    {
        $this->configurarGateway(['success' => true], 200, connected: false);
        Http::fake(['wsp.test/sessions/*/qr' => Http::response(['connected' => false, 'qr' => 'data:image/png;base64,QRUNO'])]);

        foreach ([$this->crearSecretario(), $this->crearAdmin()] as $usuario) {
            $this->actingAs($usuario);

            Livewire::test(ListRecordatorios::class)
                ->call('verificarVinculacionWhatsApp')
                ->assertSet('qrVinculacion', null);
        }

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/qr'));
    }

    private function crearAdmin(): User
    {
        $admin = User::factory()->make(['rol' => Roles::Admin]);
        $admin->saveQuietly();

        return $admin;
    }

    private function crearSecretario(): User
    {
        $secretario = User::factory()->make(['rol' => Roles::Secretario, 'medico_id' => $this->medico->id]);
        $secretario->saveQuietly();

        return $secretario;
    }

    private function crearMedico(): User
    {
        $medico = User::factory()->make(['rol' => Roles::Medico]);
        $medico->saveQuietly();
        $medico->forceFill(['medico_id' => $medico->id])->saveQuietly();

        return $medico;
    }

    private function registrarEnvios(User $medico, int $cantidad, Carbon $fecha): void
    {
        foreach (range(1, $cantidad) as $i) {
            WhatsAppEnvio::create(['medico_id' => $medico->id, 'telefono' => '5491100000000'])
                ->forceFill(['created_at' => $fecha])
                ->save();
        }
    }

    private function salud(string $nivel, float $factor, int $puntaje, array $seniales = []): array
    {
        return ['score' => $puntaje, 'level' => $nivel, 'limitFactor' => $factor, 'signals' => $seniales, 'timelockUntil' => null];
    }

    private function configurarGateway(array $sendResponse, int $sendStatus = 200, bool $connected = true, ?array $salud = null): void
    {
        config(['services.whatsapp.url' => 'https://wsp.test', 'services.whatsapp.token' => 'token']);

        Http::fake([
            'wsp.test/sessions/*/status' => Http::response(['connected' => $connected, 'number' => '5491100000000', 'health' => $salud]),
            'wsp.test/sessions/*/send' => Http::response($sendResponse, $sendStatus),
        ]);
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
