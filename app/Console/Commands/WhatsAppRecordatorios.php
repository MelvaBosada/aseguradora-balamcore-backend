<?php

namespace App\Console\Commands;

use App\Jobs\EnviarWhatsAppMensaje;
use App\Models\Poliza;
use App\Models\WhatsAppMensaje;
use App\Services\PagoEnLineaLinkService;
use App\Services\PolizaPdfService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WhatsAppRecordatorios extends Command
{
    protected $signature = 'whatsapp:recordatorios {--preview : Muestra los mensajes elegibles sin enviarlos}';

    protected $description = 'Programa recordatorios de vencimiento de pólizas y recibos por WhatsApp';

    public function handle(PagoEnLineaLinkService $links, PolizaPdfService $pdfs): int
    {
        $vistaPrevia = (bool) $this->option('preview');
        $hoy = Carbon::now('America/Merida')->startOfDay();
        $fechas = [$hoy->toDateString(), $hoy->copy()->addDays(7)->toDateString()];
        $programados = 0;
        $indice = 0;

        Poliza::with(['cliente', 'aseguradora'])
            ->where('estatus', 'activa')
            ->whereIn('fecha_fin', $fechas)
            ->whereHas('cliente', function ($query) {
                $query->where('whatsapp_opt_in', true)
                    ->whereNotNull('whatsapp_telefono')
                    ->where('whatsapp_telefono', '<>', '');
            })
            ->orderBy('id')
            ->get()
            ->each(function (Poliza $poliza) use ($hoy, $links, $pdfs, &$programados, &$indice) {
                $cliente = $poliza->cliente;
                if (! $cliente || (int) $cliente->id_aseguradora !== (int) $poliza->id_aseguradora) {
                    return;
                }

                $dias = Carbon::parse($poliza->fecha_fin)->toDateString() === $hoy->toDateString() ? 0 : 7;
                $tipo = $dias === 0 ? 'poliza_vencimiento_hoy' : 'poliza_vencimiento_7_dias';
                $nombre = trim($cliente->nombre.' '.$cliente->apellidos);
                $aseguradora = $poliza->aseguradora?->nombre ?: 'su aseguradora';
                $fecha = Carbon::parse($poliza->fecha_fin)->format('d/m/Y');
                $link = $links->generar();
                $mensaje = "Hola {$nombre}, {$aseguradora} te recuerda que tu póliza {$poliza->numero_poliza} vence el {$fecha}."
                    ."\nConsulta el pago en línea: {$link}"
                    ."\nEn la página, ingresa el número de póliza para consultar tus recibos.";
                $archivo = $pdfs->nombreArchivo($poliza);

                if ($vistaPrevia) {
                    $this->mostrarVistaPrevia((string) $cliente->whatsapp_telefono, $mensaje, $archivo);
                    $programados++;

                    return;
                }

                $registrado = $this->programar(
                    (int) $poliza->id_aseguradora,
                    (int) $cliente->id,
                    (int) $poliza->id,
                    $tipo,
                    (string) $cliente->whatsapp_telefono,
                    $mensaje,
                    $archivo,
                    "recordatorio:poliza:{$poliza->id}:{$tipo}:{$poliza->fecha_fin}"
                );

                if ($registrado) {
                    EnviarWhatsAppMensaje::dispatch($registrado->id)->delay(now()->addSeconds(4 * $indice));
                    $programados++;
                    $indice++;
                }
            });

        DB::table('polizas_recibos as r')
            ->join('polizas as p', 'p.id', '=', 'r.id_poliza')
            ->join('clientes as c', 'c.id', '=', 'p.id_cliente')
            ->join('aseguradoras as a', 'a.id', '=', 'p.id_aseguradora')
            ->where('r.estatus', 'pendiente')
            ->whereIn('r.fecha_vencimiento', $fechas)
            ->whereColumn('r.id_aseguradora', 'p.id_aseguradora')
            ->whereColumn('c.id_aseguradora', 'p.id_aseguradora')
            ->where('c.whatsapp_opt_in', true)
            ->whereNotNull('c.whatsapp_telefono')
            ->where('c.whatsapp_telefono', '<>', '')
            ->orderBy('r.id')
            ->select([
                'r.id as recibo_id',
                'r.id_aseguradora as tenant_id',
                'r.id_poliza as poliza_id',
                'r.numero_recibo',
                'r.fecha_vencimiento',
                'r.total',
                'p.numero_poliza',
                'c.id as cliente_id',
                'c.nombre as cliente_nombre',
                'c.apellidos as cliente_apellidos',
                'c.whatsapp_telefono',
                'a.nombre as aseguradora',
            ])
            ->get()
            ->each(function ($recibo) use ($hoy, $links, $pdfs, &$programados, &$indice) {
                $dias = Carbon::parse($recibo->fecha_vencimiento)->toDateString() === $hoy->toDateString() ? 0 : 7;
                $tipo = $dias === 0 ? 'recibo_vencimiento_hoy' : 'recibo_vencimiento_7_dias';
                $nombre = trim($recibo->cliente_nombre.' '.$recibo->cliente_apellidos);
                $fecha = Carbon::parse($recibo->fecha_vencimiento)->format('d/m/Y');
                $mensaje = "Hola {$nombre}, {$recibo->aseguradora} te recuerda que el recibo {$recibo->numero_recibo} de tu póliza {$recibo->numero_poliza} vence el {$fecha}."
                    ."\nMonto: $".number_format((float) $recibo->total, 2).' MXN.'
                    ."\nPaga en línea: ".$links->generar()
                    ."\nEn la página, ingresa el número de póliza para consultar y pagar el recibo.";

                $poliza = Poliza::where('id', $recibo->poliza_id)
                    ->where('id_cliente', $recibo->cliente_id)
                    ->where('id_aseguradora', $recibo->tenant_id)
                    ->first();
                if (! $poliza) {
                    return;
                }

                $archivo = $pdfs->nombreArchivo($poliza);

                if ($vistaPrevia) {
                    $this->mostrarVistaPrevia((string) $recibo->whatsapp_telefono, $mensaje, $archivo);
                    $programados++;

                    return;
                }

                $registrado = $this->programar(
                    (int) $recibo->tenant_id,
                    (int) $recibo->cliente_id,
                    (int) $recibo->poliza_id,
                    $tipo,
                    (string) $recibo->whatsapp_telefono,
                    $mensaje,
                    $archivo,
                    "recordatorio:recibo:{$recibo->recibo_id}:{$tipo}:{$recibo->fecha_vencimiento}"
                );

                if ($registrado) {
                    EnviarWhatsAppMensaje::dispatch($registrado->id)->delay(now()->addSeconds(4 * $indice));
                    $programados++;
                    $indice++;
                }
            });

        if ($vistaPrevia) {
            $this->info("Vista previa: {$programados} mensajes elegibles. No se envió ni registró ningún mensaje.");
        } else {
            $this->info("Recordatorios de WhatsApp programados: {$programados}");
        }

        return self::SUCCESS;
    }

    private function mostrarVistaPrevia(string $telefono, string $mensaje, string $archivo): void
    {
        $this->line("Destinatario: {$telefono}");
        $this->line("Adjunto: {$archivo}");
        $this->line("Texto:\n{$mensaje}");
        $this->newLine();
    }

    private function programar(
        int $tenantId,
        int $clienteId,
        int $polizaId,
        string $tipo,
        string $telefono,
        string $mensaje,
        string $archivo,
        string $clave
    ): ?WhatsAppMensaje {
        $registro = WhatsAppMensaje::firstOrCreate(
            ['clave_unica' => $clave],
            [
                'tenant_id' => $tenantId,
                'cliente_id' => $clienteId,
                'poliza_id' => $polizaId,
                'tipo' => $tipo,
                'telefono' => $telefono,
                'mensaje' => $mensaje,
                'archivo' => $archivo,
                'estado' => 'pendiente',
            ]
        );

        return $registro->wasRecentlyCreated ? $registro : null;
    }
}
