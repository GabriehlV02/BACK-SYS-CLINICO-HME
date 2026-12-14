<?php

namespace App\Http\Controllers;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Inventario\AlmacenesServicios;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ActivosEmergenciasController extends Controller
{
    public function __construct(private AccesoCompartido $acceso, private AlmacenesServicios $servicios) {}

    private function area(Request $request): string
    {
        return $request->route('area') ?? 'emergencias';
    }

    private function autorizar(Request $request): void
    {
        if (! $request->attributes->getBoolean('solo_activos_fijos') && ! $this->acceso->esAdministrador((string) $request->user()->id)) {
            $this->acceso->exigir((string) $request->user()->id, 'INVENTARIO_GESTIONAR');
        }
    }

    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request);
        $filtros = $request->validate([
            'buscar' => ['nullable', 'string', 'max:180'],
            'tipo' => ['nullable', 'string', 'max:120'],
            'marca' => ['nullable', 'string', 'max:120'],
            'existencias' => ['nullable', Rule::in(['con', 'sin'])],
            'foto' => ['nullable', Rule::in(['con', 'sin'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $consulta = DB::table('activos_emergencias')->where('area', $this->area($request))->select('id', 'nombre', 'tipo', 'cantidad', 'marca', 'medidas', 'codigo', 'piezas', 'observaciones', 'almacen_id')
            ->selectRaw('CASE WHEN foto_path IS NULL THEN 0 ELSE 1 END as tiene_foto');
        if (! empty($filtros['buscar'])) {
            $buscar = '%'.mb_strtolower($filtros['buscar']).'%';
            $consulta->where(function (Builder $q) use ($buscar): void {
                foreach (['nombre', 'tipo', 'codigo', 'marca', 'medidas', 'observaciones'] as $campo) {
                    $q->orWhereRaw('LOWER('.$campo.') LIKE ?', [$buscar]);
                }
            });
        }
        if (! empty($filtros['marca'])) {
            $consulta->where('marca', $filtros['marca']);
        }
        if (! empty($filtros['tipo'])) {
            $consulta->where('tipo', $filtros['tipo']);
        }
        if (! empty($filtros['existencias'])) {
            $consulta->where('cantidad', $filtros['existencias'] === 'con' ? '>' : '=', 0);
        }
        if (! empty($filtros['foto'])) {
            $filtros['foto'] === 'con' ? $consulta->whereNotNull('foto_path') : $consulta->whereNull('foto_path');
        }
        $pagina = $consulta->orderBy('nombre')->orderBy('id')->paginate(50);

        return response()->json([
            'data' => $pagina->items(),
            'total' => $pagina->total(), 'page' => $pagina->currentPage(), 'last_page' => $pagina->lastPage(),
            'almacen_id' => $this->servicios->asignado($this->area($request)),
            'marcas' => DB::table('activos_emergencias')->where('area', $this->area($request))->whereNotNull('marca')->distinct()->orderBy('marca')->pluck('marca'),
            'tipos' => DB::table('activos_emergencias')->where('area', $this->area($request))->distinct()->orderBy('tipo')->pluck('tipo'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->autorizar($request);
        $almacen = $this->servicios->asignado($this->area($request));
        abort_if($almacen === null, 422, 'Asigna un almacén al servicio desde Enfermera administradora.');
        $request->merge(['codigo' => mb_strtoupper(trim((string) $request->input('codigo')))]);
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:180'],
            'tipo' => ['required', 'string', 'max:120'],
            'codigo' => ['required', 'string', 'max:80', Rule::unique('activos_emergencias', 'codigo')],
            'cantidad' => ['required', 'integer', 'min:0', 'max:1000000'],
            'piezas' => ['required', 'integer', 'min:1', 'max:1000000'],
            'marca' => ['nullable', 'string', 'max:120'],
            'medidas' => ['nullable', 'string', 'max:180'],
            'observaciones' => ['nullable', 'string', 'max:5000'],
            'foto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=6000,max_height=6000'],
        ]);
        $foto = $request->file('foto')?->store('activos-emergencias', 'local');
        unset($datos['foto']);
        try {
            $id = DB::table('activos_emergencias')->insertGetId([
                ...$datos, 'area' => $this->area($request), 'almacen_id' => $almacen, 'foto_path' => $foto, 'registrado_por' => (string) $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable $error) {
            if ($foto) {
                Storage::disk('local')->delete($foto);
            }
            if ($error instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['codigo' => 'Ya existe un activo con este código.']);
            }
            throw $error;
        }

        return response()->json(['data' => ['id' => $id], 'message' => 'Activo registrado.'], 201);
    }

    public function foto(Request $request): StreamedResponse
    {
        $this->autorizar($request);
        $ruta = DB::table('activos_emergencias')->where('area', $this->area($request))->where('id', $request->route('activo'))->value('foto_path');
        abort_unless($ruta && Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta, null, ['Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }
}
