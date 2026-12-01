<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cobranza de pólizas (PostgreSQL).
 *
 *  polizas_recibos : cada pago que debe hacer el asegurado. Una póliza de pago mensual tiene 12 recibos;
 *                    un endoso que AUMENTA la prima genera su propio recibo.
 *  pagos_recibos   : cada intento de pago en línea (una sesión de Stripe Checkout puede liquidar varios recibos).
 *  aseguradora_configuracion: si el cobro en línea está activo, la cuenta Stripe de la aseguradora y los días de gracia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('polizas_recibos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_aseguradora');
            $t->unsignedBigInteger('id_poliza');
            $t->unsignedBigInteger('id_endoso')->nullable();
            $t->string('numero_recibo', 70);                       // A-2026-001-000051-R01 | ...-E001-R01
            $t->string('tipo', 10)->default('poliza');             // poliza | endoso
            $t->unsignedSmallInteger('consecutivo');               // orden de pago dentro de su grupo
            $t->date('periodo_desde');
            $t->date('periodo_hasta');
            $t->date('fecha_vencimiento');                         // fecha límite de pago
            $t->decimal('prima_neta', 12, 2);
            $t->decimal('derecho_poliza', 12, 2)->default(0);      // solo en el primer recibo
            $t->decimal('iva', 12, 2)->default(0);
            $t->decimal('total', 12, 2);
            $t->string('estatus', 12)->default('pendiente');      // pendiente | pagado | cancelado
            $t->timestamp('fecha_pago')->nullable();
            $t->unsignedBigInteger('id_pago')->nullable();
            $t->timestamps();

            $t->foreign('id_poliza')->references('id')->on('polizas')->onDelete('cascade');
            $t->unique(['id_aseguradora', 'numero_recibo'], 'polizas_recibos_numero_unico');
            $t->index(['id_poliza', 'estatus'], 'polizas_recibos_poliza_estatus_idx');
        });
        DB::statement("ALTER TABLE polizas_recibos ADD CONSTRAINT polizas_recibos_estatus_check
            CHECK (estatus IN ('pendiente','pagado','cancelado'))");

        Schema::create('pagos_recibos', function (Blueprint $t) {
            $t->id();
            $t->uuid('referencia')->unique();                       // la que ve el cliente al volver de Stripe
            $t->unsignedBigInteger('id_aseguradora');
            $t->unsignedBigInteger('id_poliza');
            $t->jsonb('recibos_ids');
            $t->decimal('monto', 12, 2);
            $t->string('email', 150);
            // pendiente -> esperando_pago (OXXO: ya tiene ficha) -> pagado | fallido | expirado | revision
            $t->string('estatus', 20)->default('pendiente');
            $t->string('stripe_session_id', 120)->nullable()->unique();
            $t->string('stripe_payment_intent', 120)->nullable();
            $t->string('stripe_account', 60)->nullable();
            $t->string('nota', 255)->nullable();
            $t->timestamp('fecha_pago')->nullable();
            $t->timestamps();

            $t->index(['id_poliza', 'estatus']);
        });
        DB::statement("ALTER TABLE pagos_recibos ADD CONSTRAINT pagos_recibos_estatus_check
            CHECK (estatus IN ('pendiente','esperando_pago','pagado','fallido','expirado','revision'))");

        Schema::table('aseguradora_configuracion', function (Blueprint $t) {
            $t->boolean('pago_online_activo')->default(false);
            $t->string('stripe_account_id', 60)->nullable();       // cuenta conectada (Stripe Connect) de la aseguradora
            $t->unsignedSmallInteger('dias_gracia_pago')->default(30);
        });
    }

    public function down(): void
    {
        Schema::table('aseguradora_configuracion', fn (Blueprint $t) => $t->dropColumn([
            'pago_online_activo', 'stripe_account_id', 'dias_gracia_pago',
        ]));
        Schema::dropIfExists('pagos_recibos');
        Schema::dropIfExists('polizas_recibos');
    }
};
