<?php

namespace App\Http\Controllers;

use App\Flows\Autenticacion\AccesoCompartido;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PublicacionesMuroController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->listado($request, false);
    }

    public function administrar(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);

        return $this->listado($request, true);
    }

    private function listado(Request $request, bool $administrar): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $pagina = DB::table('publicaciones_muro')->when(! $administrar, fn ($q) => $q->where('publicado', true))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(6);

        return response()->json(['data' => $pagina->getCollection()->map(fn (object $fila): array => $this->presentar($fila)),
            'pagina' => $pagina->currentPage(), 'paginas' => $pagina->lastPage(), 'total' => $pagina->total()])->header('Cache-Control', 'no-store');
    }

    public function guardar(Request $request, AccesoCompartido $acceso, ?string $publicacion = null): JsonResponse
    {
        $this->autorizar($request, $acceso);
        $datos = $request->validate([
            'titulo' => ['required', 'string', 'max:180'], 'descripcion' => ['nullable', 'string', 'max:10000'],
            'categoria' => ['required', Rule::in(['comunicado', 'noticia', 'actividad'])],
            'publicado' => ['required', 'boolean'], 'quitar_archivo' => ['sometimes', 'boolean'],
            'archivo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif,mp4,webm,pdf', 'max:20480'],
        ]);
        $anterior = $publicacion ? DB::table('publicaciones_muro')->where('id', $publicacion)->first() ?? abort(404) : null;
        $ruta = null;
        try {
            if ($request->hasFile('archivo')) {
                $ruta = $request->file('archivo')->store('muro', 'local');
                abort_unless($ruta, 500, 'No se pudo guardar el archivo.');
            }
            $id = $publicacion ?? (string) Str::uuid();
            $valores = ['titulo' => $datos['titulo'], 'descripcion' => $datos['descripcion'] ?? '',
                'categoria' => $datos['categoria'], 'publicado' => (bool) $datos['publicado'], 'updated_at' => now()];
            if ($ruta) {
                $valores += ['archivo_ruta' => $ruta, 'archivo_mime' => $request->file('archivo')->getMimeType(),
                    'archivo_nombre' => Str::limit(basename($request->file('archivo')->getClientOriginalName()), 240, '')];
            } elseif ($request->boolean('quitar_archivo')) {
                $valores += ['archivo_ruta' => null, 'archivo_mime' => null, 'archivo_nombre' => null];
            }
            if ($anterior) {
                DB::table('publicaciones_muro')->where('id', $id)->update($valores);
            } else {
                DB::table('publicaciones_muro')->insert([...$valores, 'id' => $id, 'creado_por' => $request->user()->id, 'created_at' => now()]);
            }
        } catch (\Throwable $error) {
            if ($ruta) {
                Storage::disk('local')->delete($ruta);
            }
            throw $error;
        }
        if ($anterior?->archivo_ruta && ($ruta || $request->boolean('quitar_archivo'))) {
            Storage::disk('local')->delete($anterior->archivo_ruta);
        }

        return response()->json(['data' => $this->presentar(DB::table('publicaciones_muro')->where('id', $id)->first())], $anterior ? 200 : 201);
    }

    public function eliminar(Request $request, AccesoCompartido $acceso, string $publicacion): JsonResponse
    {
        $this->autorizar($request, $acceso);
        $fila = DB::table('publicaciones_muro')->where('id', $publicacion)->first() ?? abort(404);
        DB::table('publicaciones_muro')->where('id', $publicacion)->delete();
        if ($fila->archivo_ruta) {
            Storage::disk('local')->delete($fila->archivo_ruta);
        }

        return response()->json(['message' => 'Publicación eliminada.']);
    }

    public function archivo(string $publicacion): BinaryFileResponse
    {
        $fila = DB::table('publicaciones_muro')->where('id', $publicacion)->where('publicado', true)->first() ?? abort(404);
        abort_unless($fila->archivo_ruta && Storage::disk('local')->exists($fila->archivo_ruta), 404);

        return response()->file(Storage::disk('local')->path($fila->archivo_ruta), [
            'Content-Type' => $fila->archivo_mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-cache',
        ]);
    }

    private function autorizar(Request $request, AccesoCompartido $acceso): void
    {
        abort_unless($acceso->esAdministrador($request->user()->id), 403, 'Solo Administración puede gestionar el muro del hospital.');
    }

    private function presentar(object $fila): array
    {
        $mime = $fila->archivo_mime ?? '';
        $tipo = str_starts_with($mime, 'image/') ? 'imagen' : (str_starts_with($mime, 'video/') ? 'video' : ($mime ? 'documento' : 'texto'));

        return ['id' => $fila->id, 'titulo' => $fila->titulo, 'descripcion' => $fila->descripcion,
            'categoria' => $fila->categoria, 'publicado' => (bool) $fila->publicado, 'fecha' => Carbon::parse($fila->created_at)->toIso8601String(),
            'tipo' => $tipo, 'archivoNombre' => $fila->archivo_nombre,
            'archivoUrl' => $fila->archivo_ruta ? '/api/public/muro/'.$fila->id.'/archivo?v='.urlencode($fila->updated_at) : null];
    }
}
