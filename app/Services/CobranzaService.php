<?php

namespace App\Services;

use App\Models\AseguradoraConfiguracion;
use App\Models\Poliza;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cobranza de pólizas. Qué se debe se saca SIEMPRE de los recibos (polizas_recibos), no de la póliza:
 *
 *  - Un recibo pendiente con fecha de vencimiento anterior a hoy está VENCIDO.
 *  - Los recibos vencidos se ACUMULAN: no hay multas ni intereses por pagar tarde. La prima no genera
 *    intereses moratorios; la consecuencia de no pagar es que los efectos del contrato cesan.
 *  - Plazo de gracia (LSCS art. 40): si el recibo no se paga dentro del plazo convenido (por defecto
 *    30 días naturales desde su vencimiento), los efectos cesan a las 12:00 del último día de ese plazo.
 *    El plazo se configura por aseguradora en aseguradora_configuracion.dias_gracia_pago (3 a 30 días).
 *  - Pagar después del cese NO revive la cobertura por sí solo (criterio de la SCJN): la póliza solo se
 *    rehabilita si la aseguradora lo acepta. Por eso el portal no cobra recibos de una póliza ya cesada.
 *
 * Solo los recibos de la PÓLIZA (no los de endosos) determinan el cese de la póliza.
 */
class CobranzaService
{
    public function __construct(private PolizaRecibosService $recibos)
    {
    }

    /**
     * Si la póliza no tiene recibos (pólizas anteriores al módulo de cobranza), los genera.
     * Devuelve cuántos creó. Es idempotente.
     */
    public function asegurarRecibos(Poliza $p): int
    {
        if ($p->estatus === 'cancelada') {
            return 0;
        }

        return $this->recibos->generarParaPoliza($p);
    }

    /** Situación de cobro de la póliza, calculada desde sus recibos pendientes. */
    public function situacion(Poliza $p, ?AseguradoraConfiguracion $cfg = null): array
    {
        $cfg ??= AseguradoraConfiguracion::de((int) $p->id_aseguradora);

        $gracia = min(30, max(0, (int) ($cfg->dias_gracia_pago ?? 30)));
        $hoy    = now()->startOfDay();

        $vencidos = DB::table('polizas_recibos')
            ->where('id_poliza', $p->id)->where('estatus', 'pendiente')
            ->where('fecha_vencimiento', '<', $hoy->toDateString())
            ->orderBy('fecha_vencimiento')->orderBy('consecutivo')
            ->get();

        $limite    = null;
        $fechaCese = null;
        $masAntiguo = $vencidos->first();

        $dePoliza = $vencidos->where('tipo', 'poliza')->first();
        if ($dePoliza) {
            $ultimoDia = Carbon::parse($dePoliza->fecha_vencimiento)->startOfDay()->addDays($gracia);
            $limite    = $ultimoDia->toDateString();

            // Los efectos cesan a las 12:00 del último día del plazo
            if (now()->gte($ultimoDia->copy()->setTime(12, 0))) {
                $fechaCese = $limite;
            }
        }

        return [
            'vencidos'      => $vencidos->count(),
            'total_vencido' => round($vencidos->sum(fn ($r) => (float) $r->total), 2),
            'dias_atraso'   => $masAntiguo
                ? max(0, (int) Carbon::parse($masAntiguo->fecha_vencimiento)->startOfDay()->diffInDays($hoy, false))
                : 0,
            'dias_gracia'   => $gracia,
            'limite_gracia' => $limite,      // último día para pagar sin que cesen los efectos
            'cesada'        => $fechaCese !== null,
            'fecha_cese'    => $fechaCese,
        ];
    }
}
