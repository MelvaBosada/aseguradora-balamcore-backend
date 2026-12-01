<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_keys', function (Blueprint $t) {
            $t->id();
            $t->string('nombre', 100);
            $t->string('prefijo', 16);
            $t->string('hash', 64)->unique();
            $t->json('listados');
            $t->boolean('activa')->default(true);
            $t->timestamp('expira_en')->nullable();
            $t->timestamp('ultimo_uso')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_keys');
    }
};
