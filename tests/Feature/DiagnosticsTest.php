<?php

namespace Rankast\Connector\Tests\Feature;

use Rankast\Connector\Tests\TestCase;

/**
 * La diagnosi: quello che Rankast legge prima di pubblicare, e con cui
 * dice al cliente cosa manca sul suo sito.
 */
class DiagnosticsTest extends TestCase
{
    public function test_la_diagnosi_racconta_il_sito_senza_dire_segreti(): void
    {
        $this->world();

        $response = $this->getJson('/rankast/v1/diagnostics', $this->headers())->assertOk();

        $response->assertJsonPath('site_url', 'https://blog.test')
            ->assertJsonPath('mapping.ok', true)
            ->assertJsonPath('mapping.problems', [])
            ->assertJsonPath('mapping.fields.title', 'title')
            ->assertJsonPath('mapping.status.strategy', 'published_at')
            ->assertJsonPath('user.username', 'redazione@blog.test')
            ->assertJsonPath('user.can.create', true)
            ->assertJsonPath('user.can.publish', true)
            ->assertJsonPath('capabilities.categories', true)
            ->assertJsonPath('capabilities.authors', true)
            ->assertJsonPath('capabilities.tags', true)
            ->assertJsonPath('capabilities.scheduling', true)
            ->assertJsonPath('categories.0.name', 'Sicurezza WordPress')
            ->assertJsonPath('authors.0.username', 'redazione@blog.test')
            ->assertJsonPath('media.writable', true);

        $json = $response->json();
        $this->assertArrayNotHasKey('token', $json);
        $this->assertStringNotContainsString('token_hash', json_encode($json));
        $this->assertNotEmpty($json['connector_version']);
        $this->assertNotEmpty($json['laravel_version']);
    }

    public function test_quello_che_manca_sul_sito_arriva_come_avviso(): void
    {
        config()->set('rankast.content.fields.cover', false);
        config()->set('rankast.content.fields.meta_description', false);
        config()->set('rankast.tags.relation', false);

        $this->world();

        $warnings = $this->getJson('/rankast/v1/diagnostics', $this->headers())
            ->assertOk()
            ->json('mapping.warnings');

        $tutti = implode(' ', $warnings);
        $this->assertStringContainsString('meta description', $tutti);
        $this->assertStringContainsString('copertina', $tutti);
        $this->assertStringContainsString('tag', $tutti);
    }

    public function test_una_mappatura_rotta_si_vede_dalla_diagnosi(): void
    {
        config()->set('rankast.content.fields.title', 'non_esiste');

        $this->world();

        $this->getJson('/rankast/v1/diagnostics', $this->headers())
            ->assertOk()
            ->assertJsonPath('mapping.ok', false);
    }
}
