<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class GseaFoliosService
{
    private const CAMPOS = [
        'folio',
        'tipo',
        'tipo_tramite',
        'etapa',
        'estado',
        'semaforo',
        'nombre_agente',
        'ramo',
        'subramo',
        'poliza_referencia',
        'aseguradora',
        'fecha_alta',
        'fecha_ultima_modificacion',
        'centro_emisor',
        'dias_fecha_alta',
        'dias_etapa_actual',
    ];

    public function listar(): array
    {
        $baseUrl = rtrim((string) config('services.gsea.base_url'), '/');
        $apiKey = (string) config('services.gsea.api_key');

        if ($baseUrl === '' || $apiKey === '') {
            throw new GseaApiException('La integración con G-SEA no está configurada.', 503);
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-API-Key' => $apiKey])
                ->timeout((int) config('services.gsea.timeout', 15))
                ->get($baseUrl.'/v1/listados/folios');
        } catch (ConnectionException $e) {
            throw new GseaApiException('No fue posible conectar con G-SEA.', 502, $e);
        }

        if (! $response->successful()) {
            throw new GseaApiException(
                'G-SEA respondió con HTTP '.$response->status().'.',
                502
            );
        }

        $payload = $response->json();
        if (
            ! is_array($payload)
            || ($payload['success'] ?? false) !== true
            || ! isset($payload['data'])
            || ! is_array($payload['data'])
            || ! array_is_list($payload['data'])
        ) {
            throw new GseaApiException('G-SEA devolvió una respuesta inválida.', 502);
        }

        $data = array_map(function ($folio) {
            if (! is_array($folio)) {
                throw new GseaApiException('G-SEA devolvió un folio inválido.', 502);
            }

            $resultado = [];
            foreach (self::CAMPOS as $campo) {
                $resultado[$campo] = $folio[$campo] ?? null;
            }

            return $resultado;
        }, $payload['data']);

        return [
            'success' => true,
            'total' => count($data),
            'data' => $data,
            'consultado_at' => is_string($payload['consultado_at'] ?? null)
                ? $payload['consultado_at']
                : null,
        ];
    }
}
