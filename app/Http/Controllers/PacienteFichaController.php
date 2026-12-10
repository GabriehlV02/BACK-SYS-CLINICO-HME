<?php

namespace App\Http\Controllers;

use App\Flows\Pacientes\Models\Paciente;
use App\Http\Requests\ActualizarPacienteRequest;
use App\Services\SincronizarPortalEstudios;
use Illuminate\Http\JsonResponse;

class PacienteFichaController extends Controller
{
    public function show(Paciente $paciente): JsonResponse
    {
        return response()->json(['data' => $paciente->load(['responsables', 'registrosAdmision'])]);
    }

    public function update(ActualizarPacienteRequest $request, Paciente $paciente): JsonResponse
    {
        $paciente->update($request->validated());
        app(SincronizarPortalEstudios::class)->paciente($paciente->id);

        return response()->json(['data' => $paciente->fresh()]);
    }
}
