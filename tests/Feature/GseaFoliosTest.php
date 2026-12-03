<?php

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Schema::dropIfExists('rolxpermiso');
    Schema::dropIfExists('permisos');
    Schema::dropIfExists('roles');

    Schema::create('roles', function (Blueprint $table) {
        $table->id();
        $table->string('nombre');
    });

    Schema::create('permisos', function (Blueprint $table) {
        $table->id();
        $table->string('nombre');
        $table->string('descripcion')->nullable();
        $table->string('clave')->unique();
    });

    Schema::create('rolxpermiso', function (Blueprint $table) {
        $table->unsignedBigInteger('id_rol');
        $table->unsignedBigInteger('id_permiso');
    });
});

function autenticarConPermisoFolios(): void
{
    $rolId = DB::table('roles')->insertGetId(['nombre' => 'Administrador']);
    $permisoId = DB::table('permisos')->insertGetId([
        'nombre' => 'Folios G-SEA',
        'descripcion' => 'Consulta de folios G-SEA',
        'clave' => 'gsea.folios',
    ]);

    DB::table('rolxpermiso')->insert([
        'id_rol' => $rolId,
        'id_permiso' => $permisoId,
    ]);

    $usuario = new Usuario;
    $usuario->forceFill([
        'id' => 1,
        'id_rol' => $rolId,
        'es_superadmin' => false,
    ]);

    Sanctum::actingAs($usuario);
}

it('requires Sanctum authentication and the G-SEA folios permission', function () {
    $this->getJson('/api/folios')->assertUnauthorized();

    $usuario = new Usuario;
    $usuario->forceFill([
        'id' => 1,
        'id_rol' => 999,
        'es_superadmin' => false,
    ]);
    Sanctum::actingAs($usuario);

    $this->getJson('/api/folios')->assertForbidden();
});

it('fetches folios from G-SEA and returns only the approved fields', function () {
    autenticarConPermisoFolios();
    config([
        'services.gsea.base_url' => 'https://gsea.example/api/',
        'services.gsea.api_key' => 'test-only-gsea-key',
    ]);

    Http::fake([
        'https://gsea.example/api/v1/listados/folios' => Http::response([
            'success' => true,
            'total' => 1,
            'data' => [[
                'folio' => 'TR-1042',
                'tipo' => 'Emisión',
                'tipo_tramite' => null,
                'etapa' => 'Revisión',
                'estado' => null,
                'semaforo' => 'verde',
                'nombre_agente' => 'Agente de prueba',
                'ramo' => 'Autos',
                'subramo' => 'Tradicional',
                'poliza_referencia' => 'REF-001',
                'aseguradora' => 'Aseguradora de prueba',
                'fecha_alta' => '2026-11-01',
                'fecha_ultima_modificacion' => '2026-12-01T17:20:00-06:00',
                'centro_emisor' => null,
                'dias_fecha_alta' => 30,
                'dias_etapa_actual' => 2,
                'workspace_id' => 99,
                'observaciones' => 'No exponer',
                'id' => 456,
            ]],
            'consultado_at' => '2026-12-02T18:00:00-06:00',
        ]),
    ]);

    $this->getJson('/api/folios')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.folio', 'TR-1042')
        ->assertJsonPath('data.0.dias_etapa_actual', 2)
        ->assertJsonPath('consultado_at', '2026-12-02T18:00:00-06:00')
        ->assertJsonMissingPath('data.0.id')
        ->assertJsonMissingPath('data.0.workspace_id')
        ->assertJsonMissingPath('data.0.observaciones')
        ->assertExactJsonStructure([
            'success',
            'total',
            'data' => [[
                'folio',
                'tipo',
                'tipo_tramite',
                'etapa',
                'estado',
                'semaforo',
                'nombre_agente',
                'ramo',
                'subramo',
                'poliza_referencia',
                'aseguradora',
                'fecha_alta',
                'fecha_ultima_modificacion',
                'centro_emisor',
                'dias_fecha_alta',
                'dias_etapa_actual',
            ]],
            'consultado_at',
        ]);

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === 'https://gsea.example/api/v1/listados/folios'
        && $request->hasHeader('Accept', 'application/json')
        && $request->hasHeader('X-API-Key', 'test-only-gsea-key'));
});

it('does not expose the upstream key when G-SEA fails', function () {
    autenticarConPermisoFolios();
    config([
        'services.gsea.base_url' => 'https://gsea.example/api',
        'services.gsea.api_key' => 'test-only-gsea-key',
    ]);
    Http::fake([
        '*' => Http::response(['message' => 'Unauthorized'], 401),
    ]);

    $this->getJson('/api/folios')
        ->assertStatus(502)
        ->assertJson(['message' => 'G-SEA respondió con HTTP 401.'])
        ->assertDontSee('test-only-gsea-key');
});

it('assigns the G-SEA permission to existing Administrador roles idempotently', function () {
    $adminId = DB::table('roles')->insertGetId(['nombre' => 'Administrador']);
    DB::table('roles')->insert(['nombre' => 'Operador']);

    $migration = require database_path('migrations/2026_12_03_073734_add_gsea_folios_permission.php');
    $migration->up();
    $migration->up();

    $permisoId = DB::table('permisos')->where('clave', 'gsea.folios')->value('id');

    expect(DB::table('permisos')->where('clave', 'gsea.folios')->count())->toBe(1)
        ->and(DB::table('rolxpermiso')->where('id_rol', $adminId)->where('id_permiso', $permisoId)->count())->toBe(1)
        ->and(DB::table('rolxpermiso')->count())->toBe(1);
});
