<?php

namespace Tests\Unit;

use App\Services\PagoEnLineaLinkService;
use App\Services\WhatsAppService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.greenapi.url' => 'https://7107.api.greenapi.com',
            'services.greenapi.id_instance' => '710722821734',
            'services.greenapi.token' => bin2hex(random_bytes(16)),
            'services.greenapi.enabled' => true,
            'whatsapp.timeout' => 3,
            'whatsapp.retry_delay' => 1,
        ]);
    }

    public function test_it_normalizes_mexican_numbers_without_duplicating_the_country_code(): void
    {
        $service = app(WhatsAppService::class);

        $this->assertSame('5215512345678@c.us', $service->normalizarChatId('55 1234-5678'));
        $this->assertSame('5215512345678@c.us', $service->normalizarChatId('+52 55 1234 5678'));
        $this->assertSame('5215512345678@c.us', $service->normalizarChatId('5215512345678'));
        $this->assertNull($service->normalizarChatId('12345'));
    }

    public function test_payment_link_uses_the_configured_public_page_without_record_ids(): void
    {
        config([
            'app.frontend_url' => 'https://aseguradora-balamcore-front.vercel.app/',
            'services.pago_en_linea_path' => '/pago-en-linea',
        ]);

        $this->assertSame(
            'https://aseguradora-balamcore-front.vercel.app/pago-en-linea',
            app(PagoEnLineaLinkService::class)->generar()
        );
    }

    public function test_it_posts_text_to_green_api_with_the_normalized_chat_id(): void
    {
        Http::fake(['*' => Http::response(['idMessage' => 'message-id'], 200)]);
        $token = config('services.greenapi.token');

        $result = app(WhatsAppService::class)->enviarTexto('55-1234-5678', 'Hola');

        $this->assertTrue($result['success']);
        Http::assertSent(function (Request $request) use ($token) {
            return $request->url() === "https://7107.api.greenapi.com/waInstance710722821734/sendMessage/{$token}"
                && $request->data() === ['chatId' => '5215512345678@c.us', 'message' => 'Hola'];
        });
    }

    public function test_it_does_not_send_or_throw_for_an_invalid_phone(): void
    {
        Http::fake();

        $result = app(WhatsAppService::class)->enviarTexto('12345', 'Hola');

        $this->assertFalse($result['success']);
        Http::assertNothingSent();
    }

    public function test_it_retries_server_errors_twice_and_deletes_uploaded_pdf(): void
    {
        Http::fake([
            '*' => Http::sequence()
                ->push(['error' => 'temporary'], 500)
                ->push(['error' => 'temporary'], 500)
                ->push(['idMessage' => 'message-id'], 200),
        ]);
        $pdf = tempnam(sys_get_temp_dir(), 'whatsapp-test-');
        file_put_contents($pdf, '%PDF test');

        $result = app(WhatsAppService::class)->enviarArchivo('5512345678', $pdf, 'poliza.pdf', 'Aviso');

        $this->assertTrue($result['success']);
        $this->assertFileDoesNotExist($pdf);
        Http::assertSentCount(3);
        Http::assertSent(function (Request $request) {
            $body = $request->body();

            return str_contains($request->url(), '/sendFileByUpload/')
                && $request->isMultipart()
                && str_contains($body, '5215512345678@c.us')
                && str_contains($body, 'poliza.pdf')
                && str_contains($body, 'Aviso')
                && str_contains($body, '%PDF test');
        });
    }
}
