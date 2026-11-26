<?php

namespace Rankast\Connector\Tests\Feature;

use Rankast\Connector\Pairing;
use Rankast\Connector\Store;
use Rankast\Connector\Tests\Fixtures\User;
use Rankast\Connector\Tests\TestCase;

/**
 * L'abbinamento: il codice monouso che si scambia col token, come negli
 * altri connector. Il token non passa mai dal browser e nel database resta
 * solo il suo HMAC.
 */
class PairingTest extends TestCase
{
    public function test_il_codice_si_scambia_col_token_una_volta_sola(): void
    {
        User::create(['name' => 'Redazione', 'email' => 'redazione@blog.test']);
        $code = app(Pairing::class)->newCode('redazione@blog.test')['code'];

        $response = $this->postJson('/rankast/v1/pair', ['code' => $code, 'platform' => 'rankast', 'callback_site_id' => 12]);

        $response->assertOk()
            ->assertJsonPath('site_url', 'https://blog.test')
            ->assertJsonPath('connector_url', 'https://blog.test/rankast/v1')
            ->assertJsonPath('user.username', 'redazione@blog.test');

        $token = $response->json('token');
        $this->assertSame(64, strlen($token));

        // Nel database solo l'impronta, non il token.
        $stored = (string) app(Store::class)->get('state', 'token_hash');
        $this->assertNotSame($token, $stored);
        $this->assertSame(hash_hmac('sha256', $token, config('app.key')), $stored);

        // Secondo tentativo con lo stesso codice: consumato.
        $this->postJson('/rankast/v1/pair', ['code' => $code])
            ->assertStatus(400)
            ->assertJsonPath('code', 'rankast_invalid_code');
    }

    public function test_un_codice_inventato_non_abbina_e_i_tentativi_sono_contati(): void
    {
        app(Pairing::class)->newCode(null);

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/rankast/v1/pair', ['code' => 'ABCD-EFGH-JKLM'])->assertStatus(400);
        }

        $this->postJson('/rankast/v1/pair', ['code' => 'ABCD-EFGH-JKLM'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'rankast_rate_limited');
    }

    public function test_senza_token_non_si_entra(): void
    {
        $this->world();

        $this->getJson('/rankast/v1/diagnostics')
            ->assertStatus(401)
            ->assertJsonPath('code', 'rankast_unauthorized');

        $this->getJson('/rankast/v1/diagnostics', ['X-Rankast-Token' => str_repeat('a', 64)])
            ->assertStatus(401)
            ->assertJsonPath('code', 'rankast_unauthorized');

        $this->getJson('/rankast/v1/diagnostics', $this->headers())->assertOk();
    }

    public function test_un_sito_non_abbinato_lo_dice(): void
    {
        $this->getJson('/rankast/v1/diagnostics', ['X-Rankast-Token' => 'qualsiasi'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'rankast_not_paired');
    }

    public function test_lo_scollegamento_cancella_il_token(): void
    {
        $this->world();

        $this->postJson('/rankast/v1/disconnect', [], $this->headers())->assertOk()->assertJson(['ok' => true]);

        $this->assertFalse(app(Pairing::class)->isPaired());
        $this->getJson('/rankast/v1/diagnostics', $this->headers())->assertStatus(401);
    }

    public function test_il_token_si_puo_mandare_nel_corpo_quando_il_proxy_toglie_gli_header(): void
    {
        $this->world();

        $this->postJson('/rankast/v1/probe', ['rankast_token' => $this->token])->assertOk();
    }
}
