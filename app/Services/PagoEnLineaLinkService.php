<?php

namespace App\Services;

class PagoEnLineaLinkService
{
    public function generar(): string
    {
        $base = rtrim((string) config('app.frontend_url'), '/');
        $path = '/'.trim((string) config('services.pago_en_linea_path', '/pago-en-linea'), '/');

        return $base.$path;
    }
}
