<?php

namespace Tests\Feature;

use App\Enums\Roles;
use App\Models\Horario;
use App\Models\Paciente;
use App\Models\Turno;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PortalReservarPacienteTest extends TestCase
{
    use RefreshDatabase;

    private User $medico;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2024-06-10 08:00:00'); // lunes

        $this->medico = $this->createMedico();

        Horario::create([
            'medico_id' => $this->medico->id,
            'dia' => 'lunes',
            'desde' => '09:00',
            'hasta' => '10:00',
            'intervalo' => '00:20',
            'activo_portal' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_crea_paciente_nuevo_y_lo_asocia_al_turno(): void
    {
        $this->reservar(['obra_social' => 'ioma', 'afiliado' => 'AF-123'])->assertOk();

        $paciente = Paciente::withoutGlobalScopes()->where('dni', '30111222')->firstOrFail();
        $this->assertSame('María', $paciente->nombre);
        $this->assertSame('García', $paciente->apellido);
        $this->assertSame('1123456789', $paciente->telefono);
        $this->assertSame('ioma', $paciente->obra_social);
        $this->assertSame('AF-123', $paciente->afiliado);
        $this->assertSame($this->medico->id, $paciente->medico_id);

        $turno = Turno::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($paciente->id, $turno->paciente_id);
    }

    public function test_paciente_existente_por_dni_se_asocia_y_solo_completa_vacios(): void
    {
        $existente = Paciente::withoutGlobalScopes()->create([
            'nombre' => 'Maria Elena',
            'apellido' => 'Garcia',
            'dni' => '30111222',
            'obra_social' => 'osde',
            'telefono' => null,
            'afiliado' => null,
            'medico_id' => $this->medico->id,
        ]);

        $this->reservar(['obra_social' => 'pami', 'afiliado' => '999'])->assertOk();

        $this->assertSame(1, Paciente::withoutGlobalScopes()->count());

        $existente->refresh();
        // No pisa lo cargado por el consultorio
        $this->assertSame('Maria Elena', $existente->nombre);
        $this->assertSame('Garcia', $existente->apellido);
        $this->assertSame('osde', $existente->obra_social);
        // Completa lo vacío
        $this->assertSame('1123456789', $existente->telefono);
        $this->assertSame('999', $existente->afiliado);

        $this->assertSame($existente->id, Turno::withoutGlobalScopes()->firstOrFail()->paciente_id);
    }

    public function test_mismo_dni_de_otro_medico_crea_paciente_nuevo(): void
    {
        $otroMedico = $this->createMedico();
        Paciente::withoutGlobalScopes()->create([
            'nombre' => 'X', 'apellido' => 'Y', 'dni' => '30111222', 'medico_id' => $otroMedico->id,
        ]);

        $this->reservar()->assertOk();

        $this->assertSame(2, Paciente::withoutGlobalScopes()->where('dni', '30111222')->count());
        $paciente = Turno::withoutGlobalScopes()->firstOrFail()->paciente()->withoutGlobalScopes()->first();
        $this->assertSame($this->medico->id, $paciente->medico_id);
    }

    public function test_obra_social_otra_se_guarda_en_texto_libre(): void
    {
        $this->reservar(['obra_social' => 'Swiss Medical'])->assertOk();

        $this->assertSame('swiss medical', Paciente::withoutGlobalScopes()->firstOrFail()->obra_social);
    }

    public function test_obra_social_por_etiqueta_se_mapea_a_la_clave(): void
    {
        $this->reservar(['obra_social' => 'OSDE'])->assertOk();

        $this->assertSame('osde', Paciente::withoutGlobalScopes()->firstOrFail()->obra_social);
    }

    public function test_particular_descarta_afiliado(): void
    {
        $this->reservar(['obra_social' => 'particular', 'afiliado' => '123'])->assertOk();

        $this->assertNull(Paciente::withoutGlobalScopes()->firstOrFail()->afiliado);
    }

    public function test_valida_campos_obligatorios(): void
    {
        $this->postJson('/portal-turnos/reservar', [
            'medico_id' => $this->medico->id,
            'fecha' => '2024-06-10',
            'hora' => '09:00',
            'whatsapp' => '1123456789',
        ])->assertStatus(422)->assertJsonValidationErrors(['nombre', 'apellido', 'dni', 'obra_social']);

        $this->assertSame(0, Turno::withoutGlobalScopes()->count());
        $this->assertSame(0, Paciente::withoutGlobalScopes()->count());
    }

    public function test_dni_con_formato_invalido_se_rechaza(): void
    {
        $this->reservar(['dni' => '30.111.222'])->assertStatus(422)->assertJsonValidationErrors(['dni']);
    }

    public function test_slot_tomado_no_crea_paciente(): void
    {
        $this->reservar()->assertOk();

        $this->reservar(['dni' => '40111222'])->assertStatus(409);

        $this->assertSame(0, Paciente::withoutGlobalScopes()->where('dni', '40111222')->count());
    }

    public function test_notificacion_incluye_datos_web_y_paciente_nuevo(): void
    {
        $this->reservar(['obra_social' => 'ioma', 'afiliado' => 'AF-1'])->assertOk();

        $data = $this->medico->notifications()->latest()->firstOrFail()->data;

        $this->assertStringContainsString('García, María', $data['body']);
        $this->assertStringContainsString('DNI: 30111222', $data['body']);
        $this->assertStringContainsString('Obra social: IOMA (afiliado AF-1)', $data['body']);
        $this->assertStringContainsString('WhatsApp: 1123456789', $data['body']);
        $this->assertStringContainsString('Paciente nuevo', $data['body']);
        $this->assertStringContainsString('recordatorios?activeTab=sin_informar', $data['actions'][0]['url']);
    }

    public function test_notificacion_indica_paciente_existente_campos_completados_y_nombre_distinto(): void
    {
        Paciente::withoutGlobalScopes()->create([
            'nombre' => 'Otra', 'apellido' => 'Persona', 'dni' => '30111222', 'obra_social' => 'osde', 'medico_id' => $this->medico->id,
        ]);

        $this->reservar()->assertOk();

        $body = $this->medico->notifications()->latest()->firstOrFail()->data['body'];

        $this->assertStringContainsString('Paciente existente', $body);
        $this->assertStringContainsString('Se completó: teléfono.', $body);
        $this->assertStringContainsString('figura como <strong>Persona, Otra</strong>', $body);
    }

    public function test_notificacion_escapa_datos_del_paciente(): void
    {
        $this->reservar(['nombre' => '<script>x</script>'])->assertOk();

        $body = $this->medico->notifications()->latest()->firstOrFail()->data['body'];

        $this->assertStringNotContainsString('<script>', $body);
    }

    private function reservar(array $overrides = [])
    {
        return $this->postJson('/portal-turnos/reservar', array_merge([
            'medico_id' => $this->medico->id,
            'fecha' => '2024-06-10',
            'hora' => '09:00',
            'nombre' => 'María',
            'apellido' => 'García',
            'dni' => '30111222',
            'obra_social' => 'particular',
            'whatsapp' => '1123456789',
        ], $overrides));
    }

    private function createMedico(): User
    {
        $user = User::factory()->make(['rol' => Roles::Medico]);
        $user->saveQuietly();
        $user->forceFill(['medico_id' => $user->id, 'portal_turnos_activo' => true])->saveQuietly();

        return $user->fresh();
    }
}
