<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ApiKeyExterna
{
    public function handle(Request $request, Closure $next)
    {
        $token = (string) $request->header('X-API-Key', '');
        if ($token === '') {
            return response()->json(['message' => 'Falta la API key (header X-API-Key).'], 401);
        }

        $k = DB::table('api_keys')
            ->where('hash', hash('sha256', $token))
            ->where('activa', true)
            ->first();

        if (! $k || ($k->expira_en && Carbon::parse($k->expira_en)->isPast())) {
            return response()->json(['message' => 'API key inválida o expirada.'], 401);
        }

        $permitidos = json_decode($k->listados, true) ?? [];
        $pedido = $request->route('listado');

        if ($pedido && ! in_array($pedido, $permitidos, true)) {
            return response()->json(['message' => 'Tu API key no tiene acceso a este listado.'], 403);
        }

        DB::table('api_keys')->where('id', $k->id)->update(['ultimo_uso' => now()]);
        $request->attributes->set('api_key', $k);

        return $next($request);
    }
}
