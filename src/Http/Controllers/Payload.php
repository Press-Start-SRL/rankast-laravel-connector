<?php

namespace Rankast\Connector\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Rankast\Connector\RankastException;

/**
 * La validazione di Laravel, ma con la risposta nel formato che Rankast
 * legge ({code, message}) invece di quella del framework: dall'altra parte
 * c'è una macchina, e un messaggio che non sa leggere diventa "errore
 * sconosciuto" nel registro del cliente.
 */
class Payload
{
    public static function validated(Request $request, array $rules): array
    {
        try {
            return $request->validate($rules);
        } catch (ValidationException $e) {
            throw RankastException::invalid(
                'rankast_invalid_payload',
                (string) collect($e->errors())->flatten()->first(),
            );
        }
    }
}
