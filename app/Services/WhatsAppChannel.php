<?php

namespace App\Services;

use App\Jobs\EnviarWhatsAppMensaje;
use App\Models\Cliente;
use App\Models\Evaluacion;
use App\Models\Indemnizaciones;
use App\Models\Poliza;
use App\Models\WhatsAppMensaje;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class WhatsAppChannel
{
    public function enviarCorreo(
        Cliente $cliente,
        string $clase,
        string $asunto,
        string $mensaje,
        ?Poliza $poliza = null,
        string $tipo = 'correo',
        ?Evaluacion $evaluacion = null,
        ?Indemnizaciones $indemnizacion = null,
        ?string $claveUnica = null
    ): void {
        if ($this->excluida($clase) || $this->contieneDatosSensibles($asunto."\n".$mensaje)) {
            Log::info('Se omitió el espejo de un correo por seguridad.', ['clase' => $clase]);

            return;
        }

        $this->enviarPlantilla(
            $cliente,
            $tipo,
            trim($asunto."\n\n".$mensaje),
            $poliza,
            $claveUnica,
            $evaluacion,
            $indemnizacion
        );
    }

    public function enviarPlantilla(
        Cliente $cliente,
        string $tipo,
        string $mensaje,
        ?Poliza $poliza = null,
        ?string $claveUnica = null,
        ?Evaluacion $evaluacion = null,
        ?Indemnizaciones $indemnizacion = null
    ): void {
        try {
            if (! $cliente->whatsapp_opt_in || ! $cliente->whatsapp_telefono) {
                return;
            }

            $tenantId = (int) $cliente->id_aseguradora;
            $numeroDocumentos = (int) ($poliza !== null) + (int) ($evaluacion !== null) + (int) ($indemnizacion !== null);
            if ($numeroDocumentos > 1) {
                Log::warning('Se omitió WhatsApp porque solo se permite un documento adjunto por mensaje.', [
                    'cliente_id' => $cliente->id,
                    'tipo' => $tipo,
                ]);

                return;
            }

            if ($poliza && (
                (int) $poliza->id_cliente !== (int) $cliente->id
                || (int) $poliza->id_aseguradora !== $tenantId
            )) {
                Log::warning('Se omitió WhatsApp porque la póliza no pertenece al tenant del cliente.', [
                    'cliente_id' => $cliente->id,
                    'poliza_id' => $poliza->id,
                    'tenant_id' => $tenantId,
                ]);

                return;
            }

            if ($evaluacion && ! $this->evaluacionPerteneceCliente($evaluacion, $cliente)) {
                Log::warning('Se omitió WhatsApp porque la evaluación no pertenece al tenant del cliente.', [
                    'cliente_id' => $cliente->id,
                    'evaluacion_id' => $evaluacion->id,
                    'tenant_id' => $tenantId,
                ]);

                return;
            }

            if ($indemnizacion && ! $this->indemnizacionPerteneceCliente($indemnizacion, $cliente)) {
                Log::warning('Se omitió WhatsApp porque la indemnización no pertenece al tenant del cliente.', [
                    'cliente_id' => $cliente->id,
                    'indemnizacion_id' => $indemnizacion->id,
                    'tenant_id' => $tenantId,
                ]);

                return;
            }

            $archivo = match (true) {
                $poliza !== null => app(PolizaPdfService::class)->nombreArchivo($poliza),
                $evaluacion !== null => app(EvaluacionPdfService::class)->nombreArchivo($evaluacion),
                $indemnizacion !== null => app(IndemnizacionPdfService::class)->nombreArchivo($indemnizacion),
                default => null,
            };

            $registro = WhatsAppMensaje::firstOrCreate(
                ['clave_unica' => $claveUnica ?? 'whatsapp:'.Str::uuid()],
                [
                    'tenant_id' => $tenantId,
                    'cliente_id' => $cliente->id,
                    'poliza_id' => $poliza?->id,
                    'evaluacion_id' => $evaluacion?->id,
                    'indemnizacion_id' => $indemnizacion?->id,
                    'tipo' => $tipo,
                    'telefono' => $cliente->whatsapp_telefono,
                    'mensaje' => trim($mensaje),
                    'archivo' => $archivo,
                    'estado' => 'pendiente',
                ]
            );

            if ($registro->wasRecentlyCreated) {
                EnviarWhatsAppMensaje::dispatch($registro->id);
            }
        } catch (Throwable $e) {
            Log::error('No se pudo programar el mensaje de WhatsApp.', [
                'cliente_id' => $cliente->id,
                'tipo' => $tipo,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function evaluacionPerteneceCliente(Evaluacion $evaluacion, Cliente $cliente): bool
    {
        return Evaluacion::query()
            ->whereKey($evaluacion->id)
            ->whereHas('siniestro', function ($query) use ($cliente) {
                $query->where('id_aseguradora', $cliente->id_aseguradora)
                    ->whereHas('reporte.poliza', function ($polizas) use ($cliente) {
                        $polizas->where('id_cliente', $cliente->id)
                            ->where('id_aseguradora', $cliente->id_aseguradora);
                    });
            })
            ->exists();
    }

    private function indemnizacionPerteneceCliente(Indemnizaciones $indemnizacion, Cliente $cliente): bool
    {
        return Indemnizaciones::query()
            ->whereKey($indemnizacion->id)
            ->whereHas('siniestro', function ($query) use ($cliente) {
                $query->where('id_aseguradora', $cliente->id_aseguradora)
                    ->whereHas('reporte.poliza', function ($polizas) use ($cliente) {
                        $polizas->where('id_cliente', $cliente->id)
                            ->where('id_aseguradora', $cliente->id_aseguradora);
                    });
            })
            ->exists();
    }

    private function excluida(string $clase): bool
    {
        foreach (config('whatsapp.excluded_classes', []) as $excluida) {
            if ($clase === $excluida || (class_exists($clase) && is_subclass_of($clase, $excluida))) {
                return true;
            }
        }

        return false;
    }

    private function contieneDatosSensibles(string $contenido): bool
    {
        return preg_match('/\b(tokens?|c[oó]digos?|contrase(?:ñ|n)as?|passwords?|restablec(?:er|imiento)|reset(?:-password)?|verificaci[oó]n(?:es)?)\b|\/reset-password\b/i', $contenido) === 1;
    }
}
