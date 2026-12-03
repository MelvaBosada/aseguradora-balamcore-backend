<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_mensajes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('cliente_id');
            $table->unsignedBigInteger('poliza_id')->nullable();
            $table->string('tipo', 80);
            $table->string('telefono', 30);
            $table->text('mensaje');
            $table->string('archivo')->nullable();
            $table->string('estado', 12)->default('pendiente');
            $table->json('respuesta_api')->nullable();
            $table->text('error')->nullable();
            $table->string('clave_unica')->unique();
            $table->timestamps();

            $table->index(['tenant_id', 'cliente_id', 'estado'], 'whatsapp_mensajes_tenant_cliente_estado_idx');
        });

        DB::statement("ALTER TABLE whatsapp_mensajes ADD CONSTRAINT whatsapp_mensajes_estado_check
            CHECK (estado IN ('pendiente', 'enviado', 'fallido'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_mensajes');
    }
};
