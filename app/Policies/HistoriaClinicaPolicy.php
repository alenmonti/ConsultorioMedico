<?php

namespace App\Policies;

use App\Enums\Roles;
use App\Models\HistoriaClinica;
use App\Models\Paciente;
use App\Models\User;

/**
 * Filament permite cualquier acción que la policy no defina, así que se definen todas.
 * Solo admin y médicos acceden a historias clínicas; cada médico, solo a las de sus pacientes.
 */
class HistoriaClinicaPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->rol, [Roles::Admin, Roles::Medico]);
    }

    public function view(User $user, HistoriaClinica $historia): bool
    {
        return $this->esDeSuPaciente($user, $historia);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, HistoriaClinica $historia): bool
    {
        return $this->esDeSuPaciente($user, $historia);
    }

    public function delete(User $user, HistoriaClinica $historia): bool
    {
        return $this->esDeSuPaciente($user, $historia);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function restore(User $user, HistoriaClinica $historia): bool
    {
        return false;
    }

    public function forceDelete(User $user, HistoriaClinica $historia): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function replicate(User $user, HistoriaClinica $historia): bool
    {
        return false;
    }

    public function reorder(User $user): bool
    {
        return false;
    }

    private function esDeSuPaciente(User $user, HistoriaClinica $historia): bool
    {
        if ($user->rol === Roles::Admin) {
            return true;
        }

        if ($user->rol !== Roles::Medico) {
            return false;
        }

        $medicoId = Paciente::withoutGlobalScopes()->whereKey($historia->paciente_id)->value('medico_id');

        return $medicoId !== null && (int) $medicoId === (int) $user->medico_id;
    }
}
