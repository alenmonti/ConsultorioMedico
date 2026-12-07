<?php

namespace Tests\Feature;

use App\Services\WhatsAppException;
use App\Services\WhatsAppService;
use App\Enums\Roles;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Médico con id 1 (las URLs de los fakes usan la sesión "medico-1").
        $medico = User::factory()->make(['rol' => Roles::Medico]);
        $medico->saveQuietly();
        $this->assertSame(1, $medico->id);

        config([
            'services.whatsapp.url' => 'https://wsp.test/',
            'services.whatsapp.token' => 'token-secreto',
            'services.whatsapp.cf_access_client_id' => 'cf-id',
            'services.whatsapp.cf_access_client_secret' => 'cf-secret',
        ]);
    }

    public function test_send_manda_bearer_headers_de_cloudflare_y_telefono_normalizado(): void
    {
        Http::fake(['wsp.test/sessions/medico-1/send' => Http::response(['success' => true, 'id' => 'MSG1'])]);

        $id = app(WhatsAppService::class)->send(1, '1122334455', 'Hola');

        $this->assertSame('MSG1', $id);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://wsp.test/sessions/medico-1/send'
            && $request->hasHeader('Authorization', 'Bearer token-secreto')
            && $request->hasHeader('CF-Access-Client-Id', 'cf-id')
            && $request->hasHeader('CF-Access-Client-Secret', 'cf-secret')
            && $request['phone'] === '5491122334455'
            && $request['message'] === 'Hola');
    }

    public function test_no_manda_headers_de_cloudflare_si_no_estan_configurados(): void
    {
        config(['services.whatsapp.cf_access_client_id' => null, 'services.whatsapp.cf_access_client_secret' => null]);
        Http::fake(['wsp.test/sessions/medico-1/send' => Http::response(['success' => true, 'id' => 'MSG1'])]);

        app(WhatsAppService::class)->send(1, '1122334455', 'Hola');

        Http::assertSent(fn (Request $request) => ! $request->hasHeader('CF-Access-Client-Id'));
    }

    public function test_send_lanza_excepcion_con_el_error_del_gateway(): void
    {
        Http::fake(['wsp.test/sessions/medico-1/send' => Http::response(['success' => false, 'error' => 'El número no tiene WhatsApp.'], 422)]);

        $this->expectException(WhatsAppException::class);
        $this->expectExceptionMessage('El número no tiene WhatsApp.');

        app(WhatsAppService::class)->send(1, '1122334455', 'Hola');
    }

    public function test_send_lanza_excepcion_si_la_respuesta_no_tiene_success(): void
    {
        Http::fake(['wsp.test/sessions/medico-1/send' => Http::response(['ok' => true])]);

        $this->expectException(WhatsAppException::class);

        app(WhatsAppService::class)->send(1, '1122334455', 'Hola');
    }

    public function test_send_lanza_excepcion_si_cloudflare_rechaza(): void
    {
        Http::fake(['wsp.test/sessions/medico-1/send' => Http::response('Forbidden', 403)]);

        $this->expectException(WhatsAppException::class);
        $this->expectExceptionMessage('rechazó las credenciales');

        app(WhatsAppService::class)->send(1, '1122334455', 'Hola');
    }

    public function test_send_lanza_excepcion_si_esta_deshabilitado(): void
    {
        config(['services.whatsapp.habilitado' => false]);
        Http::fake();

        $this->expectException(WhatsAppException::class);

        try {
            app(WhatsAppService::class)->send(1, '1122334455', 'Hola');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_send_lanza_excepcion_si_no_esta_configurado(): void
    {
        config(['services.whatsapp.token' => '']);
        Http::fake();

        $this->expectException(WhatsAppException::class);

        try {
            app(WhatsAppService::class)->send(1, '1122334455', 'Hola');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_status_consulta_el_gateway_y_cachea(): void
    {
        Http::fake(['wsp.test/sessions/medico-1/status' => Http::response(['connected' => true, 'number' => '5491100000000'])]);

        $service = app(WhatsAppService::class);

        $this->assertSame(['connected' => true, 'number' => '5491100000000', 'health' => null], $service->status(1));
        $service->status(1);
        Http::assertSentCount(1);

        $service->status(1, fresh: true);
        Http::assertSentCount(2);
    }

    public function test_status_desconectado_si_el_gateway_falla(): void
    {
        Http::fake(['wsp.test/sessions/medico-1/status' => Http::response('Bad gateway', 502)]);

        $this->assertFalse(app(WhatsAppService::class)->status(1)['connected']);
    }

    public function test_qr_devuelve_la_imagen_del_gateway(): void
    {
        Http::fake(['wsp.test/sessions/medico-1/qr' => Http::response(['connected' => false, 'qr' => 'data:image/png;base64,AAA'])]);

        $this->assertSame(['connected' => false, 'qr' => 'data:image/png;base64,AAA'], app(WhatsAppService::class)->qr(1));
    }

    public function test_qr_descarta_valores_que_no_son_imagen(): void
    {
        Http::fake(['wsp.test/sessions/medico-1/qr' => Http::response(['connected' => false, 'qr' => 'javascript:alert(1)'])]);

        $this->assertNull(app(WhatsAppService::class)->qr(1)['qr']);
    }

    public function test_qr_lanza_excepcion_si_el_gateway_falla(): void
    {
        Http::fake(['wsp.test/sessions/medico-1/qr' => Http::response(['error' => 'La vinculación está deshabilitada.'], 403)]);

        $this->expectException(WhatsAppException::class);

        app(WhatsAppService::class)->qr(1);
    }

    public function test_normaliza_telefonos(): void
    {
        $service = app(WhatsAppService::class);

        $this->assertSame('5491122334455', $service->normalizePhone('1122334455'));
        $this->assertSame('5491122334455', $service->normalizePhone('01122334455'));
        $this->assertSame('5491122334455', $service->normalizePhone('+54 9 11 2233-4455'));
        $this->assertSame('5491122334455', $service->normalizePhone('541122334455'));
        $this->assertSame('5492234567890', $service->normalizePhone('2234567890'));
    }
}
