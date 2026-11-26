<?php

namespace Rankast\Connector;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Un errore che Rankast sa leggere: codice snake_case, messaggio in
 * italiano, stato HTTP giusto. Si rende da sé, così non serve registrare
 * niente nel gestore delle eccezioni dell'applicazione che ci ospita.
 */
class RankastException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public static function unauthorized(): self
    {
        return new self('rankast_unauthorized', 'Token Rankast mancante o non valido.', 401);
    }

    public static function notPaired(): self
    {
        return new self('rankast_not_paired', 'Questa applicazione non è collegata a Rankast: esegui "php artisan rankast:pair".', 401);
    }

    public static function notFound(string $message): self
    {
        return new self('rankast_not_found', $message, 404);
    }

    public static function invalid(string $code, string $message): self
    {
        return new self($code, $message, 422);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage()], $this->status);
    }
}
