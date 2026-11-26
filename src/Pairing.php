<?php

namespace Rankast\Connector;

use Illuminate\Database\Eloquent\Model;
use Rankast\Connector\Content\Authors;
use Rankast\Connector\Content\Mapping;
use Rankast\Connector\Support\Secret;

/**
 * Abbinamento del sito a Rankast.
 *
 * WordPress e Joomla hanno un pannello dove premere un bottone; Laravel no,
 * quindi il codice monouso lo genera `php artisan rankast:pair`. Da lì in
 * poi il giro è identico agli altri connector: il codice vale dieci minuti,
 * si consuma al primo uso e si scambia server-to-server con un token che
 * non passa mai dal browser.
 *
 * Del token resta solo un HMAC. L'utente a cui l'abbinamento è legato è
 * l'autore di ripiego ed è l'utente che il connector "diventa" mentre
 * scrive, così observer, policy ed eventi dell'applicazione vedono una
 * persona e non un ospite.
 */
class Pairing
{
    public const MAX_FAILURES = 10;

    public const FAIL_WINDOW = 3600;

    public function __construct(
        private readonly Store $store,
        private readonly Mapping $mapping,
        private readonly Authors $authors,
    ) {}

    public function isPaired(): bool
    {
        return $this->store->get('state', 'token_hash') !== null;
    }

    public function pairedAt(): ?int
    {
        $at = $this->store->get('state', 'paired_at');

        return $at === null ? null : (int) $at;
    }

    /** L'utente dell'abbinamento, o quello configurato, o nessuno. */
    public function user(): ?Model
    {
        $stored = $this->store->get('state', 'user');

        return $this->authors->resolve($stored)
            ?? $this->authors->resolve($this->mapping->config('pairing.user'));
    }

    /**
     * Un codice nuovo, che sostituisce l'eventuale precedente.
     *
     * @return array{code: string, expires: int, user: ?array{id: int|string, username: string, display_name: string}}
     */
    public function newCode(mixed $userReference = null): array
    {
        $code = Secret::code();
        $ttl = (int) $this->mapping->config('pairing.ttl', 600);
        $expires = time() + $ttl;

        $user = $this->authors->resolve($userReference ?? $this->mapping->config('pairing.user'));

        $this->store->set('state', 'pair_hash', Secret::hash($code));
        $this->store->set('state', 'pair_expires', $expires);
        $this->store->set('state', 'pair_user', $user ? $this->username($user) : '');

        return [
            'code' => $code,
            'expires' => $expires,
            'user' => $user ? $this->authors->describe($user) : null,
        ];
    }

    /**
     * Scambia il codice col token. Il codice si consuma al primo uso, anche
     * se poi Rankast non arriva in fondo: meglio rigenerarlo che lasciarne
     * uno valido in giro.
     *
     * @return array{token: string, user: ?array{id: int|string, username: string, display_name: string}}
     */
    public function exchange(mixed $rawCode, string $ip, mixed $callbackSiteId = null): array
    {
        if ($this->rateLimited($ip)) {
            throw new RankastException('rankast_rate_limited', 'Troppi tentativi di abbinamento falliti. Riprova fra un\'ora.', 429);
        }

        $invalid = new RankastException(
            'rankast_invalid_code',
            'Codice di abbinamento non valido, scaduto o già usato. Generane uno nuovo con "php artisan rankast:pair".',
            400,
        );

        $code = Secret::normalizeCode($rawCode);
        $expires = (int) $this->store->get('state', 'pair_expires', 0);
        $stored = $this->store->get('state', 'pair_hash');

        if ($code === null || ! is_string($stored) || $expires <= time() || ! Secret::equals($stored, Secret::hash($code))) {
            $this->registerFailure($ip);

            throw $invalid;
        }

        // Consumato: se un'altra richiesta è arrivata prima, qui non c'è più nulla.
        if ($this->store->consume('state', 'pair_hash') === null) {
            $this->registerFailure($ip);

            throw $invalid;
        }

        $username = (string) $this->store->get('state', 'pair_user', '');
        $user = $this->authors->resolve($username !== '' ? $username : $this->mapping->config('pairing.user'));

        $this->store->forget('state', 'pair_expires');
        $this->store->forget('state', 'pair_user');

        $token = Secret::token();

        $this->store->set('state', 'token_hash', Secret::hash($token));
        $this->store->set('state', 'paired_at', time());
        $this->store->set('state', 'site_id', (string) ($callbackSiteId ?? ''));

        if ($user) {
            $this->store->set('state', 'user', $this->username($user));
        } else {
            $this->store->forget('state', 'user');
        }

        return [
            'token' => $token,
            'user' => $user ? $this->authors->describe($user) : null,
        ];
    }

    /** Riconosce il token di una richiesta. */
    public function matches(?string $token): bool
    {
        $stored = $this->store->get('state', 'token_hash');

        if (! is_string($stored)) {
            throw RankastException::notPaired();
        }

        $token = is_string($token) ? trim($token) : '';

        return $token !== '' && Secret::equals($stored, Secret::hash($token));
    }

    /** Scollega: il sito resta installato ma non risponde più a Rankast. */
    public function disconnect(): void
    {
        foreach (['token_hash', 'paired_at', 'site_id', 'user', 'pair_hash', 'pair_expires', 'pair_user'] as $key) {
            $this->store->forget('state', $key);
        }
    }

    private function username(Model $user): string
    {
        return $this->authors->describe($user)['username'];
    }

    private function rateLimited(string $ip): bool
    {
        $data = json_decode((string) $this->store->get('fail', md5($ip), '{}'), true);

        return is_array($data)
            && isset($data['count'], $data['start'])
            && (int) $data['count'] >= self::MAX_FAILURES
            && ((int) $data['start'] + self::FAIL_WINDOW) > time();
    }

    private function registerFailure(string $ip): void
    {
        $data = json_decode((string) $this->store->get('fail', md5($ip), '{}'), true);
        $now = time();

        if (! is_array($data) || ! isset($data['count'], $data['start']) || ((int) $data['start'] + self::FAIL_WINDOW) <= $now) {
            $data = ['count' => 0, 'start' => $now];
        }

        $data['count'] = (int) $data['count'] + 1;

        $this->store->set('fail', md5($ip), json_encode($data));
    }
}
