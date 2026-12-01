<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    Schema::dropIfExists('planxmodulo');
    Schema::dropIfExists('modulos');
    Schema::dropIfExists('planes');
    Schema::dropIfExists('polizas');
    Schema::dropIfExists('clientes');
    Schema::dropIfExists('empleados');
    Schema::dropIfExists('aseguradoras');
    Schema::dropIfExists('api_keys');

    Schema::create('api_keys', function (Blueprint $table) {
        $table->id();
        $table->string('nombre', 100);
        $table->string('prefijo', 16);
        $table->string('hash', 64)->unique();
        $table->json('listados');
        $table->unsignedBigInteger('id_aseguradora')->nullable();
        $table->boolean('activa')->default(true);
        $table->timestamp('expira_en')->nullable();
        $table->timestamp('ultimo_uso')->nullable();
        $table->timestamps();
    });

    Schema::create('planes', function (Blueprint $table) {
        $table->id();
        $table->string('nombre');
        $table->decimal('precio', 10, 2);
        $table->decimal('precio_anual', 10, 2)->nullable();
        $table->boolean('pdf_ilimitado')->default(false);
        $table->boolean('soporte_prioritario')->default(false);
        $table->integer('limite_polizas_vencer_dia')->nullable();
        $table->integer('limite_siniestros_mes')->nullable();
        $table->integer('limite_bienes_por_cliente')->nullable();
        $table->integer('limite_roles')->default(0);
    });

    Schema::create('modulos', function (Blueprint $table) {
        $table->id();
        $table->string('clave');
    });

    Schema::create('planxmodulo', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('id_plan');
        $table->unsignedBigInteger('id_modulo');
    });

    Schema::create('aseguradoras', function (Blueprint $table) {
        $table->id();
    });

    Schema::create('clientes', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('id_aseguradora');
        $table->string('nombre');
        $table->string('apellidos');
    });

    Schema::create('empleados', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('id_aseguradora');
        $table->string('nombre');
        $table->string('apellidos');
    });

    Schema::create('polizas', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('id_aseguradora');
        $table->unsignedBigInteger('id_cliente');
        $table->unsignedBigInteger('id_empleado');
        $table->string('numero_poliza', 30);
        $table->string('tipo');
        $table->string('estatus');
        $table->dateTime('fecha_emision');
        $table->date('fecha_inicio');
        $table->date('fecha_fin');
        $table->decimal('suma_asegurada', 10, 2);
        $table->decimal('prima_neta', 10, 2);
        $table->decimal('derecho_poliza', 10, 2);
        $table->decimal('iva', 10, 2);
        $table->decimal('prima_total', 10, 2);
        $table->string('forma_pago');
        $table->integer('dia_pago')->nullable();
        $table->date('fecha_primer_pago')->nullable();
        $table->date('siguiente_pago')->nullable();
        $table->string('observaciones')->nullable();
        $table->dateTime('aviso_enviado_at')->nullable();
        $table->string('documento_ruta', 255)->nullable();
        $table->string('documento_nombre', 255)->nullable();
        $table->unsignedInteger('documento_tamanio')->nullable();
        $table->date('fecha_cese_efectos')->nullable();
        $table->timestamp('deleted_at')->nullable();
        $table->unsignedBigInteger('deleted_by')->nullable();
    });
});

it('rejects missing and invalid keys and returns 404 for unknown listados', function () {
    $this->getJson('/api/v1/listados')->assertUnauthorized();

    $this->withHeader('X-API-Key', 'mala')
        ->getJson('/api/v1/listados/planes')
        ->assertUnauthorized();

    $this->getJson('/api/v1/listados/otracosa')->assertNotFound();
});

