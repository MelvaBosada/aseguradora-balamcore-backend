<?php

namespace App\Jobs;

use App\Models\Evaluacion;
use App\Models\Indemnizaciones;
use App\Models\Poliza;
use App\Models\WhatsAppMensaje;
use App\Services\EvaluacionPdfService;
use App\Services\IndemnizacionPdfService;
use App\Services\PolizaPdfService;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class EnviarWhatsAppMensaje implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 1;

    public $timeout = 80;

    public function __construct(public int $mensajeId) {}

    public function handle(WhatsAppService $whatsapp, PolizaPdfService $pdfs): void
    {
        $registro = WhatsAppMensaje::with('cliente')->find($this->mensajeId);
        if (! $registro || $registro->estado !== 'pendiente') {
            return;
        }

        $cliente = $registro->cliente;
        if (
            ! $cliente
            || (int) $cliente->id_aseguradora !== (int) $registro->tenant_id
            || ! $cliente->whatsapp_opt_in
            || ! $cliente->whatsapp_telefono
        ) {
            $registro->update([
                'estado' => 'fallido',
                'error' => 'El cliente no tiene opt-in, teléfono o tenant válido.',
            ]);

            return;
        }

        try {
            $adjuntos = (int) ($registro->poliza_id !== null)
                + (int) ($registro->evaluacion_id !== null)
                + (int) ($registro->indemnizacion_id !== null);
            if ($adjuntos > 1) {
                throw new \RuntimeException('El mensaje tiene más de un documento asociado.');
            }

            $contenidoPdf = null;
            $nombreArchivo = null;

            if ($registro->evaluacion_id) {
                $evaluacion = Evaluacion::with(['siniestro.reporte.poliza.cliente', 'siniestro.aseguradora', 'empleado', 'cobertura'])
                    ->whereKey($registro->evaluacion_id)
                    ->whereHas('siniestro', function ($query) use ($cliente, $registro) {
                        $query->where('id_aseguradora', $registro->tenant_id)
                            ->whereHas('reporte.poliza', function ($polizas) use ($cliente, $registro) {
                                $polizas->where('id_cliente', $cliente->id)
                                    ->where('id_aseguradora', $registro->tenant_id);
                            });
                    })
                    ->first();

                if (! $evaluacion) {
                    throw new \RuntimeException('La evaluación no pertenece al tenant del cliente.');
                }

                $servicioPdf = app(EvaluacionPdfService::class);
                $contenidoPdf = $servicioPdf->generar($evaluacion);
                $nombreArchivo = $servicioPdf->nombreArchivo($evaluacion);
            } elseif ($registro->indemnizacion_id) {
                $indemnizacion = Indemnizaciones::with([
                    'siniestro.reporte.poliza.cliente',
                    'siniestro.aseguradora',
                    'evaluacion.empleado',
                    'evaluacion.cobertura',
                ])
                    ->whereKey($registro->indemnizacion_id)
                    ->whereHas('siniestro', function ($query) use ($cliente, $registro) {
                        $query->where('id_aseguradora', $registro->tenant_id)
                            ->whereHas('reporte.poliza', function ($polizas) use ($cliente, $registro) {
                                $polizas->where('id_cliente', $cliente->id)
                                    ->where('id_aseguradora', $registro->tenant_id);
                            });
                    })
                    ->first();

                if (! $indemnizacion) {
                    throw new \RuntimeException('La indemnización no pertenece al tenant del cliente.');
                }

                $servicioPdf = app(IndemnizacionPdfService::class);
                $contenidoPdf = $servicioPdf->generar($indemnizacion);
                $nombreArchivo = $servicioPdf->nombreArchivo($indemnizacion);
            } elseif ($registro->poliza_id) {
                $poliza = Poliza::where('id', $registro->poliza_id)
                    ->where('id_cliente', $cliente->id)
                    ->where('id_aseguradora', $registro->tenant_id)
                    ->first();

                if (! $poliza) {
                    throw new \RuntimeException('La póliza no pertenece al tenant del cliente.');
                }

                $contenidoPdf = $pdfs->generar($poliza);
                $nombreArchivo = $pdfs->nombreArchivo($poliza);
            }

            if ($contenidoPdf !== null) {
                $rutaPdf = tempnam(sys_get_temp_dir(), 'balamcore-documento-');
                if ($rutaPdf === false || file_put_contents($rutaPdf, $contenidoPdf) === false) {
                    throw new \RuntimeException('No se pudo crear el PDF temporal del documento.');
                }

                $resultado = $whatsapp->enviarArchivo(
                    $cliente->whatsapp_telefono,
                    $rutaPdf,
                    $nombreArchivo,
                    $registro->mensaje
                );
            } else {
                $resultado = $whatsapp->enviarTexto($cliente->whatsapp_telefono, $registro->mensaje);
            }

            $registro->update([
                'estado' => $resultado['success'] ? 'enviado' : 'fallido',
                'respuesta_api' => $resultado['response'],
                'error' => $resultado['error'],
            ]);
        } catch (Throwable $e) {
            Log::error('Falló el envío de WhatsApp en cola.', [
                'whatsapp_mensaje_id' => $registro->id,
                'error' => $e->getMessage(),
            ]);
            $registro->update([
                'estado' => 'fallido',
                'error' => $e->getMessage(),
            ]);
        } finally {
            if (isset($rutaPdf) && is_file($rutaPdf)) {
                @unlink($rutaPdf);
            }
        }
    }
}
