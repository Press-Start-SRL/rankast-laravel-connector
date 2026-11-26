<?php

namespace Rankast\Connector;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo scaffale del connector: una tabella (scope, k, v) e nient'altro.
 *
 * Gli scope: `state` (token, utente abbinato, codice in corso), `ref`
 * (riferimento Rankast → id del record), `media` (indirizzo d'origine →
 * file scaricato), `fail` (tentativi di abbinamento falliti per IP).
 *
 * Non nei file di configurazione: `config:cache` li congela, e un token
 * arrivato dopo sparirebbe.
 */
class Store
{
    public function __construct(
        private readonly string $table,
        private readonly ?string $connection = null,
    ) {}

    public function get(string $scope, string $key, mixed $default = null): mixed
    {
        $value = $this->query()->where('scope', $scope)->where('k', $key)->value('v');

        return $value === null ? $default : $value;
    }

    public function set(string $scope, string $key, mixed $value): void
    {
        $this->query()->upsert(
            [['scope' => $scope, 'k' => $key, 'v' => (string) $value, 'updated_at' => now()]],
            ['scope', 'k'],
            ['v', 'updated_at'],
        );
    }

    public function forget(string $scope, string $key): void
    {
        $this->query()->where('scope', $scope)->where('k', $key)->delete();
    }

    /** Legge e cancella: se due richieste arrivano insieme, una sola trova qualcosa. */
    public function consume(string $scope, string $key): ?string
    {
        return $this->connection()->transaction(function () use ($scope, $key) {
            $row = $this->query()->where('scope', $scope)->where('k', $key)->lockForUpdate()->first();

            if (! $row) {
                return null;
            }

            $this->query()->where('scope', $scope)->where('k', $key)->delete();

            return (string) $row->v;
        });
    }

    public function flush(string $scope): void
    {
        $this->query()->where('scope', $scope)->delete();
    }

    public function count(string $scope): int
    {
        return $this->query()->where('scope', $scope)->count();
    }

    private function query(): Builder
    {
        return $this->connection()->table($this->table);
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
