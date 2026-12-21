<?php

use App\Services\ApiPersonasService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class ApiPersonasTest extends TestCase
{
    private const TEST_RUN = '12345678';
    private const TEST_DV = '5';
    private const TEST_TOKEN = 'test-wsssi-token';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'logging.default' => 'null',
            'auth.token' => self::TEST_TOKEN,
            'services.api_personas' => [
                'url' => 'https://minsal.example/api-personas',
                'token_url' => 'https://minsal.example/oauth/token',
                'key' => 'client-key',
                'secret' => 'client-secret',
                'timeout' => 15,
            ],
        ]);
    }

    public function testRequiresBearerToken(): void
    {
        $this->get('/api-personas/' . self::TEST_RUN . '/' . self::TEST_DV);
        $this->assertResponseStatus(403);

        $this->get('/api-personas/' . self::TEST_RUN . '/' . self::TEST_DV, [
            'Authorization' => 'Bearer wrong-token',
        ]);
        $this->assertResponseStatus(403);
    }

    public function testReturnsBadRequestForInvalidRun(): void
    {
        Http::fake();

        $this->get('/api-personas/' . self::TEST_RUN . '/0', [
            'Authorization' => 'Bearer ' . self::TEST_TOKEN,
        ]);

        $this->assertResponseStatus(400);
        $this->seeJson([
            'message' => 'Run inválido',
            'transient' => false,
        ]);
        Http::assertNothingSent();
    }

    public function testReturnsBadRequestWhenNotConfigured(): void
    {
        config(['services.api_personas.url' => null]);
        Http::fake();

        $this->get('/api-personas/' . self::TEST_RUN . '/' . self::TEST_DV, [
            'Authorization' => 'Bearer ' . self::TEST_TOKEN,
        ]);

        $this->assertResponseStatus(400);
        $this->seeJson([
            'message' => 'API Personas no está configurada (API_PERSONAS_*)',
            'transient' => false,
        ]);
        Http::assertNothingSent();
    }

    public function testReturnsPersonDataAndCachesToken(): void
    {
        $person = [
            'nombresPersona' => 'JUAN',
            'primerApellidoPersona' => 'PEREZ',
            'fechaNacimiento' => '01/02/1990',
            'fechaDefuncion' => '',
        ];

        Http::fake([
            'https://minsal.example/oauth/token' => Http::response([
                'access_token' => 'minsal-token-1',
                'token_type' => 'Bearer',
                'expires_in' => 3600,
            ], 200),
            'https://minsal.example/api-personas/basicos/run*' => Http::response([
                'respuesta' => [
                    'estado' => ['codigo' => 'OK'],
                    'resultado' => $person,
                ],
            ], 200),
        ]);

        $this->get('/api-personas/' . self::TEST_RUN . '/' . self::TEST_DV, [
            'Authorization' => 'Bearer ' . self::TEST_TOKEN,
        ]);

        $this->assertResponseStatus(200);
        $this->seeJson($person);
        $this->assertSame('minsal-token-1', Cache::get(ApiPersonasService::CACHE_KEY));

        // Second call reuses the cached OAuth2 token.
        $this->get('/api-personas/' . self::TEST_RUN . '/' . self::TEST_DV, [
            'Authorization' => 'Bearer ' . self::TEST_TOKEN,
        ]);
        $this->assertResponseStatus(200);

        $tokenCalls = Http::recorded(fn ($request) => $request->url() === 'https://minsal.example/oauth/token');
        $this->assertCount(1, $tokenCalls);
    }

    public function testRefreshesTokenOnceOn401(): void
    {
        Cache::put(ApiPersonasService::CACHE_KEY, 'expired-token', 300);

        $lookupAttempts = 0;

        Http::fake([
            'https://minsal.example/oauth/token' => Http::response([
                'access_token' => 'fresh-token',
                'expires_in' => 3600,
            ], 200),
            'https://minsal.example/api-personas/basicos/run*' => function () use (&$lookupAttempts) {
                $lookupAttempts++;
                if ($lookupAttempts === 1) {
                    return Http::response(['fault' => ['faultstring' => 'Access token expired']], 401);
                }

                return Http::response([
                    'respuesta' => [
                        'estado' => ['codigo' => 'OK'],
                        'resultado' => ['nombresPersona' => 'MARIA'],
                    ],
                ], 200);
            },
        ]);

        $this->get('/api-personas/' . self::TEST_RUN . '/' . self::TEST_DV, [
            'Authorization' => 'Bearer ' . self::TEST_TOKEN,
        ]);

        $this->assertResponseStatus(200);
        $this->seeJson(['nombresPersona' => 'MARIA']);
        $this->assertSame(2, $lookupAttempts);
        $this->assertSame('fresh-token', Cache::get(ApiPersonasService::CACHE_KEY));
    }

    public function testHandlesNokAndTransientErrors(): void
    {
        Cache::put(ApiPersonasService::CACHE_KEY, 'valid-token', 300);

        Http::fake([
            'https://minsal.example/api-personas/basicos/run*' => Http::sequence()
                ->push([
                    'respuesta' => [
                        'estado' => ['codigo' => 'NOK'],
                        'observaciones' => [['descripcion' => 'RUN no encontrado']],
                    ],
                ], 200)
                ->push([
                    'respuesta' => [
                        'estado' => ['codigo' => 'NOK'],
                        'observaciones' => [['descripcion' => 'Intermitencia con SRCEI, volver a intentar más tarde']],
                    ],
                ], 200)
                ->push(['mensaje' => 'Error interno'], 500),
        ]);

        $this->get('/api-personas/' . self::TEST_RUN . '/' . self::TEST_DV, [
            'Authorization' => 'Bearer ' . self::TEST_TOKEN,
        ]);
        $this->assertResponseStatus(400);
        $this->seeJson(['message' => 'RUN no encontrado', 'transient' => false]);

        $this->get('/api-personas/' . self::TEST_RUN . '/' . self::TEST_DV, [
            'Authorization' => 'Bearer ' . self::TEST_TOKEN,
        ]);
        $this->assertResponseStatus(503);
        $this->seeJson([
            'message' => 'Intermitencia con SRCEI, volver a intentar más tarde',
            'transient' => true,
        ]);

        $this->get('/api-personas/' . self::TEST_RUN . '/' . self::TEST_DV, [
            'Authorization' => 'Bearer ' . self::TEST_TOKEN,
        ]);
        $this->assertResponseStatus(503);
        $this->seeJson([
            'message' => 'Respuesta inválida de API Personas (HTTP 500): Error interno',
            'transient' => true,
        ]);
    }

    public function testDvAndDeathDateHelpers(): void
    {
        $this->assertSame('5', ApiPersonasService::dv(12345678));
        $this->assertSame('9', ApiPersonasService::dv(1));
        $this->assertSame('K', ApiPersonasService::dv(23));
        $this->assertSame('0', ApiPersonasService::dv(14));
        $this->assertSame('2020-05-14', ApiPersonasService::deathDate(['fechaDefuncion' => '14/05/2020']));
        $this->assertNull(ApiPersonasService::deathDate(['fechaDefuncion' => '']));
        $this->assertTrue(ApiPersonasService::hasDeathDateField(['fechaDefuncion' => '']));
        $this->assertFalse(ApiPersonasService::hasDeathDateField([]));
    }
}
