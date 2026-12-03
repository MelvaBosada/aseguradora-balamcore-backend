<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class WhatsAppService
{
    public function enviarTexto(string $telefono, string $mensaje): array
    {
        $chatId = $this->chatId($telefono);
        if (! $chatId || ! $this->habilitado()) {
            return ['success' => false, 'response' => null, 'error' => 'WhatsApp no está disponible o el teléfono no es válido.'];
        }

        try {
            $response = $this->request()->post($this->url('sendMessage'), [
                'chatId' => $chatId,
                'message' => $mensaje,
            ]);

            return $this->resultado($response, $telefono);
        } catch (Throwable $e) {
            Log::error('Error al enviar mensaje de WhatsApp.', ['telefono' => $telefono, 'error' => $e->getMessage()]);

            return ['success' => false, 'response' => null, 'error' => $e->getMessage()];
        }
    }

    public function enviarArchivo(string $telefono, string $rutaPdf, string $nombre, string $caption): array
    {
        try {
            $chatId = $this->chatId($telefono);
            if (! $chatId || ! $this->habilitado()) {
                return ['success' => false, 'response' => null, 'error' => 'WhatsApp no está disponible o el teléfono no es válido.'];
            }

            if (! is_file($rutaPdf) || ! is_readable($rutaPdf)) {
                Log::warning('No se pudo leer el archivo adjunto de WhatsApp.', ['archivo' => $rutaPdf]);

                return ['success' => false, 'response' => null, 'error' => 'El archivo PDF no está disponible.'];
            }

            $contenido = file_get_contents($rutaPdf);
            if ($contenido === false) {
                return ['success' => false, 'response' => null, 'error' => 'No se pudo leer el archivo PDF.'];
            }

            $response = $this->request()
                ->attach('file', $contenido, $nombre, ['Content-Type' => 'application/pdf'])
                ->post($this->url('sendFileByUpload'), [
                    'chatId' => $chatId,
                    'fileName' => $nombre,
                    'caption' => $caption,
                ]);

            return $this->resultado($response, $telefono);
        } catch (Throwable $e) {
            Log::error('Error al enviar archivo de WhatsApp.', ['telefono' => $telefono, 'error' => $e->getMessage()]);

            return ['success' => false, 'response' => null, 'error' => $e->getMessage()];
        } finally {
            if (is_file($rutaPdf) && ! @unlink($rutaPdf)) {
                Log::warning('No se pudo borrar el archivo temporal de WhatsApp.', ['archivo' => $rutaPdf]);
            }
        }
    }

    public function normalizarChatId(string $telefono): ?string
    {
        return $this->chatId($telefono);
    }

    private function chatId(string $telefono): ?string
    {
        $digitos = preg_replace('/\D+/', '', $telefono);
        if (strlen($digitos) === 10) {
            $digitos = '521'.$digitos;
        } elseif (strlen($digitos) === 12 && str_starts_with($digitos, '52')) {
            $digitos = '521'.substr($digitos, 2);
        } elseif (strlen($digitos) !== 13 || ! str_starts_with($digitos, '521')) {
            Log::warning('Se omitió un envío de WhatsApp por teléfono inválido.', ['telefono' => $telefono]);

            return null;
        }

        return $digitos.'@c.us';
    }

    private function habilitado(): bool
    {
        if (
            ! config('services.greenapi.enabled')
            || ! config('services.greenapi.url')
            || ! config('services.greenapi.id_instance')
            || ! config('services.greenapi.token')
        ) {
            Log::warning('WhatsApp está deshabilitado o le faltan credenciales.');

            return false;
        }

        return true;
    }

    private function request(): PendingRequest
    {
        return Http::timeout((int) config('whatsapp.timeout', 20))
            ->retry(3, (int) config('whatsapp.retry_delay', 500));
    }

    private function url(string $action): string
    {
        return rtrim((string) config('services.greenapi.url'), '/')
            .'/waInstance'.config('services.greenapi.id_instance')
            .'/'.$action.'/'
            .config('services.greenapi.token');
    }

    private function resultado(Response $response, string $telefono): array
    {
        $body = $response->json();
        if (! $response->successful()) {
            Log::warning('Green API rechazó el envío de WhatsApp.', [
                'telefono' => $telefono,
                'status' => $response->status(),
                'response' => $body,
            ]);

            return [
                'success' => false,
                'response' => $body,
                'error' => 'Green API respondió con HTTP '.$response->status(),
            ];
        }

        return ['success' => true, 'response' => $body, 'error' => null];
    }
}
