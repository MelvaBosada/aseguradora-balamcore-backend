<?php

namespace App\Http\Controllers;

use App\Services\GseaApiException;
use App\Services\GseaFoliosService;
use Illuminate\Support\Facades\Log;

class GseaFoliosController extends Controller
{
    public function index(GseaFoliosService $folios)
    {
        try {
            return response()->json($folios->listar());
        } catch (GseaApiException $e) {
            Log::warning('No se pudo consultar el listado de folios de G-SEA.', [
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], $e->httpStatus);
        }
    }
}
