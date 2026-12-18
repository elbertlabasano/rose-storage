<?php

namespace App\Http\Middleware;

use App\Models\PersonalAccessToken;
use App\Support\BrowserOrigin;
use Fruitcake\Cors\CorsService;
use Illuminate\Http\Middleware\HandleCors;

class TokenCors extends HandleCors
{
    public function handle($request, \Closure $next)
    {
        if (! $request->is('api/*')) {
            return parent::handle($request, $next);
        }
        $options = config('cors');
        $cors = new CorsService($options);
        $rawOrigin = (string) $request->header('Origin', '');
        $origin = BrowserOrigin::normalize($rawOrigin);
        if ($origin !== null && $cors->isPreflightRequest($request)) {
            // Preflights carry no bearer token. They authorize no data access;
            // the actual request must pass token, ability, and origin checks.
            $cors->setOptions(array_replace($options, [
                'allowed_origins' => [$rawOrigin], 'allowed_origins_patterns' => [],
                'supports_credentials' => false,
            ]));
            $response = $cors->handlePreflightRequest($request);
            $cors->varyHeader($response, 'Origin');
            $cors->varyHeader($response, 'Access-Control-Request-Method');

            return $response;
        }
        $response = $next($request);
        $token = $request->user()?->currentAccessToken();
        if ($origin !== null && $token instanceof PersonalAccessToken
            && in_array($origin, $token->allowed_origins ?? [], true)) {
            $cors->setOptions(array_replace($options, [
                'allowed_origins' => [$rawOrigin], 'allowed_origins_patterns' => [],
                'supports_credentials' => false,
            ]));
        }

        $response = $cors->addActualRequestHeaders($response, $request);
        $cors->varyHeader($response, 'Origin');

        return $response;
    }
}
