<?php

namespace App\Services;

use App\Models\Poliza;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Recibos de cobro de una póliza, como los manejan las aseguradoras:
 *
 *  - Forma de pago contado/anual = 1 recibo; semestral = 2; trimestral = 4; mensual = 12.
 *  - El primer recibo vence al inicio de la vigencia y lleva el derecho de póliza; los demás vencen al inicio de su periodo.
 *  - La prima neta se reparte en partes iguales; la última absorbe el redondeo, para que la suma sea EXACTAMENTE la prima total de la póliza.
 *  - El IVA de cada recibo usa la tasa con la que se emitió la póliza (no la configuración de hoy).
 *  - Un endoso que AUMENTA la prima (tipo A) genera un recibo propio por el ajuste a prorrata.
 *    Uno que la disminuye (B) no genera recibo: es una devolución o nota de crédito (no cubierta aquí).
 *
 * No incluye recargo por pago fraccionado (tu modelo de póliza no lo tiene).
 */
class PolizaRecibosService
{
    public function __construct(private PolizaFinanzasService $finanzas)
    {
    }

    /** Idempotente: si la póliza ya tiene recibos de póliza, no hace nada. Devuelve cuántos creó. */
    public function generarParaPoliza(Poliza $p): int
    {
        $existe = DB::table('polizas_recibos')->where('id_poliza', $p->id)->where('tipo', 'poliza')->exists();
        if ($existe) {
            return 0;
        }

        $n      = $this->finanzas->numeroPagos((string) $p->forma_pago, $p->fecha_inicio, $p->fecha_fin);
        $meses  = PolizaFinanzasService::MESES_POR_FORMA_PAGO[$p->forma_pago] ?? null;
        $inicio = Carbon::parse($p->fecha_inicio)->startOfDay();
        $fin    = Carbon::parse($p->fecha_fin)->startOfDay();

        $neta    = (float) $p->prima_neta;
        $derecho = (float) $p->derecho_poliza;
        $tasa    = $this->tasaAplicada($p);
        $netaRec = round($neta / $n, 2);

        $acumNeta = 0.0;
        $acumIva  = 0.0;
        $filas    = [];

        for ($i = 0; $i < $n; $i++) {
            $ultimo = $i === $n - 1;
            $desde  = $meses ? $inicio->copy()->addMonthsNoOverflow($i * $meses) : $inicio->copy();
            $hasta  = $ultimo ? $fin->copy() : $inicio->copy()->addMonthsNoOverflow(($i + 1) * $meses)->subDay();

            $netaI    = $ultimo ? round($neta - $acumNeta, 2) : $netaRec;
            $derechoI = $i === 0 ? $derecho : 0.0;
            $ivaI     = $ultimo ? round((float) $p->iva - $acumIva, 2) : round(($netaI + $derechoI) * $tasa, 2);
            $acumNeta += $netaI;
            $acumIva  += $ivaI;

            $filas[] = [
                'id_aseguradora'    => $p->id_aseguradora,
                'id_poliza'         => $p->id,
                'id_endoso'         => null,
                'numero_recibo'     => sprintf('%s-R%02d', $p->numero_poliza, $i + 1),
                'tipo'              => 'poliza',
                'consecutivo'       => $i + 1,
                'periodo_desde'     => $desde->toDateString(),
                'periodo_hasta'     => $hasta->toDateString(),
                'fecha_vencimiento' => $desde->toDateString(),
                'prima_neta'        => $netaI,
                'derecho_poliza'    => $derechoI,
                'iva'               => $ivaI,
                'total'             => round($netaI + $derechoI + $ivaI, 2),
                'estatus'           => 'pendiente',
                'created_at'        => now(),
                'updated_at'        => now(),
            ];
        }

        DB::table('polizas_recibos')->insert($filas);

        return count($filas);
    }

    /**
     * Recibo del endoso que aumenta la prima. $ajuste es el ajuste a prorrata YA con IVA
     * (el que calcula PolizaFinanzasService::ajusteEndoso a partir de la prima total).
     */
    public function generarParaEndoso(Poliza $p, int $idEndoso, string $numeroEndoso, float $ajuste, string $fechaEfecto): bool
    {
        if ($ajuste <= 0.004) {
            return false;
        }

        $tasa  = $this->tasaAplicada($p);
        $neta  = round($ajuste / (1 + $tasa), 2);
        $iva   = round($ajuste - $neta, 2);
        $efecto = Carbon::parse($fechaEfecto)->startOfDay();

        DB::table('polizas_recibos')->insert([
            'id_aseguradora'    => $p->id_aseguradora,
            'id_poliza'         => $p->id,
            'id_endoso'         => $idEndoso,
            'numero_recibo'     => $numeroEndoso . '-R01',
            'tipo'              => 'endoso',
            'consecutivo'       => 1,
            'periodo_desde'     => $efecto->toDateString(),
            'periodo_hasta'     => Carbon::parse($p->fecha_fin)->toDateString(),
            'fecha_vencimiento' => $efecto->max(now()->startOfDay())->toDateString(),
            'prima_neta'        => $neta,
            'derecho_poliza'    => 0,
            'iva'               => $iva,
            'total'             => round($ajuste, 2),
            'estatus'           => 'pendiente',
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        return true;
    }

    /** Tasa de IVA con la que se emitió la póliza (iva / subtotal). */
    private function tasaAplicada(Poliza $p): float
    {
        $subtotal = (float) $p->prima_neta + (float) $p->derecho_poliza;

        return $subtotal > 0 ? (float) $p->iva / $subtotal : 0.0;
    }
}
