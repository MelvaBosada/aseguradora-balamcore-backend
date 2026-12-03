<?php

use App\Http\Middleware\EnsureSuscripcionVigente;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Schema::dropIfExists('clientes');
    Schema::create('clientes', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('id_aseguradora');
        $table->string('nombre')->nullable();
        $table->string('apellidos')->nullable();
        $table->date('fecha_nacimiento')->nullable();
        $table->string('genero')->nullable();
        $table->string('estado_civil')->nullable();
        $table->string('nacionalidad')->nullable();
        $table->string('curp')->nullable();
        $table->string('rfc')->nullable();
        $table->string('tipo_identificacion')->nullable();
        $table->string('numero_identificacion')->nullable();
        $table->string('numero_de_telefono', 15)->nullable();
        $table->string('telefono_alternativo')->nullable();
        $table->string('correo')->nullable();
        $table->string('domicilio')->nullable();
        $table->string('municipio')->nullable();
        $table->string('estado')->nullable();
        $table->string('codigo_postal')->nullable();
        $table->string('ocupacion')->nullable();
        $table->dateTime('fecha_registro')->nullable();
        $table->string('estatus')->default('activo');
    });

    $migration = require database_path('migrations/2026_12_03_000001_add_whatsapp_preferences_to_clientes_table.php');
    $migration->up();
});

afterEach(function () {
    Schema::dropIfExists('clientes');
});

it('updates a client phone number when WhatsApp preference columns exist', function () {
    DB::table('clientes')->insert([
        'id' => 513,
        'id_aseguradora' => 7,
        'nombre' => 'Cliente',
        'apellidos' => 'Prueba',
        'numero_de_telefono' => '9990000000',
    ]);

    $user = (new User)->forceFill([
        'id' => 1,
        'id_aseguradora' => 7,
    ]);

    $this->actingAs($user, 'sanctum')
        ->withoutMiddleware(EnsureSuscripcionVigente::class)
        ->putJson('/api/clientes/513', ['telefono' => '9994207396'])
        ->assertOk()
        ->assertJsonPath('cliente.numero_de_telefono', '9994207396');

    expect(DB::table('clientes')->where('id', 513)->value('numero_de_telefono'))
        ->toBe('9994207396');
});
