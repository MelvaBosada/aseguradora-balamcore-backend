<?php

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Schema::dropIfExists('api_keys');
    Schema::dropIfExists('aseguradoras');

    Schema::create('aseguradoras', function (Blueprint $table) {
        $table->id();
    });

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
});

function actuarComoSuperAdminApiKey(bool $superadmin): void
{
    $usuario = new Usuario;
    $usuario->forceFill([
        'id' => 1,
        'es_superadmin' => $superadmin,
    ]);

    Sanctum::actingAs($usuario);
}

it('restricts API key management endpoints to authenticated Super Admins', function () {
    $this->getJson('/api/superadmin/api-keys')->assertUnauthorized();

    actuarComoSuperAdminApiKey(false);
    $this->getJson('/api/superadmin/api-keys')->assertForbidden();
});

it('creates keys once, stores only the hash and never returns secrets in the list', function () {
    actuarComoSuperAdminApiKey(true);

    $response = $this->postJson('/api/superadmin/api-keys', [
        'nombre' => 'Equipo externo',
        'listados' => ['planes'],
        'dias' => 30,
    ])->assertCreated()
        ->assertJsonPath('data.nombre', 'Equipo externo')
        ->assertJsonPath('data.listados.0', 'planes');

    $plainTextKey = $response->json('api_key');
    expect($plainTextKey)->toStartWith('bc_live_')
        ->and(DB::table('api_keys')->value('hash'))->toBe(hash('sha256', $plainTextKey));

    $this->getJson('/api/superadmin/api-keys')
        ->assertOk()
        ->assertJsonMissing(['api_key' => $plainTextKey])
        ->assertJsonMissing(['hash' => hash('sha256', $plainTextKey)])
        ->assertJsonPath('data.0.prefijo', substr($plainTextKey, 0, 12));
});

it('requires an insurer for policy keys and permits revoking an existing key', function () {
    actuarComoSuperAdminApiKey(true);

    $this->postJson('/api/superadmin/api-keys', [
        'nombre' => 'Equipo externo',
        'listados' => ['polizas'],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('id_aseguradora');

    DB::table('aseguradoras')->insert(['id' => 5]);
    $created = $this->postJson('/api/superadmin/api-keys', [
        'nombre' => 'Equipo externo',
        'listados' => ['polizas'],
        'id_aseguradora' => 5,
    ])->assertCreated();

    $id = $created->json('data.id');
    $this->patchJson("/api/superadmin/api-keys/{$id}/revocar")
        ->assertOk()
        ->assertJson(['message' => 'API key revocada.']);

    expect((bool) DB::table('api_keys')->where('id', $id)->value('activa'))->toBeFalse();
});
