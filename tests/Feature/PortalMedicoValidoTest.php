<?php

namespace Tests\Feature;

use App\Enums\Roles;
use App\Models\Turno;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El portal solo trabaja con médicos que tienen el portal activo, aunque se conozca el id de otro usuario.
 */
class PortalMedicoValidoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-07-06 10:00:00'); // lunes
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function usuariosNoHabilitados(): array
    {
        return [
            'médico con el portal apagado' => [Roles::Medico, false],
            'secretario' => [Roles::Secretario, true],
            'admin' => [Roles::Admin, true],
        ];
    }

    /**
     * @dataProvider usuariosNoHabilitados
     */
    public function test_rechaza_usuarios_que_no_son_medicos_con_portal_activo(Roles $rol, bool $portalActivo): void
    {
        $usuario = User::factory()->make(['rol' => $rol]);
        $usuario->saveQuietly();
        $usuario->forceFill(['medico_id' => $usuario->id, 'portal_turnos_activo' => $portalActivo])->saveQuietly();

        $this->getJson("/portal-turnos/semana?medico_id={$usuario->id}&desde=2026-07-06")->assertUnprocessable()->assertJsonValidationErrors('medico_id');
        $this->getJson("/portal-turnos/disponibilidad?medico_id={$usuario->id}")->assertUnprocessable();
        $this->getJson("/portal-turnos/horarios?medico_id={$usuario->id}&fecha=2026-07-07")->assertUnprocessable();

        $this->postJson('/portal-turnos/reservar', [
            'medico_id' => $usuario->id,
            'fecha' => '2026-07-07',
            'hora' => '10:00',
            'nombre' => 'Juan',
            'apellido' => 'Pérez',
            'dni' => '30111222',
            'obra_social' => 'particular',
            'whatsapp' => '1122334455',
        ])->assertUnprocessable()->assertJsonValidationErrors('medico_id');

        $this->assertSame(0, Turno::withoutGlobalScopes()->count());

        $ids = collect($this->getJson('/portal-turnos/medicos')->json())->pluck('id');
        $this->assertNotContains($usuario->id, $ids);
    }

    public function test_acepta_medicos_con_portal_activo(): void
    {
        $medico = User::factory()->make(['rol' => Roles::Medico]);
        $medico->saveQuietly();
        $medico->forceFill(['medico_id' => $medico->id, 'portal_turnos_activo' => true])->saveQuietly();

        $this->getJson("/portal-turnos/semana?medico_id={$medico->id}&desde=2026-07-06")->assertOk();
        $this->assertContains($medico->id, collect($this->getJson('/portal-turnos/medicos')->json())->pluck('id'));
    }
}
