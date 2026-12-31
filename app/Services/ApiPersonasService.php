<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * MINSAL API Personas (https://arquitecturatic.minsal.cl/modulos/listado-apis.html).
 * OAuth2 client-credentials token (cached until shortly before it expires) and
 * "Datos Básicos por RUN": GET {API_PERSONAS_URL}/basicos/run?runPersona=X&dvPersona=Y.
 */
class ApiPersonasService
{
    public const CACHE_KEY = 'api_personas.token';

    protected string $baseUrl = "";
    protected string $url = "";
    private string $token = "";

    public int $code = 200;
    public string $error = "";
    protected string $run;
    protected string $dv;

    public function __construct(string|int $dv, ?string $run)
    {
        $this->run = (int) preg_replace('/\D/', '', (string) $run);
        $dv = strtoupper(trim((string) $dv));
        $dv_generated = self::dv($run);
        $this->dv = ($dv == $dv_generated ? $dv : $dv_generated);
        if (self::isConfigured()) {
            $this->baseUrl = (string) config('services.api_personas.url');
            $this->token = $this->token();
        } else {
            $this->error = 'API Personas no está configurada (API_PERSONAS_*)';
            $this->code = 503;
        }
    }

    public static function isConfigured(): bool
    {
        return filled(config('services.api_personas.url'))
            && filled(config('services.api_personas.token_url'))
            && filled(config('services.api_personas.key'))
            && filled(config('services.api_personas.secret'));
    }


    public function findV4(): array
    {
        $this->url = $this->baseUrl . 'v4/personas/datos/basicos/run';
        return $this->find();
    }
    public function findV2(): array
    {
        $this->url = $this->baseUrl . 'v2/personas/datos/basicos/run';
        return $this->find();
    }
    public function findV2HealthInsurance(): array
    {
        $this->url = $this->baseUrl . 'v2/personas/datos/previsionales/run';
        return $this->find();
    }

    public function find(): array
    {
        try {
            $response = $this->get($this->url, ['runPersona' => $this->run, 'dvPersona' => $this->dv]);
            if ($response->status() === 401) {
                // The cached token may have been revoked: get a new one once.
                Cache::forget(self::CACHE_KEY);
                $response = $this->get($this->url, ['runPersona' => $this->run, 'dvPersona' => $this->dv]);
            }
        } catch (\Throwable $e) {
            Log::warning('API Personas lookup failed', ['run' => $this->run, 'error' => $e->getMessage()]);

            return ['error' => 'No se pudo conectar a API Personas', 'transient' => true, 'debug' => var_dump($e)];
        }
        $reply = $response->json();
        if (\in_array('respuesta', $reply) or !$response->successful()) {
            Log::warning('API Personas lookup rejected', [
                'run' => $this->run,
                'status' => $response->status(),
                'body' => mb_substr((string) $response->body(), 0, 1000),
            ]);
            return [
                'error' => 'Respuesta inválida de API Personas (HTTP ' . $response->status() . ')',
                'transient' => $response->serverError() || $response->status() === 429,
                'debug' => var_dump($reply)
            ];
        }
        $data = \in_array('respuesta', $reply) ? $reply['respuesta'] : null;

        // Rejections come as HTTP 200 with estado.codigo "NOK" and the reason in observaciones.
        if (($data['estado']['codigo'] ?? null) != 'OK' || !is_array($data['resultado'] ?? null)) {
            $reasons = collect(is_array($answer['observaciones'] ?? null) ? $data['observaciones'] : [])
                ->pluck('descripcion')->filter()->implode('; ');

            $error = $reasons ?: (string) ($answer['error'] ?? $answer['estado']['descripcion'] ?? 'Persona no encontrada');

            return ['error' => $error, 'transient' => self::looksTransient($error), 'debug' => var_dump($response)];
        }

        return $data['resultado'];
    }

    /**
     * Whether a failed lookup is worth trying again later: connection problems,
     * 5xx/429, or a NOK such as "Intermitencia con SRCEI ..., volver a intentar más tarde".
     */
    public static function isTransientError(array $result): bool
    {
        return isset($result['error']) && !empty($result['transient']);
        // $detail = is_array($data)? ($data['fault']['faultstring'] ?? $data['mensaje'] ?? $data['message'] ?? ''): '';
        // ($detail !== '' ? ': ' . mb_substr((string) $detail, 0, 300) : '');    
    }

    private static function looksTransient(string $message): bool
    {
        return (bool) preg_match('/intermitencia|intentar m[aá]s tarde|intente m[aá]s tarde|no disponible|timeout|tiempo de espera/iu', $message);
    }

    /** Whether the answer carries the fechaDefuncion field at all (filled or not). */
    public static function hasDeathDateField(array $person): bool
    {
        return array_key_exists('fechaDefuncion', $person);
    }

    /** The death date (Y-m-d) in an answer, or null. API Personas sends dd/mm/yyyy. */
    public static function deathDate(array $person): ?string
    {
        $value = trim((string) ($person['fechaDefuncion'] ?? ''));
        if ($value === '') {
            return null;
        }

        try {
            $date = preg_match('/^\d{2}\/\d{2}\/\d{4}/', $value)
                ? Carbon::createFromFormat('!d/m/Y', substr($value, 0, 10))
                : Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }

        return $date && $date->year > 1900 && $date->lte(Carbon::now()) ? $date->format('Y-m-d') : null;
    }

    /** Calculate Chilean RUN check digit (modulus 11). */
    public static function dv(int $run): string
    {
        $s = 1;
        for ($m = 0; $run !== 0; $run = intdiv($run, 10)) {
            $s = ($s + $run % 10 * (9 - $m++ % 6)) % 11;
        }

        return $s ? (string) ($s - 1) : 'K';
    }

    /** A valid access token (cached). */
    public function token(): string
    {
        return Cache::get(self::CACHE_KEY) ?? $this->requestToken()['access_token'];
    }

    /**
     * Ask the token endpoint for a new token and cache it. Returns the raw
     * response (access_token, token_type, expires_in).
     */
    public function requestToken(): array
    {

        if (
            !filled(config('services.api_personas.url'))
            || !filled(config('services.api_personas.key'))
            || !filled(config('services.api_personas.secret'))
        ) {
            throw new RuntimeException('API Personas no está configurada (API_PERSONAS_*)');
        }
        $url = $this->baseUrl . '/oauth/token';
        $response = Http::asForm()
            ->timeout((int) config('services.api_personas.timeout', 15))
            ->withBasicAuth(config('services.api_personas.key'), config('services.api_personas.secret'))
            ->post($url, ['grant_type' => 'client_credentials']);

        $data = $response->json();
        if (!$response->successful() || empty($data['access_token'])) {
            throw new RuntimeException('API Personas token rechazado (HTTP ' . $response->status() . '): '
                . mb_substr((string) $response->body(), 0, 300));
        }

        $ttl = max(60, (int) ($data['expires_in'] ?? 3600) - 60);
        Cache::put(self::CACHE_KEY, $data['access_token'], $ttl);

        return $data;
    }

    private function get(string $path, array $query): Response
    {
        try {
            return Http::withToken($this->token())
                ->acceptJson()
                ->timeout((int) config('services.api_personas.timeout', 15))
                ->retry(2, 500, fn($e) => $e instanceof ConnectionException)
                ->get(rtrim((string) config('services.api_personas.url'), '/') . $path, $query);
        } catch (RequestException $e) {
            return $e->response;
        }
    }
}
