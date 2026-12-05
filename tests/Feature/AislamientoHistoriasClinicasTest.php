<?php

namespace Tests\Feature;

use App\Enums\Roles;
use App\Filament\Resources\HistoriaClinicaResource\Pages\ListHistoriaClinicas;
use App\Models\HistoriaClinica;
use App\Models\Paciente;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Un médico no puede ver ni modificar historias clínicas de pacientes de otro médico.
 */
class AislamientoHistoriasClinicasTest extends TestCase
{
    use RefreshDatabase;

    private User $medicoA;

    private User $medicoB;

    private Paciente $pacienteA;

    private HistoriaClinica $historiaA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->medicoA = $this->crearMedico();
        $this->medicoB = $this->crearMedico();

        $this->pacienteA = Paciente::withoutGlobalScopes()->create([
            'nombre' => 'Paciente', 'apellido' => 'DelMedicoA', 'dni' => '30111222', 'medico_id' => $this->medicoA->id,
        ]);

        $this->historiaA = HistoriaClinica::withoutGlobalScopes()->create([
            'paciente_id' => $this->pacienteA->id,
            'fecha' => '2024-01-01',
            'motivo' => 'MOTIVO-PRIVADO-A',
            'diagnostico' => 'DIAGNOSTICO-PRIVADO-A',
        ]);
    }

    public function test_otro_medico_no_ve_la_historia_en_el_listado(): void
    {
        $this->actingAs($this->medicoB);

        $this->get('/historia-clinicas')->assertOk()->assertDontSee('PRIVADO-A');

        Livewire::test(ListHistoriaClinicas::class)->assertCanNotSeeTableRecords([$this->historiaA]);
    }

    public function test_otro_medico_no_puede_abrir_ver_ni_editar_la_historia(): void
    {
        $this->actingAs($this->medicoB);

        foreach ([
            "/historia-clinicas/{$this->historiaA->id}",
            "/historia-clinicas/{$this->historiaA->id}/edit",
            "/historia-clinicas/paciente/{$this->pacienteA->id}",
        ] as $url) {
            $response = $this->get($url);
            $this->assertSame(404, $response->status(), "{$url} respondió {$response->status()}");
            $response->assertDontSee('PRIVADO-A');
        }
    }

    public function test_la_consulta_no_devuelve_historias_de_otro_medico(): void
    {
        $this->actingAs($this->medicoB);

        $this->assertNull(HistoriaClinica::find($this->historiaA->id));
        $this->assertSame(0, HistoriaClinica::count());
    }

    public function test_la_policy_niega_acceso_a_historias_de_otro_medico(): void
    {
        $this->assertFalse($this->medicoB->can('view', $this->historiaA));
        $this->assertFalse($this->medicoB->can('update', $this->historiaA));
        $this->assertFalse($this->medicoB->can('delete', $this->historiaA));

        $this->assertTrue($this->medicoA->can('view', $this->historiaA));
        $this->assertTrue($this->medicoA->can('update', $this->historiaA));
    }

    public function test_el_medico_ve_y_edita_sus_propias_historias(): void
    {
        $this->actingAs($this->medicoA);

        $this->get('/historia-clinicas')->assertOk();
        Livewire::test(ListHistoriaClinicas::class)->assertCanSeeTableRecords([$this->historiaA]);
        $this->get("/historia-clinicas/{$this->historiaA->id}/edit")->assertOk()->assertSee('MOTIVO-PRIVADO-A');
        $this->get("/historia-clinicas/paciente/{$this->pacienteA->id}")->assertOk()->assertSee('DelMedicoA');
    }

    public function test_el_admin_ve_todas(): void
    {
        $admin = User::factory()->make(['rol' => Roles::Admin]);
        $admin->saveQuietly();
        $this->actingAs($admin);

        $this->assertSame(1, HistoriaClinica::count());
        $this->assertTrue($admin->can('update', $this->historiaA));
    }

    public function test_el_secretario_no_accede_a_historias_clinicas(): void
    {
        $secretario = User::factory()->make(['rol' => Roles::Secretario, 'medico_id' => $this->medicoA->id]);
        $secretario->saveQuietly();
        $this->actingAs($secretario);

        $this->get('/historia-clinicas')->assertForbidden();
        $this->get("/historia-clinicas/{$this->historiaA->id}/edit")->assertForbidden();
        $this->assertFalse($secretario->can('view', $this->historiaA));
    }

    private function crearMedico(): User
    {
        $medico = User::factory()->make(['rol' => Roles::Medico]);
        $medico->saveQuietly();
        $medico->forceFill(['medico_id' => $medico->id])->saveQuietly();

        return $medico->fresh();
    }
}
