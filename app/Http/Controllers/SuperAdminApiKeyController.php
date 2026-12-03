<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SuperAdminApiKeyController extends Controller
{
    public function index()
    {
        $keys = DB::table('api_keys')
            ->orderByDesc('id')
            ->get([
                'id',
                'nombre',
                'prefijo',
                'listados',
                'id_aseguradora',
                'activa',
                'expira_en',
                'ultimo_uso',
                'created_at',
            ])
            ->map(fn ($key) => [
                'id' => $key->id,
                'nombre' => $key->nombre,
                'prefijo' => $key->prefijo,
                'listados' => json_decode($key->listados, true) ?? [],
                'id_aseguradora' => $key->id_aseguradora,
                'activa' => (bool) $key->activa,
                'expira_en' => $key->expira_en,
                'ultimo_uso' => $key->ultimo_uso,
                'created_at' => $key->created_at,
            ]);

        return response()->json(['data' => $keys]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nombre' => ['required', 'string', 'max:100'],
            'listados' => ['required', 'array', 'min:1'],
            'listados.*' => ['required', 'string', 'distinct', Rule::in(ApiListadosController::LISTADOS)],
            'id_aseguradora' => ['nullable', 'integer', 'exists:aseguradoras,id'],
            'dias' => ['nullable', 'integer', 'min:1'],
        ]);

        $listados = array_values(array_unique($validated['listados']));
        if (in_array('polizas', $listados, true) && empty($validated['id_aseguradora'])) {
            throw ValidationException::withMessages([
                'id_aseguradora' => ['Selecciona la aseguradora para permitir el listado de pólizas.'],
            ]);
        }

        $plainTextKey = 'bc_live_'.Str::random(40);
        $expiresAt = isset($validated['dias'])
            ? now()->addDays($validated['dias'])
            : null;

        $id = DB::table('api_keys')->insertGetId([
            'nombre' => $validated['nombre'],
            'prefijo' => substr($plainTextKey, 0, 12),
            'hash' => hash('sha256', $plainTextKey),
            'listados' => json_encode($listados),
            'id_aseguradora' => $validated['id_aseguradora'] ?? null,
            'activa' => true,
            'expira_en' => $expiresAt,
            'ultimo_uso' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'message' => 'API key creada. Cópiala ahora; no se volverá a mostrar.',
            'api_key' => $plainTextKey,
            'data' => [
                'id' => $id,
                'nombre' => $validated['nombre'],
                'prefijo' => substr($plainTextKey, 0, 12),
                'listados' => $listados,
                'id_aseguradora' => $validated['id_aseguradora'] ?? null,
                'activa' => true,
                'expira_en' => $expiresAt?->toIso8601String(),
            ],
        ], 201);
    }

    public function revoke(int $id)
    {
        $updated = DB::table('api_keys')
            ->where('id', $id)
            ->where('activa', true)
            ->update([
                'activa' => false,
                'updated_at' => now(),
            ]);

        if (! $updated) {
            abort_unless(DB::table('api_keys')->where('id', $id)->exists(), 404, 'API key no encontrada.');
        }

        return response()->json(['message' => 'API key revocada.']);
    }
}
