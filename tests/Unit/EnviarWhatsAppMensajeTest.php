<?php

namespace Tests\Unit;

use App\Jobs\EnviarWhatsAppMensaje;
use App\Models\WhatsAppMensaje;
use App\Services\EvaluacionPdfService;
use App\Services\IndemnizacionPdfService;
use App\Services\PolizaPdfService;
use App\Services\WhatsAppService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class EnviarWhatsAppMensajeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('clientes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_aseguradora');
            $table->boolean('whatsapp_opt_in');
            $table->string('whatsapp_telefono');
        });
        Schema::create('whatsapp_mensajes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('cliente_id');
            $table->unsignedBigInteger('poliza_id')->nullable();
            $table->unsignedBigInteger('evaluacion_id')->nullable();
            $table->unsignedBigInteger('indemnizacion_id')->nullable();
            $table->string('tipo');
            $table->string('telefono');
            $table->text('mensaje');
            $table->string('archivo')->nullable();
            $table->string('estado');
            $table->json('respuesta_api')->nullable();
            $table->text('error')->nullable();
            $table->string('clave_unica')->unique();
            $table->timestamps();
        });
        Schema::create('siniestros', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_aseguradora');
            $table->unsignedBigInteger('id_reporte');
        });
        Schema::create('reportes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_poliza');
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('polizas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_cliente');
            $table->unsignedBigInteger('id_aseguradora');
        });
        Schema::create('evaluaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_siniestro');
            $table->unsignedBigInteger('id_empleado')->nullable();
            $table->unsignedBigInteger('id_cobertura')->nullable();
        });
        Schema::create('indemnizaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_siniestro');
            $table->unsignedBigInteger('id_evaluaciones');
        });
        Schema::create('aseguradoras', function (Blueprint $table) {
            $table->id();
        });
    }

    protected function tearDown(): void
    {
        foreach (['whatsapp_mensajes', 'indemnizaciones', 'evaluaciones', 'polizas', 'reportes', 'siniestros', 'clientes', 'aseguradoras'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_it_generates_and_attaches_the_evaluation_pdf_without_calling_green_api(): void
    {
        DB::table('clientes')->insert([
            'id' => 51,
            'id_aseguradora' => 7,
            'whatsapp_opt_in' => true,
            'whatsapp_telefono' => '9994207396',
        ]);
        DB::table('aseguradoras')->insert(['id' => 7]);
        DB::table('polizas')->insert(['id' => 82, 'id_cliente' => 51, 'id_aseguradora' => 7]);
        DB::table('reportes')->insert(['id' => 21, 'id_poliza' => 82]);
        DB::table('siniestros')->insert(['id' => 17, 'id_aseguradora' => 7, 'id_reporte' => 21]);
        DB::table('evaluaciones')->insert([
            'id' => 91,
            'id_siniestro' => 17,
            'id_empleado' => null,
            'id_cobertura' => null,
        ]);
        $mensaje = WhatsAppMensaje::create([
            'tenant_id' => 7,
            'cliente_id' => 51,
            'evaluacion_id' => 91,
            'tipo' => 'siniestro_aprobado',
            'telefono' => '9994207396',
            'mensaje' => 'Su evaluación fue aprobada.',
            'archivo' => 'Evaluacion-EV-000091.pdf',
            'estado' => 'pendiente',
            'clave_unica' => 'siniestro:17:aprobado:evaluacion:91',
        ]);

        $pdfs = Mockery::mock(EvaluacionPdfService::class);
        $pdfs->shouldReceive('generar')->once()->andReturn('%PDF documento de evaluación');
        $pdfs->shouldReceive('nombreArchivo')->once()->andReturn('Evaluacion-EV-000091.pdf');
        $this->app->instance(EvaluacionPdfService::class, $pdfs);

        $rutaAdjunto = null;
        $whatsapp = Mockery::mock(WhatsAppService::class);
        $whatsapp->shouldReceive('enviarArchivo')->once()->withArgs(function ($telefono, $ruta, $nombre, $caption) use (&$rutaAdjunto) {
            $rutaAdjunto = $ruta;

            return $telefono === '9994207396'
                && $nombre === 'Evaluacion-EV-000091.pdf'
                && $caption === 'Su evaluación fue aprobada.'
                && file_get_contents($ruta) === '%PDF documento de evaluación';
        })->andReturn(['success' => true, 'response' => ['idMessage' => 'fake'], 'error' => null]);

        app(EnviarWhatsAppMensaje::class, ['mensajeId' => $mensaje->id])
            ->handle($whatsapp, Mockery::mock(PolizaPdfService::class));

        $this->assertSame('enviado', $mensaje->fresh()->estado);
        $this->assertFileDoesNotExist($rutaAdjunto);
    }

    public function test_it_generates_and_attaches_the_indemnity_pdf_without_calling_green_api(): void
    {
        DB::table('clientes')->insert([
            'id' => 51,
            'id_aseguradora' => 7,
            'whatsapp_opt_in' => true,
            'whatsapp_telefono' => '9994207396',
        ]);
        DB::table('aseguradoras')->insert(['id' => 7]);
        DB::table('polizas')->insert(['id' => 82, 'id_cliente' => 51, 'id_aseguradora' => 7]);
        DB::table('reportes')->insert(['id' => 21, 'id_poliza' => 82]);
        DB::table('siniestros')->insert(['id' => 17, 'id_aseguradora' => 7, 'id_reporte' => 21]);
        DB::table('evaluaciones')->insert([
            'id' => 91,
            'id_siniestro' => 17,
            'id_empleado' => null,
            'id_cobertura' => null,
        ]);
        DB::table('indemnizaciones')->insert([
            'id' => 92,
            'id_siniestro' => 17,
            'id_evaluaciones' => 91,
        ]);
        $mensaje = WhatsAppMensaje::create([
            'tenant_id' => 7,
            'cliente_id' => 51,
            'indemnizacion_id' => 92,
            'tipo' => 'indemnizacion_pagada',
            'telefono' => '9994207396',
            'mensaje' => 'Se realizó el pago. Adjuntamos el documento.',
            'archivo' => 'Indemnizacion-000092.pdf',
            'estado' => 'pendiente',
            'clave_unica' => 'siniestro:17:pagada:indemnizacion:92',
        ]);

        $pdfs = Mockery::mock(IndemnizacionPdfService::class);
        $pdfs->shouldReceive('generar')->once()->andReturn('%PDF documento de indemnización');
        $pdfs->shouldReceive('nombreArchivo')->once()->andReturn('Indemnizacion-000092.pdf');
        $this->app->instance(IndemnizacionPdfService::class, $pdfs);

        $rutaAdjunto = null;
        $whatsapp = Mockery::mock(WhatsAppService::class);
        $whatsapp->shouldReceive('enviarArchivo')->once()->withArgs(function ($telefono, $ruta, $nombre, $caption) use (&$rutaAdjunto) {
            $rutaAdjunto = $ruta;

            return $telefono === '9994207396'
                && $nombre === 'Indemnizacion-000092.pdf'
                && $caption === 'Se realizó el pago. Adjuntamos el documento.'
                && file_get_contents($ruta) === '%PDF documento de indemnización';
        })->andReturn(['success' => true, 'response' => ['idMessage' => 'fake'], 'error' => null]);

        app(EnviarWhatsAppMensaje::class, ['mensajeId' => $mensaje->id])
            ->handle($whatsapp, Mockery::mock(PolizaPdfService::class));

        $this->assertSame('enviado', $mensaje->fresh()->estado);
        $this->assertFileDoesNotExist($rutaAdjunto);
    }
}
