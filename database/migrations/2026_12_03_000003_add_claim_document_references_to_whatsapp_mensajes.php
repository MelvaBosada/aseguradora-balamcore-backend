<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->unsignedBigInteger('evaluacion_id')->nullable()->index();
            $table->unsignedBigInteger('indemnizacion_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->dropIndex(['evaluacion_id']);
            $table->dropIndex(['indemnizacion_id']);
            $table->dropColumn(['evaluacion_id', 'indemnizacion_id']);
        });
    }
};
