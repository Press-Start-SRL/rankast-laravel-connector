<?php

namespace Rankast\Connector\Http\Controllers;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Rankast\Connector\Content\Mapping;
use Rankast\Connector\Diagnostics;
use Rankast\Connector\Pairing;

/**
 * Chiusura dell'abbinamento: l'unica rotta pubblica del connector, validata
 * dal codice monouso generato da `php artisan rankast:pair`.
 */
class PairController
{
    public function __construct(
        private readonly Pairing $pairing,
        private readonly Mapping $mapping,
    ) {}

    /**
     * La base delle rotte del connector, costruita su APP_URL e non
     * sull'indirizzo della richiesta: dietro a un proxy url() darebbe
     * l'indirizzo interno, e Rankast poi chiamerebbe quello.
     */
    public static function connectorUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/'
            .trim((string) config('rankast.route.prefix', 'rankast/v1'), '/');
    }

    public function __invoke(Request $request): JsonResponse
    {
        $data = Payload::validated($request, [
            'code' => ['required', 'string', 'max:32'],
            'platform' => ['nullable', 'string', 'max:32'],
            'callback_site_id' => ['nullable'],
        ]);

        $pair = $this->pairing->exchange(
            $data['code'],
            (string) $request->ip(),
            $data['callback_site_id'] ?? null,
        );

        return response()->json([
            'token' => $pair['token'],
            'site_url' => rtrim((string) config('app.url'), '/'),
            // Il prefisso delle rotte è configurabile: Rankast se lo segna
            // adesso, così non deve indovinarlo a ogni pubblicazione.
            'connector_url' => self::connectorUrl(),
            'user' => $pair['user'],
            'connector_version' => Diagnostics::VERSION,
            'laravel_version' => Application::VERSION,
            'php_version' => PHP_VERSION,
            'model' => $this->mapping->configuredModel(),
        ]);
    }
}
