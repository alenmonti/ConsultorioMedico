<?php

namespace App\Models\Scopes;

use App\Enums\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Como Own, para modelos que no tienen medico_id propio y pertenecen a un paciente
 * (p. ej. HistoriaClinica): cada médico ve solo los registros de sus pacientes.
 */
class DelMedicoDelPaciente implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = auth()->user();

        if ($user && $user->rol !== Roles::Admin) {
            $builder->whereHas('paciente', fn (Builder $query) => $query->where('medico_id', $user->medico_id));
        }
    }
}
