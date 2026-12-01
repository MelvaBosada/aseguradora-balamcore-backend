<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

class CronController extends Controller
{
    public function suscripciones(Request $request)
    {
        $token = (string) config('services.cron.token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->header('X-Cron-Token')), 403, 'No autorizado');

        Artisan::call('suscripciones:cobrar');
        $cobros = trim(Artisan::output());

        Artisan::call('suscripciones:avisar');
        $avisos = trim(Artisan::output());

        // Es idempotente: si el cron corre cada hora, no duplica nada
        Artisan::call('polizas:marcar-vencidas');
        $polizas = trim(Artisan::output());

        // Cobranza de pólizas: genera recibos faltantes y suspende por falta de pago (si la aseguradora lo activó)
        Artisan::call('polizas:cobranza');
        $cobranza = trim(Artisan::output());

        return response()->json(['ok' => true, 'cobros' => $cobros, 'avisos' => $avisos, 'polizas' => $polizas, 'cobranza' => $cobranza]);
    }
}