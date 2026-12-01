<?php

namespace App\Console\Commands;

use App\Models\AseguradoraConfiguracion;
use App\Models\Poliza;
use App\Services\CobranzaService;
use App\Services\PolizaBitacoraService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cobranza diaria. Es idempotente: correrla varias veces no duplica nada.
 *
 *  1. Genera los recibos de las pólizas que todavía no los tienen (pólizas anteriores al módulo de cobranza).
 *     Con --pagados-antes=2026-11-01 los recibos que vencían antes de esa fecha se dejan como PAGADOS
 *     (método "migracion"): úsalo al dar de alta una aseguradora real cuyo historial de pagos está fuera
 *     del sistema, para no cobrar dos veces lo que ya pagaron. Sin la opción, todo queda pendiente.
 *
 *  2. En las aseguradoras con "suspender_por_falta_pago" activo, pasa a "suspendida" las pólizas activas
 *     con un recibo vencido fuera del plazo de gracia (cese de efectos, LSCS art. 40) y guarda la fecha.
 */
class ProcesarCobranza extends Command
{
    protected $signature = 'polizas:cobranza {--pagados-antes= : Fecha YYYY-MM-DD; los recibos anteriores generados ahora se marcan pagados}';
    protected $description = 'Genera recibos faltantes y suspende pólizas con recibos vencidos fuera del plazo de gracia';

    public function handle(CobranzaService $cobranza, PolizaBitacoraService $bitacora): int
    {
        $corte = $this->option('pagados-antes') ? Carbon::parse($this->option('pagados-antes'))->toDateString() : null;

        $creados = $migrados = $suspendidas = 0;

        // 1) Pólizas sin recibos
        Poliza::whereIn('estatus', ['activa', 'suspendida', 'en_renovacion'])
            ->whereNotIn('id', DB::table('polizas_recibos')->where('tipo', 'poliza')->select('id_poliza'))
            ->orderBy('id')
            ->chunkById(200, function ($polizas) use ($cobranza, $corte, &$creados, &$migrados) {
                foreach ($polizas as $p) {
                    $n = $cobranza->asegurarRecibos($p);
                    $creados += $n;

                    if ($n && $corte) {
                        $migrados += DB::table('polizas_recibos')
                            ->where('id_poliza', $p->id)->where('tipo', 'poliza')
                            ->where('estatus', 'pendiente')->where('fecha_vencimiento', '<', $corte)
                            ->update([
                                'estatus' => 'pagado', 'fecha_pago' => now(),
                                'metodo_pago' => 'migracion', 'updated_at' => now(),
                            ]);
                    }
                }
            });

        // 2) Cese de efectos por falta de pago (solo donde la aseguradora lo tiene activo)
        $configs = [];
        Poliza::where('estatus', 'activa')
            ->whereIn('id', DB::table('polizas_recibos')->where('tipo', 'poliza')->where('estatus', 'pendiente')
                ->where('fecha_vencimiento', '<', now()->toDateString())->select('id_poliza'))
            ->orderBy('id')
            ->chunkById(200, function ($polizas) use ($cobranza, $bitacora, &$configs, &$suspendidas) {
                foreach ($polizas as $p) {
                    $cfg = $configs[$p->id_aseguradora] ??= AseguradoraConfiguracion::de((int) $p->id_aseguradora);
                    if (!$cfg->suspender_por_falta_pago) {
                        continue;
                    }

                    $s = $cobranza->situacion($p, $cfg);
                    if (!$s['cesada']) {
                        continue;
                    }

                    $p->update(['estatus' => 'suspendida', 'fecha_cese_efectos' => $s['fecha_cese']]);

                    $bitacora->registrar(
                        $p->id, (int) $p->id_aseguradora, 'estatus',
                        "Póliza {$p->numero_poliza} suspendida: sus efectos cesaron el {$s['fecha_cese']} por falta de pago",
                        ['estatus' => ['antes' => 'activa', 'despues' => 'suspendida'], 'fecha_cese_efectos' => ['antes' => null, 'despues' => $s['fecha_cese']]]
                    );
                    $suspendidas++;
                }
            });

        $this->info("Recibos generados: {$creados} · Marcados como pagados (migración): {$migrados} · Pólizas suspendidas: {$suspendidas}");

        return self::SUCCESS;
    }
}