it('returns permitted listados and denies listados not assigned to a key', function () {
    $token = 'bc_live_'.Str::random(40);
    $keyId = DB::table('api_keys')->insertGetId([
        'nombre' => 'Prueba',
        'prefijo' => substr($token, 0, 12),
        'hash' => hash('sha256', $token),
        'listados' => json_encode(['planes']),
        'id_aseguradora' => null,
        'activa' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('planes')->insert([
        'id' => 1,
        'nombre' => 'Plan de prueba',
        'precio' => 100,
        'precio_anual' => 1000,
        'pdf_ilimitado' => true,
        'soporte_prioritario' => false,
        'limite_polizas_vencer_dia' => 10,
        'limite_siniestros_mes' => 5,
        'limite_bienes_por_cliente' => 3,
        'limite_roles' => 2,
    ]);
    DB::table('modulos')->insert(['id' => 1, 'clave' => 'polizas']);
    DB::table('planxmodulo')->insert(['id_plan' => 1, 'id_modulo' => 1]);

    $this->withHeader('X-API-Key', $token)
        ->getJson('/api/v1/listados')
        ->assertOk()
        ->assertExactJson(['data' => ['planes']]);

    $this->getJson('/api/v1/listados/planes')
        ->assertOk()
        ->assertJsonPath('listado', 'planes')
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.nombre', 'Plan de prueba')
        ->assertJsonPath('data.0.precio_mensual', 100)
        ->assertJsonPath('data.0.precio_anual', 1000)
        ->assertJsonPath('data.0.moneda', 'MXN')
        ->assertJsonPath('data.0.modulos.0', 'polizas')
        ->assertJsonStructure(['generado_en', 'data' => [[
            'id',
            'nombre',
            'precio_mensual',
            'precio_anual',
            'moneda',
            'pdf_ilimitado',
            'soporte_prioritario',
            'limites' => [
                'polizas_por_vencer_por_dia',
                'siniestros_por_mes',
                'bienes_por_cliente',
                'roles_personalizados',
            ],
            'modulos',
        ]]]);

    $ultimoUso = DB::table('api_keys')->where('id', $keyId)->value('ultimo_uso');
    expect($ultimoUso)->not->toBeNull();

    Artisan::call('apikey:gestionar', ['accion' => 'listar']);
    expect(Artisan::output())
        ->toContain(substr($token, 0, 12).'...')
        ->toContain(substr($ultimoUso, 0, 10));

    $limitedToken = 'bc_live_'.Str::random(40);
    DB::table('api_keys')->insert([
        'nombre' => 'Sin permisos',
        'prefijo' => substr($limitedToken, 0, 12),
        'hash' => hash('sha256', $limitedToken),
        'listados' => json_encode([]),
        'id_aseguradora' => null,
        'activa' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withHeader('X-API-Key', $limitedToken)
        ->getJson('/api/v1/listados/planes')
        ->assertForbidden();
});

it('rejects expired and revoked keys', function () {
    $token = 'bc_live_'.Str::random(40);
    $keyId = DB::table('api_keys')->insertGetId([
        'nombre' => 'Prueba',
        'prefijo' => substr($token, 0, 12),
        'hash' => hash('sha256', $token),
        'listados' => json_encode(['planes']),
        'id_aseguradora' => null,
        'activa' => true,
        'expira_en' => now()->subSecond(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withHeader('X-API-Key', $token)
        ->getJson('/api/v1/listados/planes')
        ->assertUnauthorized();

    DB::table('api_keys')->where('id', $keyId)->update([
        'expira_en' => now()->addDay(),
        'activa' => false,
    ]);

    $this->getJson('/api/v1/listados/planes')->assertUnauthorized();
});

it('returns policy fields and related names only for the insurer assigned to the key', function () {
    DB::table('aseguradoras')->insert([['id' => 1], ['id' => 2]]);
    DB::table('clientes')->insert([
        ['id' => 100, 'id_aseguradora' => 1, 'nombre' => 'Cliente', 'apellidos' => 'Uno'],
        ['id' => 101, 'id_aseguradora' => 2, 'nombre' => 'Cliente', 'apellidos' => 'Dos'],
    ]);
    DB::table('empleados')->insert([
        ['id' => 200, 'id_aseguradora' => 1, 'nombre' => 'Empleado', 'apellidos' => 'Uno'],
        ['id' => 201, 'id_aseguradora' => 2, 'nombre' => 'Empleado', 'apellidos' => 'Dos'],
    ]);

    $poliza = fn (
        int $id,
        int $idAseguradora,
        string $numero,
        string $tipo,
        ?string $deletedAt = null,
        ?int $deletedBy = null
    ) => [
        'id' => $id,
        'id_aseguradora' => $idAseguradora,
        'id_cliente' => 100,
        'id_empleado' => 200,
        'numero_poliza' => $numero,
        'tipo' => $tipo,
        'estatus' => 'activa',
        'fecha_emision' => '2025-12-01 10:00:00',
        'fecha_inicio' => '2026-01-01',
        'fecha_fin' => '2026-12-31',
        'suma_asegurada' => 100000,
        'prima_neta' => 5000,
        'derecho_poliza' => 100,
        'iva' => 816,
        'prima_total' => 5916,
        'forma_pago' => 'anual',
        'dia_pago' => null,
        'fecha_primer_pago' => null,
        'siguiente_pago' => null,
        'observaciones' => 'Observación de prueba',
        'aviso_enviado_at' => null,
        'documento_ruta' => 'polizas/documento.pdf',
        'documento_nombre' => 'documento.pdf',
        'documento_tamanio' => 1024,
        'fecha_cese_efectos' => null,
        'deleted_at' => $deletedAt,
        'deleted_by' => $deletedBy,
    ];

    $primeraPoliza = $poliza(10, 1, 'POL-ASEG-1', 'autos');
    $segundaPoliza = array_merge($poliza(20, 2, 'POL-ASEG-2', 'hogar'), [
        'id' => 20,
        'id_cliente' => 101,
        'id_empleado' => 201,
    ]);
    $polizaEliminada = $poliza(30, 1, 'POL-ASEG-1-ELIMINADA', 'autos', now()->toDateTimeString(), 9);

    DB::table('polizas')->insert([$primeraPoliza, $segundaPoliza, $polizaEliminada]);

    $token = 'bc_live_'.Str::random(40);
    DB::table('api_keys')->insert([
        'nombre' => 'Sistema pólizas aseguradora 1',
        'prefijo' => substr($token, 0, 12),
        'hash' => hash('sha256', $token),
        'listados' => json_encode(['polizas']),
        'id_aseguradora' => 1,
        'activa' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withHeader('X-API-Key', $token)
        ->getJson('/api/v1/listados/polizas')
        ->assertOk()
        ->assertJsonPath('listado', 'polizas')
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.numero_poliza', 'POL-ASEG-1')
        ->assertJsonPath('data.0.tipo', 'autos')
        ->assertJsonPath('data.0.cliente_nombre', 'Cliente Uno')
        ->assertJsonPath('data.0.empleado_nombre', 'Empleado Uno')
        ->assertJsonMissingPath('data.0.observaciones')
        ->assertJsonMissingPath('data.0.documento_nombre')
        ->assertJsonMissingPath('data.0.fecha_cese_efectos')
        ->assertJsonMissingPath('data.0.documento_ruta')
        ->assertJsonMissingPath('data.0.documento_tamanio')
        ->assertJsonMissingPath('data.0.deleted_at')
        ->assertJsonMissingPath('data.0.deleted_by')
        ->assertJsonMissingPath('data.0.id')
        ->assertJsonMissingPath('data.0.id_aseguradora')
        ->assertJsonMissingPath('data.0.id_cliente')
        ->assertJsonMissingPath('data.0.id_empleado')
        ->assertJsonMissing(['numero_poliza' => 'POL-ASEG-1-ELIMINADA'])
        ->assertJsonStructure(['data' => [[
            'numero_poliza',
            'tipo',
            'estatus',
            'fecha_emision',
            'fecha_inicio',
            'fecha_fin',
            'suma_asegurada',
            'prima_neta',
            'derecho_poliza',
            'iva',
            'prima_total',
            'forma_pago',
            'dia_pago',
            'fecha_primer_pago',
            'siguiente_pago',
            'aviso_enviado_at',
            'cliente_nombre',
            'empleado_nombre',
        ]]]);

    $sinAseguradora = 'bc_live_'.Str::random(40);
    DB::table('api_keys')->insert([
        'nombre' => 'Sistema sin alcance',
        'prefijo' => substr($sinAseguradora, 0, 12),
        'hash' => hash('sha256', $sinAseguradora),
        'listados' => json_encode(['polizas']),
        'id_aseguradora' => null,
        'activa' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withHeader('X-API-Key', $sinAseguradora)
        ->getJson('/api/v1/listados/polizas')
        ->assertForbidden();
});

it('requires an existing insurer when creating a policies API key', function () {
    Artisan::call('apikey:gestionar', [
        'accion' => 'crear',
        'valor' => 'Sistema externo',
        '--listados' => 'polizas',
    ]);
    expect(Artisan::output())->toContain('--aseguradora=ID');

    Artisan::call('apikey:gestionar', [
        'accion' => 'crear',
        'valor' => 'Sistema externo',
        '--listados' => 'polizas',
        '--aseguradora' => '999',
    ]);
    expect(Artisan::output())->toContain('La aseguradora indicada no existe.');

    DB::table('aseguradoras')->insert(['id' => 1]);
    Artisan::call('apikey:gestionar', [
        'accion' => 'crear',
        'valor' => 'Sistema externo',
        '--listados' => 'polizas',
        '--aseguradora' => '1',
    ]);

    $key = DB::table('api_keys')->first();
    expect((int) $key->id_aseguradora)->toBe(1)
        ->and(strlen($key->hash))->toBe(64);
});

it('allows the configured frontend origin to make the API key preflight request', function () {
    $this->withHeaders([
        'Origin' => 'http://localhost:5173',
        'Access-Control-Request-Method' => 'GET',
        'Access-Control-Request-Headers' => 'x-api-key',
    ])->options('/api/v1/listados/planes')
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')
        ->assertHeader('Access-Control-Allow-Headers', 'x-api-key');
});
