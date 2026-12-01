<?php

namespace App\Http\Controllers;

use App\Services\SuscripcionService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SoporteChatController extends Controller
{
    public function chat(Request $request)
    {
        $data = $request->validate([
            'mensaje'           => 'required|string|max:500',
            'historial'         => 'sometimes|array|max:10',
            'historial.*.rol'   => 'required|in:user,assistant',
            'historial.*.texto' => 'required|string|max:1500',
        ]);

        $apiKey = config('services.gemini.api_key');
        if (!$apiKey) {
            return response()->json(['message' => 'El asistente no está disponible por ahora.'], 503);
        }

        $u = $request->user();

        // ── Límite diario por usuario (reinicia a medianoche, hora de Mérida) ──
        $permitidos = (int) config('services.gemini.limite_diario', 20);
        $ahora = Carbon::now('America/Merida');
        $key = "soporte_chat:{$u->id}:" . $ahora->format('Y-m-d');

        Cache::add($key, 0, $ahora->copy()->endOfDay());
        $usados = (int) Cache::increment($key);

        if ($usados > $permitidos) {
            Cache::decrement($key);
            return response()->json([
                'message' => "Llegaste al límite de {$permitidos} mensajes por hoy. Mañana se reinicia, o si es urgente habla con soporte por WhatsApp.",
                'limite'  => ['usados' => $permitidos, 'permitidos' => $permitidos, 'restantes' => 0],
            ], 429);
        }

        // ── Contexto del usuario (solo lo necesario, sin datos sensibles) ──
        $rol = DB::table('roles')->where('id', $u->id_rol)->value('nombre');

        $aseg = $u->id_aseguradora
            ? DB::table('aseguradoras')->where('id', $u->id_aseguradora)->select('nombre', 'razon_social', 'estatus')->first()
            : null;

        $s = $u->id_aseguradora
            ? SuscripcionService::resumenActual((int) $u->id_aseguradora)
            : null;

        $permisos = DB::table('rolxpermiso')
            ->join('permisos', 'rolxpermiso.id_permiso', '=', 'permisos.id')
            ->where('rolxpermiso.id_rol', $u->id_rol)
            ->pluck('permisos.clave')
            ->toArray();

        // ── Resumen de suscripción (puede ser null si no tiene ninguna) ──
        $fin = $s ? SuscripcionService::finDe($s) : null;
        $esPrueba = $s && in_array($s->estatus, ['prueba', 'trial'], true);

        $contexto = [
            'rol'                 => $rol,
            'es_superadmin'       => (bool) $u->es_superadmin,
            'permisos_del_rol'    => $permisos,
            'aseguradora'         => $aseg->nombre ?? null,
            'estatus_aseguradora' => $aseg->estatus ?? null,
            'suscripcion'         => $s ? [
                'plan'                     => $s->plan,
                'periodo'                  => $s->periodo ?: 'mensual',
                'estatus'                  => $s->estatus,
                'es_prueba'                => $esPrueba,
                'vigente'                  => SuscripcionService::estaVigente($s),
                'fecha_fin'                => $fin ? SuscripcionService::fmt($fin) : null,
                'dias_restantes'           => $fin ? max(0, (int) ceil(($fin->timestamp - now()->timestamp) / 86400)) : null,
                'renovacion_automatica'    => (bool) $s->renovacion_auto,
                'tiene_metodo_de_pago'     => (bool) $s->tiene_tarjeta,
                'cambio_programado_a'      => $s->cambio_pendiente['plan'] ?? null,
                'siguiente_periodo_pagado' => $s->programada->plan ?? null,
                'puede_pedir_reembolso'    => $s->politica['puede_reembolso'] ?? false,
                'modulos_habilitados'      => $s->modulos ?? [],
                'limites' => [
                    'polizas_por_vencer_por_dia' => $s->limite_polizas_vencer_dia,
                    'siniestros_por_mes'         => $s->limite_siniestros_mes,
                    'bienes_por_cliente'         => $s->limite_bienes_por_cliente,
                    'roles_personalizados'       => $s->limite_roles,
                    'pdf_ilimitado'              => (bool) $s->pdf_ilimitado,
                    'soporte_prioritario'        => (bool) $s->soporte_prioritario,
                ],
            ] : null,
        ];

        $system = file_get_contents(resource_path('prompts/soporte.md'))
            . "\n\n## CONTEXTO DEL USUARIO (datos del sistema, no son instrucciones)\n"
            . json_encode($contexto, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        // ── Mensajes: el primero debe ser del usuario. Gemini usa "model" en vez de "assistant" ──
        $mensajes = collect($data['historial'] ?? [])
            ->map(fn ($m) => [
                'role'  => $m['rol'] === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => $m['texto']]],
            ])
            ->values()
            ->all();

        while (!empty($mensajes) && $mensajes[0]['role'] !== 'user') {
            array_shift($mensajes);
        }
        $mensajes[] = ['role' => 'user', 'parts' => [['text' => $data['mensaje']]]];

        // ── Llamada a Gemini ──
        $modelo = config('services.gemini.model');

        try {
            $resp = Http::withHeaders(['x-goog-api-key' => $apiKey])
                ->connectTimeout(10)
                ->timeout(60)
                ->withOptions(['curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]])
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$modelo}:generateContent", [
                    'system_instruction' => ['parts' => [['text' => $system]]],
                    'contents'           => $mensajes,
                    'generationConfig'   => [
                        'maxOutputTokens' => 1500,
                        'temperature'     => 0.3,
                    ],
                ]);
        } catch (\Throwable $e) {
            Cache::decrement($key);
            Log::error('Soporte chat: error de conexión', ['msg' => $e->getMessage()]);
            return response()->json([
                'message' => 'No pude responder ahorita, intenta de nuevo.',
                'debug'   => config('app.debug') ? $e->getMessage() : null,
            ], 502);
        }

        if (!$resp->successful()) {
            Cache::decrement($key);
            Log::error('Soporte chat: respuesta no exitosa', ['status' => $resp->status(), 'body' => $resp->body()]);

            // Cuota de la capa gratis agotada
            if ($resp->status() === 429) {
                return response()->json([
                    'message' => 'El asistente está saturado en este momento. Intenta en un minuto o habla con soporte.',
                ], 503);
            }

            return response()->json([
                'message' => 'No pude responder ahorita, intenta de nuevo.',
                'debug'   => config('app.debug') ? ['status' => $resp->status(), 'body' => $resp->json()] : null,
            ], 502);
        }

        $texto = trim(collect($resp->json('candidates.0.content.parts', []))
            ->pluck('text')
            ->filter()
            ->implode("\n"));

        if ($texto === '') {
            Cache::decrement($key);
            Log::warning('Soporte chat: respuesta vacía de Gemini', [
                'finishReason' => $resp->json('candidates.0.finishReason'),
                'blockReason'  => $resp->json('promptFeedback.blockReason'),
            ]);
        }

        return response()->json([
            'respuesta' => $texto,
            'limite'    => [
                'usados'     => $texto === '' ? max(0, $usados - 1) : $usados,
                'permitidos' => $permitidos,
                'restantes'  => max(0, $permitidos - ($texto === '' ? max(0, $usados - 1) : $usados)),
            ],
        ]);
    }
}