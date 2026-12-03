<?php

namespace Tests\Unit;

use App\Jobs\EnviarWhatsAppMensaje;
use App\Models\Cliente;
use App\Models\Evaluacion;
use App\Models\Indemnizaciones;
use App\Models\Poliza;
use App\Services\EvaluacionPdfService;
use App\Services\IndemnizacionPdfService;
use App\Services\PolizaPdfService;
use App\Services\WhatsAppChannel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class WhatsAppChannelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('whatsapp_mensajes');
        Schema::create('whatsapp_mensajes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('cliente_id');
            $table->unsignedBigInteger('poliza_id')->nullable();
            $table->unsignedBigInteger('evaluacion_id')->nullable();
            $table->unsignedBigInteger('indemnizacion_id')->nullable();
            $table->string('tipo', 80);
            $table->string('telefono', 30);
            $table->text('mensaje');
            $table->string('archivo')->nullable();
            $table->string('estado', 12)->default('pendiente');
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
        });
        Schema::create('indemnizaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_siniestro');
            $table->unsignedBigInteger('id_evaluaciones');
        });

        Bus::fake();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('whatsapp_mensajes');
        Schema::dropIfExists('indemnizaciones');
        Schema::dropIfExists('evaluaciones');
        Schema::dropIfExists('polizas');
        Schema::dropIfExists('reportes');
        Schema::dropIfExists('siniestros');

        parent::tearDown();
    }

    public function test_it_records_and_queues_a_policy_issuance_template_with_its_pdf(): void
    {
        $cliente = (new Cliente)->forceFill([
            'id' => 51,
            'id_aseguradora' => 7,
            'whatsapp_opt_in' => true,
            'whatsapp_telefono' => '9994207396',
        ]);
        $poliza = (new Poliza)->forceFill([
            'id' => 82,
            'id_cliente' => 51,
            'id_aseguradora' => 7,
            'numero_poliza' => 'A-TEST-82',
        ]);

        $pdfs = Mockery::mock(PolizaPdfService::class);
        $pdfs->shouldReceive('nombreArchivo')->once()->with($poliza)->andReturn('Poliza-A-TEST-82.pdf');
        $this->app->instance(PolizaPdfService::class, $pdfs);

        app(WhatsAppChannel::class)->enviarPlantilla(
            $cliente,
            'poliza_emitida',
            'Tu póliza fue emitida. Adjuntamos el documento.',
            $poliza,
            'poliza:82:emitida'
        );

        $this->assertDatabaseHas('whatsapp_mensajes', [
            'tenant_id' => 7,
            'cliente_id' => 51,
            'poliza_id' => 82,
            'tipo' => 'poliza_emitida',
            'telefono' => '9994207396',
            'mensaje' => 'Tu póliza fue emitida. Adjuntamos el documento.',
            'archivo' => 'Poliza-A-TEST-82.pdf',
            'clave_unica' => 'poliza:82:emitida',
        ]);
        Bus::assertDispatched(EnviarWhatsAppMensaje::class);
    }

    public function test_it_does_not_queue_a_template_without_whatsapp_opt_in(): void
    {
        $cliente = (new Cliente)->forceFill([
            'id' => 51,
            'id_aseguradora' => 7,
            'whatsapp_opt_in' => false,
            'whatsapp_telefono' => '9994207396',
        ]);

        app(WhatsAppChannel::class)->enviarPlantilla($cliente, 'poliza_emitida', 'Tu póliza fue emitida.');

        $this->assertDatabaseCount('whatsapp_mensajes', 0);
        Bus::assertNotDispatched(EnviarWhatsAppMensaje::class);
    }

    public function test_it_queues_an_evaluation_document_for_its_client_and_tenant(): void
    {
        \DB::table('siniestros')->insert(['id' => 17, 'id_aseguradora' => 7, 'id_reporte' => 21]);
        \DB::table('reportes')->insert(['id' => 21, 'id_poliza' => 82]);
        \DB::table('polizas')->insert(['id' => 82, 'id_cliente' => 51, 'id_aseguradora' => 7]);
        \DB::table('evaluaciones')->insert(['id' => 91, 'id_siniestro' => 17]);

        $cliente = (new Cliente)->forceFill([
            'id' => 51,
            'id_aseguradora' => 7,
            'whatsapp_opt_in' => true,
            'whatsapp_telefono' => '9994207396',
        ]);
        $evaluacion = (new Evaluacion)->forceFill(['id' => 91, 'id_siniestro' => 17]);

        $pdfs = Mockery::mock(EvaluacionPdfService::class);
        $pdfs->shouldReceive('nombreArchivo')->once()->with($evaluacion)->andReturn('Evaluacion-EV-000091.pdf');
        $this->app->instance(EvaluacionPdfService::class, $pdfs);

        app(WhatsAppChannel::class)->enviarPlantilla(
            $cliente,
            'siniestro_aprobado',
            'Su evaluación fue aprobada. Adjuntamos el documento.',
            null,
            'siniestro:17:aprobado:evaluacion:91',
            $evaluacion
        );

        $this->assertDatabaseHas('whatsapp_mensajes', [
            'tenant_id' => 7,
            'cliente_id' => 51,
            'evaluacion_id' => 91,
            'indemnizacion_id' => null,
            'tipo' => 'siniestro_aprobado',
            'archivo' => 'Evaluacion-EV-000091.pdf',
            'clave_unica' => 'siniestro:17:aprobado:evaluacion:91',
        ]);
        Bus::assertDispatched(EnviarWhatsAppMensaje::class);
    }

    public function test_it_queues_an_indemnity_document_for_its_client_and_tenant(): void
    {
        \DB::table('siniestros')->insert(['id' => 17, 'id_aseguradora' => 7, 'id_reporte' => 21]);
        \DB::table('reportes')->insert(['id' => 21, 'id_poliza' => 82]);
        \DB::table('polizas')->insert(['id' => 82, 'id_cliente' => 51, 'id_aseguradora' => 7]);
        \DB::table('indemnizaciones')->insert(['id' => 92, 'id_siniestro' => 17, 'id_evaluaciones' => 91]);

        $cliente = (new Cliente)->forceFill([
            'id' => 51,
            'id_aseguradora' => 7,
            'whatsapp_opt_in' => true,
            'whatsapp_telefono' => '9994207396',
        ]);
        $indemnizacion = (new Indemnizaciones)->forceFill([
            'id' => 92,
            'id_siniestro' => 17,
            'id_evaluaciones' => 91,
        ]);

        $pdfs = Mockery::mock(IndemnizacionPdfService::class);
        $pdfs->shouldReceive('nombreArchivo')->once()->with($indemnizacion)->andReturn('Indemnizacion-000092.pdf');
        $this->app->instance(IndemnizacionPdfService::class, $pdfs);

        app(WhatsAppChannel::class)->enviarPlantilla(
            $cliente,
            'indemnizacion_pagada',
            'Se realizó el pago. Adjuntamos el documento.',
            null,
            'siniestro:17:pagada:indemnizacion:92',
            null,
            $indemnizacion
        );

        $this->assertDatabaseHas('whatsapp_mensajes', [
            'tenant_id' => 7,
            'cliente_id' => 51,
            'evaluacion_id' => null,
            'indemnizacion_id' => 92,
            'tipo' => 'indemnizacion_pagada',
            'archivo' => 'Indemnizacion-000092.pdf',
            'clave_unica' => 'siniestro:17:pagada:indemnizacion:92',
        ]);
        Bus::assertDispatched(EnviarWhatsAppMensaje::class);
    }
}
