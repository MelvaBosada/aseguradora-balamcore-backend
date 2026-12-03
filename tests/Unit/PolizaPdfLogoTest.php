<?php

namespace Tests\Unit;

use App\Models\Aseguradora;
use App\Models\Cliente;
use App\Models\Poliza;
use App\Services\AseguradoraLogoService;
use App\Services\PolizaBitacoraService;
use App\Services\PolizaCoberturasService;
use App\Services\PolizaFinanzasService;
use App\Services\PolizaPdfService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class PolizaPdfLogoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('bienes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_poliza');
        });
        Schema::create('coberturas', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('coberturas');
        Schema::dropIfExists('bienes');

        parent::tearDown();
    }

    public function test_it_embeds_the_insurer_logo_in_the_policy_pdf(): void
    {
        Storage::fake('public');
        $imagen = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($imagen);
        $logo = ob_get_clean();
        imagedestroy($imagen);
        Storage::disk('public')->put('logos/aseguradora.png', $logo);

        $aseguradora = (new Aseguradora)->forceFill([
            'id' => 7,
            'nombre' => 'Aseguradora Ejemplo',
            'logo' => 'logos/aseguradora.png',
        ]);
        $cliente = (new Cliente)->forceFill([
            'id' => 51,
            'id_aseguradora' => 7,
            'nombre' => 'Sabrina',
            'apellidos' => 'Bauch',
        ]);
        $poliza = (new Poliza)->forceFill([
            'id' => 82,
            'id_aseguradora' => 7,
            'id_cliente' => 51,
            'numero_poliza' => 'POL-000082',
            'tipo' => 'autos',
            'estatus' => 'activa',
            'fecha_emision' => '2026-01-01',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2027-01-01',
            'suma_asegurada' => 100000,
            'prima_neta' => 1000,
            'derecho_poliza' => 50,
            'iva' => 168,
            'prima_total' => 1218,
            'forma_pago' => 'mensual',
            'fecha_primer_pago' => '2026-01-01',
            'siguiente_pago' => '2026-02-01',
        ]);
        $poliza->setRelation('cliente', $cliente);
        $poliza->setRelation('aseguradora', $aseguradora);
        $poliza->setRelation('endosos', collect());

        $finanzas = Mockery::mock(PolizaFinanzasService::class);
        $finanzas->shouldReceive('calcular')->andReturn([
            'tasa_iva' => 16,
            'iva_exento' => false,
        ]);
        $finanzas->shouldReceive('plan')->andReturn([
            'numero_pagos' => 12,
            'pago_periodico' => 101.50,
        ]);

        $coberturas = Mockery::mock(PolizaCoberturasService::class);
        $coberturas->shouldReceive('idsAsignados')->andReturn([]);
        $bitacora = Mockery::mock(PolizaBitacoraService::class);
        $bitacora->shouldReceive('historial')->andReturn([]);

        $servicio = new PolizaPdfService(
            $finanzas,
            $coberturas,
            $bitacora,
            app(AseguradoraLogoService::class)
        );
        $datos = $servicio->datos($poliza);
        $pdf = $servicio->generar($poliza);

        $this->assertStringStartsWith('data:image/png;base64,', $datos['logo']);
        $this->assertStringStartsWith('%PDF', $pdf);
    }
}
