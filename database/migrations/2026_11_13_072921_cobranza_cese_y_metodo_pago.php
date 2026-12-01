<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cobranza (se corre DESPUÉS de 2026_11_11_000000_recibos_y_pagos_en_linea):
 *
 *  polizas_recibos : con qué se pagó cada recibo (stripe | migracion | manual...) y su referencia.
 *  polizas         : desde cuándo la póliza dejó de surtir efectos por falta de pago (LSCS art. 40).
 *  aseguradora_configuracion.suspender_por_falta_pago : si la aseguradora quiere que el sistema
 *                    suspenda solo las pólizas con recibos vencidos fuera del plazo de gracia.
 *                    Por defecto APAGADO: suspender pólizas es una decisión de negocio, no un efecto sorpresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('polizas_recibos', function (Blueprint $t) {
            $t->string('metodo_pago', 20)->nullable();           // stripe | migracion | manual
            $t->string('referencia_pago', 100)->nullable();
            $t->unsignedBigInteger('registrado_por')->nullable(); // usuario, para pagos manuales
        });

        Schema::table('polizas', fn (Blueprint $t) => $t->date('fecha_cese_efectos')->nullable());

        Schema::table('aseguradora_configuracion', fn (Blueprint $t) => $t->boolean('suspender_por_falta_pago')->default(false));
    }

    public function down(): void
    {
        Schema::table('aseguradora_configuracion', fn (Blueprint $t) => $t->dropColumn('suspender_por_falta_pago'));
        Schema::table('polizas', fn (Blueprint $t) => $t->dropColumn('fecha_cese_efectos'));
        Schema::table('polizas_recibos', fn (Blueprint $t) => $t->dropColumn(['metodo_pago', 'referencia_pago', 'registrado_por']));
    }
};