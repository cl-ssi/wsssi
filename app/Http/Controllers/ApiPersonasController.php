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
    public function show(string $run, string $dv): JsonResponse
    {
        try {
            $service = new ApiPersonasService();
            $result = $service->find($run, $dv);
            $debug = var_dump($result);

            if (isset($result['error'])) {

                $status = ApiPersonasService::isTransientError($result)
                    ? Response::HTTP_SERVICE_UNAVAILABLE
                    : Response::HTTP_BAD_REQUEST;

                return response()->json([
                    'message' => $result['error'],
                    'transient' => !empty($result['transient']),
                    'debug' => $result['debug'],
                ], $status);
            }

            return response()->json($result, Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('Error en ApiPersonasController@show', [
                'run' => $run,
                'message' => $th->getMessage(),
                'code' => $th->getCode(),
                'line' => $th->getLine(),
            ]);

            return response()->json([
                'message' => $th->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
