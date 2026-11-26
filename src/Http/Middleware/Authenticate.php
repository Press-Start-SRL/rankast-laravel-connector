<?php

namespace Rankast\Connector\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Rankast\Connector\Pairing;
use Rankast\Connector\RankastException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Riconosce le richieste di Rankast.
 *
 * Header `X-Rankast-Token`, mai `Authorization`: su molti hosting in CGI
 * quell'header non arriva fino a PHP. Il ripiego è il campo
 * `rankast_token` nel corpo, per i proxy che tolgono gli header custom.
 *
 * Da qui in poi la richiesta gira come l'utente dell'abbinamento: observer,
 * policy ed eventi dell'applicazione vedono una persona vera.
 */
class Authenticate
{
    public function __construct(private readonly Pairing $pairing) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->header('X-Rankast-Token') ?: $request->input('rankast_token');

        if (! $this->pairing->matches(is_string($token) ? $token : null)) {
            throw RankastException::unauthorized();
        }

        $user = $this->pairing->user();

        if ($user instanceof Authenticatable) {
            Auth::setUser($user);
        }

        return $next($request);
    }
}
