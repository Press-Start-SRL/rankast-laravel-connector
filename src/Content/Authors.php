<?php

namespace Rankast\Connector\Content;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Rankast\Connector\RankastException;

/**
 * Chi firma gli articoli. Rankast chiede la lista, il cliente scegle in
 * Rankast chi firma, e da quel momento manda quello "username": se non
 * esiste più, l'articolo si ferma invece di uscire firmato da un altro.
 */
class Authors
{
    public function __construct(private readonly Mapping $mapping) {}

    public function available(): bool
    {
        return $this->mapping->hasAuthors();
    }

    /** @return list<array{id: int|string, username: string, display_name: string}> */
    public function all(): array
    {
        if (! $this->available()) {
            return [];
        }

        return $this->query()
            ->limit($this->mapping->authorLimit())
            ->get()
            ->map(fn (Model $user) => $this->describe($user))
            ->values()
            ->all();
    }

    public function find(string $username): ?Model
    {
        if (! $this->available() || $username === '') {
            return null;
        }

        return $this->query()->where($this->mapping->authorUsernameField(), $username)->first();
    }

    public function findOrFail(string $username): Model
    {
        $user = $this->find($username);

        if (! $user) {
            throw RankastException::invalid(
                'rankast_unknown_author',
                "L'autore \"{$username}\" non esiste su questo sito o non può scrivere articoli.",
            );
        }

        return $user;
    }

    public function findByKey(mixed $key): ?Model
    {
        $model = $this->mapping->authorModel();

        if (! $model || $key === null || $key === '') {
            return null;
        }

        return $model::query()->find($key);
    }

    /**
     * L'utente dell'abbinamento, cercato per username o per id: è l'autore
     * di ripiego e quello con cui gira la richiesta.
     */
    public function resolve(mixed $reference): ?Model
    {
        if ($reference === null || $reference === '') {
            return null;
        }

        return $this->find((string) $reference) ?? $this->findByKey($reference);
    }

    /** @return array{id: int|string, username: string, display_name: string} */
    public function describe(Model $user): array
    {
        $username = (string) ($user->{$this->mapping->authorUsernameField()} ?? $user->getKey());
        $name = (string) ($user->{$this->mapping->authorNameField()} ?? '');

        return [
            'id' => $user->getKey(),
            'username' => $username,
            'display_name' => $name !== '' ? $name : $username,
        ];
    }

    private function query(): Builder
    {
        $model = $this->mapping->authorModel();
        $query = $model::query();

        if ($scope = $this->mapping->authorScope()) {
            // Scope locale del modello del cliente: è lui a decidere chi può
            // scrivere, non noi.
            $query->{$scope}();
        }

        foreach ($this->mapping->authorFilter() as $column => $value) {
            is_array($value) ? $query->whereIn($column, $value) : $query->where($column, $value);
        }

        return $query;
    }
}
