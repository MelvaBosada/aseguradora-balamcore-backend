<?php

namespace App\Http\Controllers;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ApiListadosController extends Controller
{
    // Para agregar un listado: añádelo aquí, crea su método y su rama en mostrar().
    // Para clientes, pólizas o siniestros, limita cada key por id_aseguradora y no expongas datos sensibles.
    public const LISTADOS = ['planes', 'polizas'];

    /** GET /api/v1/listados: lo que esa key puede consultar */
    public function indice(Request $request)
    {
        $k = $request->attributes->get('api_key');

        return response()->json(
            ['data' => json_decode($k->listados, true) ?? []],
            200,
            [],
            JSON_UNESCAPED_UNICODE
        );
    }

    /** GET /api/v1/listados/{listado} */
    public function mostrar(Request $request, string $listado)
    {
        $data = match ($listado) {
            'planes' => $this->planes(),
            'polizas' => $this->polizas($request->attributes->get('api_key')),
            default => abort(404, 'Listado no encontrado'),
        };

        return response()->json([
            'listado' => $listado,
            'total' => count($data),
            'generado_en' => now()->toIso8601String(),
            'data' => $data,
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }

    private function planes(): array
    {
        $modulos = DB::table('planxmodulo')
            ->join('modulos', 'planxmodulo.id_modulo', '=', 'modulos.id')
            ->select('planxmodulo.id_plan', 'modulos.clave')
            ->get()
            ->groupBy('id_plan');

        return DB::table('planes')
            ->orderBy('precio')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'precio_mensual' => (float) $p->precio,
                'precio_anual' => (float) $p->precio_anual,
                'moneda' => 'MXN',
                'pdf_ilimitado' => (bool) $p->pdf_ilimitado,
                'soporte_prioritario' => (bool) $p->soporte_prioritario,
                'limites' => [
                    'polizas_por_vencer_por_dia' => $p->limite_polizas_vencer_dia,
                    'siniestros_por_mes' => $p->limite_siniestros_mes,
                    'bienes_por_cliente' => $p->limite_bienes_por_cliente,
                    'roles_personalizados' => $p->limite_roles,
                ],
                'modulos' => ($modulos[$p->id] ?? collect())->pluck('clave')->values()->all(),
            ])
            ->all();
    }

    private function polizas(object $apiKey): array
    {
        if (! $apiKey->id_aseguradora) {
            abort(403, 'La API key no está vinculada a una aseguradora.');
        }

        return DB::table('polizas')
            ->leftJoin('clientes as c', function (JoinClause $join) {
                $join->on('c.id', '=', 'polizas.id_cliente')
                    ->on('c.id_aseguradora', '=', 'polizas.id_aseguradora');
            })
            ->leftJoin('empleados as e', function (JoinClause $join) {
                $join->on('e.id', '=', 'polizas.id_empleado')
                    ->on('e.id_aseguradora', '=', 'polizas.id_aseguradora');
            })
            ->where('polizas.id_aseguradora', $apiKey->id_aseguradora)
            ->whereNull('polizas.deleted_at')
            ->orderBy('polizas.id')
            ->get([
                'polizas.numero_poliza',
                'polizas.tipo',
                'polizas.estatus',
                'polizas.fecha_emision',
                'polizas.fecha_inicio',
                'polizas.fecha_fin',
                'polizas.suma_asegurada',
                'polizas.prima_neta',
                'polizas.derecho_poliza',
                'polizas.iva',
                'polizas.prima_total',
                'polizas.forma_pago',
                'polizas.dia_pago',
                'polizas.fecha_primer_pago',
                'polizas.siguiente_pago',
                'polizas.aviso_enviado_at',
                'c.nombre as cliente_nombre',
                'c.apellidos as cliente_apellidos',
                'e.nombre as empleado_nombre',
                'e.apellidos as empleado_apellidos',
            ])
            ->map(fn ($p) => [
                'numero_poliza' => $p->numero_poliza,
                'tipo' => $p->tipo,
                'estatus' => $p->estatus,
                'fecha_emision' => $p->fecha_emision,
                'fecha_inicio' => $p->fecha_inicio,
                'fecha_fin' => $p->fecha_fin,
                'suma_asegurada' => $p->suma_asegurada,
                'prima_neta' => $p->prima_neta,
                'derecho_poliza' => $p->derecho_poliza,
                'iva' => $p->iva,
                'prima_total' => $p->prima_total,
                'forma_pago' => $p->forma_pago,
                'dia_pago' => $p->dia_pago,
                'fecha_primer_pago' => $p->fecha_primer_pago,
                'siguiente_pago' => $p->siguiente_pago,
                'aviso_enviado_at' => $p->aviso_enviado_at,
                'cliente_nombre' => $p->cliente_nombre === null
                    ? null
                    : trim($p->cliente_nombre.' '.$p->cliente_apellidos),
                'empleado_nombre' => $p->empleado_nombre === null
                    ? null
                    : trim($p->empleado_nombre.' '.$p->empleado_apellidos),
            ])
            ->all();
    }
}
