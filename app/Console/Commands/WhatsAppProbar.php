<?php

namespace App\Console\Commands;

use App\Services\WhatsAppService;
use Illuminate\Console\Command;

class WhatsAppProbar extends Command
{
    protected $signature = 'whatsapp:probar {telefono}';

    protected $description = 'Envía un mensaje de prueba a un teléfono por Green API';

    public function handle(WhatsAppService $whatsapp): int
    {
        $resultado = $whatsapp->enviarTexto(
            (string) $this->argument('telefono'),
            'Mensaje de prueba de WhatsApp de BalamCore.'
        );

        if (! $resultado['success']) {
            $this->error($resultado['error'] ?? 'No se pudo enviar el mensaje.');

            return self::FAILURE;
        }

        $this->info('Mensaje de prueba enviado.');

        return self::SUCCESS;
    }
}
