<?php

namespace App\Http\Controllers;

use App\Services\ApiPersonasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class ApiPersonasController extends Controller
{
    /**
     * Consulta datos básicos por RUN en MINSAL API Personas.
     *
     * @param  string  $run
     * @param  string  $dv
     * @return JsonResponse
     */
    public function find(string $run, string $dv, string $route): JsonResponse
    {
        $find = match ($route) {
            'v4' => 'findV4',
            'v2' => 'findV2',
            'v2prevision' => 'findV2HealthInsurance',
            default => 'findV4',
        };
        // $find .= '()';
        // dd($find);

        try {
            $service = new ApiPersonasService($run, $dv);
            $result = $service->$find();
            $debug = var_dump($result);

            if (isset($result['error'])) {

                $status = ApiPersonasService::isTransientError($result)
                    ? Response::HTTP_SERVICE_UNAVAILABLE
                    : Response::HTTP_BAD_REQUEST;

                return response()->json([
                    'message' => $result['error'],
                    'transient' => !empty($result['transient']),
                    'debug' => $debug,
                ], $status);
            }

            return response()->json($result->json(), $result->status());
        } catch (\Throwable $th) {
            Log::error('Error en ApiPersonasController@show', [
                'run' => $run,
                'message' => $th->getMessage(),
                'code' => $th->getCode(),
                'line' => $th->getLine(),
            ]);

            return response()->json([
                'message' => $th->getMessage(),
                'route' => $route,
                'find' => $find
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function v4(string $run, string $dv): JsonResponse
    {
        return $this->find($run, $dv, 'v4');
    }
    public function v2(string $run, string $dv): JsonResponse
    {
        return $this->find($run, $dv, 'v2');
    }
    public function v2Prevision(string $run, string $dv): JsonResponse
    {
        return $this->find($run, $dv, 'prevision');
    }

}
