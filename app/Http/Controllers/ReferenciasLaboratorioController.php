<?php

namespace App\Http\Controllers;

use App\Flows\Autenticacion\AccesoCompartido;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReferenciasLaboratorioController
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => DB::table('laboratorio_referencias')->orderBy('nombre')->get()->map(function ($r) {
            $r->rango = $r->rango ? json_decode($r->rango, true) : null;
            $r->activo = (bool) $r->activo;
            $r->numerico = (bool) $r->numerico;
            $r->revision = (int) $r->revision;
            return $r;
        })]);
    }

    public function guardar(Request $request, AccesoCompartido $acceso, ?string $referencia = null): JsonResponse
    {
        abort_unless($request->user() && $acceso->esAdministrador($request->user()->id), 403, 'Solo administración puede configurar las referencias.');
        $d = $request->validate([
            'empresa' => 'sometimes|nullable|string|max:150',
            'descripcion' => 'sometimes|nullable|string|max:3000',
            'nombre' => 'required|string|max:150', 'unidad' => 'nullable|string|max:80',
            'numerico' => 'required|boolean', 'referencia' => 'required|string|max:3000',
            'activo' => 'required|boolean', 'revision' => 'required|integer|min:0',
            'rango' => 'nullable|array:minimo,maximo,minimoInclusivo,maximoInclusivo',
            'rango.minimo' => 'nullable|numeric', 'rango.maximo' => 'nullable|numeric',
            'rango.minimoInclusivo' => 'sometimes|boolean', 'rango.maximoInclusivo' => 'sometimes|boolean',
        ]);
        $r = $d['rango'] ?? null;
        if ($r !== null) {
            $min = $r['minimo'] ?? null; $max = $r['maximo'] ?? null;
            if (! $d['numerico'] || ($min === null && $max === null) ||
                ($min !== null && $max !== null && ($min > $max || ($min == $max && (($r['minimoInclusivo'] ?? true) === false || ($r['maximoInclusivo'] ?? true) === false))))) {
                throw ValidationException::withMessages(['rango' => 'Revisa los límites y el tipo de referencia.']);
            }
        }
        return DB::transaction(function () use ($referencia, $d): JsonResponse {
            $id = $referencia ?? (string) Str::uuid();
            $actual = $referencia ? DB::table('laboratorio_referencias')->where('id', $id)->lockForUpdate()->first() : null;
            abort_if($referencia && ! $actual, 404);
            abort_unless(($actual->revision ?? 0) === $d['revision'], 409, 'La referencia cambió en otra sesión. Recarga antes de guardar.');
            $fila = ['nombre' => trim($d['nombre']), 'unidad' => trim($d['unidad'] ?? ''), 'numerico' => $d['numerico'],
                'empresa' => array_key_exists('empresa', $d) ? trim($d['empresa'] ?? '') : ($actual->empresa ?? ''),
                'descripcion' => array_key_exists('descripcion', $d) ? trim($d['descripcion'] ?? '') : ($actual->descripcion ?? ''),
                'referencia' => trim($d['referencia']), 'activo' => $d['activo'], 'revision' => $d['revision'] + 1,
                'rango' => isset($d['rango']) ? json_encode($d['rango'], JSON_THROW_ON_ERROR) : null, 'updated_at' => now()];
            if ($actual) {
                DB::table('laboratorio_referencias')->where('id', $id)->update($fila);
            } else {
                DB::table('laboratorio_referencias')->insert(['id' => $id, 'created_at' => now(), ...$fila]);
            }
            return response()->json(['id' => $id], $actual ? 200 : 201);
        });
    }
}
