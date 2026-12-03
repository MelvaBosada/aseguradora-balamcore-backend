<?php

namespace App\Http\Controllers;

use App\Models\Aseguradora;
use App\Services\AseguradoraLogoService;
use Illuminate\Http\Request;

/**
 * Nombre y logo de MI aseguradora para los documentos PDF (evaluación, indemnización).
 * El logo viaja ya incrustado (data URI) y reducido: así el PDF generado en el navegador
 * no depende de URLs externas ni de permisos CORS.
 */
class MarcaAseguradoraController extends Controller
{
    public function __construct(private AseguradoraLogoService $logos) {}

    public function show(Request $request)
    {
        $aseguradora = Aseguradora::find($request->user()->id_aseguradora);
        abort_if(! $aseguradora, 404, 'Aseguradora no encontrada.');

        return response()->json([
            'nombre' => $aseguradora->nombre,
            'razon_social' => $aseguradora->razon_social,
            'logo' => $this->logos->paraFrontend($aseguradora->logo),
        ])->header('Cache-Control', 'private, max-age=300');
    }
}
