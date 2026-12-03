<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

class AseguradoraLogoService
{
    public function paraFrontend(?string $logo): ?string
    {
        if (! $logo) {
            return null;
        }

        if (str_starts_with($logo, 'data:image/')) {
            return $logo;
        }

        if (preg_match('#^https?://#i', $logo)) {
            return $logo;
        }

        foreach (['public', 'local'] as $disco) {
            $almacen = Storage::disk($disco);
            if ($almacen->exists($logo)) {
                return $this->incrustar($almacen->get($logo));
            }
        }

        return null;
    }

    public function paraPdf(?string $logo): ?string
    {
        $incrustado = $this->paraFrontend($logo);

        return is_string($incrustado) && str_starts_with($incrustado, 'data:image/')
            ? $incrustado
            : null;
    }

    private function incrustar(string $binario): ?string
    {
        if (str_contains(substr($binario, 0, 300), '<svg')) {
            return 'data:image/svg+xml;base64,'.base64_encode($binario);
        }

        $imagen = @imagecreatefromstring($binario);
        if (! $imagen) {
            return null;
        }

        $ancho = imagesx($imagen);
        $alto = imagesy($imagen);
        $factor = min(1, 480 / $ancho, 240 / $alto);
        $nuevoAncho = max(1, (int) round($ancho * $factor));
        $nuevoAlto = max(1, (int) round($alto * $factor));

        $reducida = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
        imagealphablending($reducida, false);
        imagesavealpha($reducida, true);
        imagefill($reducida, 0, 0, imagecolorallocatealpha($reducida, 0, 0, 0, 127));
        imagecopyresampled($reducida, $imagen, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);

        ob_start();
        imagepng($reducida);
        $png = ob_get_clean();

        imagedestroy($imagen);
        imagedestroy($reducida);

        return 'data:image/png;base64,'.base64_encode($png);
    }
}
