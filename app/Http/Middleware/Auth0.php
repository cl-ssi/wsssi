<?php

namespace App\Http\Middleware;

use Closure;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Response;


class Auth0
{
    /**
     * Run the request filter.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        if ($request->bearerToken() != config('auth.token')) {
            if (env('APP_DEBUG')) {
                return response()->json([
                    'message' => 'No es valido el token',
                    'request' => $request,
                ], Response::HTTP_INTERNAL_SERVER_ERROR);
            } else {
                abort(403);
            }
        }

        return $next($request);
    }

}