<?php

namespace Rankast\Connector\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Rankast\Connector\Tests\Fixtures\Category;
use Rankast\Connector\Tests\Fixtures\Post;
use Rankast\Connector\Tests\Fixtures\Tag;
use Rankast\Connector\Tests\Fixtures\User;
use Rankast\Connector\Tests\TestCase;

/**
 * La pubblicazione su un blog Laravel qualsiasi: idempotente sul
 * riferimento, categoria e autore controllati, immagini portate dentro al
 * sito.
 */
class PublishTest extends TestCase
{
    private function articolo(array $override = []): array
    {
        return array_merge([
            'ref' => 'draft-381',
            'title' => 'Backup di WordPress: la guida',
            'slug' => 'backup-wordpress',
            'content' => '<p>HTML già pronto</p>',
            'excerpt' => 'Testo breve',
            'status' => 'publish',
            'author' => 'redazione@blog.test',
            'categories' => [1],
            'tags' => ['WordPress', 'Backup'],
            'meta_description' => 'Come si fa il backup.',
        ], $override);
    }

    public function test_pubblica_e_ripubblicare_aggiorna_lo_stesso_articolo(): void
    {
        [$user, $category] = $this->world();

        $response = $this->postJson('/rankast/v1/posts', $this->articolo(), $this->headers());

        $response->assertCreated()
            ->assertJsonPath('ref', 'draft-381')
            ->assertJsonPath('status', 'publish')
            ->assertJsonPath('created', true)
            ->assertJsonPath('url', 'https://blog.test/blog/backup-wordpress');

        $id = $response->json('id');
        $post = Post::findOrFail($id);

        $this->assertSame('Backup di WordPress: la guida', $post->title);
        $this->assertSame('<p>HTML già pronto</p>', $post->body);
        $this->assertSame('Come si fa il backup.', $post->meta_description);
        $this->assertSame($user->id, $post->user_id);
        $this->assertNotNull($post->published_at);
        $this->assertSame([$category->id], $post->categories->pluck('id')->all());
        $this->assertSame(['Backup', 'WordPress'], $post->tags->pluck('name')->sort()->values()->all());

        // Stesso riferimento: aggiorna, non duplica.
        $this->postJson('/rankast/v1/posts', $this->articolo(['title' => 'Titolo corretto']), $this->headers())
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('created', false);

        $this->assertSame(1, Post::count());
        $this->assertSame('Titolo corretto', Post::findOrFail($id)->title);
        $this->assertSame(2, Tag::count());
    }

    public function test_il_riferimento_si_ritrova_e_quando_non_c_e_risponde_404(): void
    {
        $this->world();

        $this->getJson('/rankast/v1/posts/by-ref/draft-381', $this->headers())
            ->assertStatus(404)
            ->assertJsonPath('code', 'rankast_not_found');

        $id = $this->postJson('/rankast/v1/posts', $this->articolo(), $this->headers())->json('id');

        $this->getJson('/rankast/v1/posts/by-ref/draft-381', $this->headers())
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('status', 'publish');
    }

    public function test_un_autore_che_non_esiste_ferma_l_articolo(): void
    {
        $this->world();

        $this->postJson('/rankast/v1/posts', $this->articolo(['author' => 'nessuno@blog.test']), $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('code', 'rankast_unknown_author');

        $this->assertSame(0, Post::count());
    }

    public function test_una_categoria_che_non_esiste_o_assente_ferma_l_articolo(): void
    {
        $this->world();

        $this->postJson('/rankast/v1/posts', $this->articolo(['categories' => [999]]), $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('code', 'rankast_unknown_category');

        $this->postJson('/rankast/v1/posts', $this->articolo(['categories' => []]), $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('code', 'rankast_unknown_category');

        $this->assertSame(0, Post::count());
    }

    public function test_la_bozza_resta_bozza_e_il_programmato_usa_la_data(): void
    {
        $this->world();

        $this->postJson('/rankast/v1/posts', $this->articolo(['status' => 'draft']), $this->headers())
            ->assertCreated()
            ->assertJsonPath('status', 'draft');

        $this->assertNull(Post::sole()->published_at);

        $domani = now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z');

        $this->postJson('/rankast/v1/posts', $this->articolo(['status' => 'future', 'date_gmt' => $domani]), $this->headers())
            ->assertOk()
            ->assertJsonPath('status', 'future');

        $this->assertTrue(Post::sole()->published_at->isFuture());
    }

    /**
     * Eloquent salva le cifre dell'istante che gli si dà: su un'app con un
     * fuso suo, una data UTC scritta così com'è uscirebbe un'ora prima.
     */
    public function test_la_data_programmata_rispetta_il_fuso_dell_applicazione(): void
    {
        config()->set('app.timezone', 'Europe/Rome');
        date_default_timezone_set('Europe/Rome');
        $this->world();

        $quando = now()->addDay()->startOfHour();

        $this->postJson('/rankast/v1/posts', $this->articolo([
            'status' => 'future',
            'date_gmt' => $quando->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ]), $this->headers())->assertCreated();

        // Lo stesso istante, letto con l'ora locale dell'applicazione.
        $this->assertSame($quando->format('Y-m-d H:i:s'), Post::sole()->published_at->format('Y-m-d H:i:s'));
    }

    public function test_una_data_passata_non_e_un_programmato(): void
    {
        $this->world();

        $this->postJson('/rankast/v1/posts', $this->articolo([
            'status' => 'future',
            'date_gmt' => now()->subDay()->utc()->format('Y-m-d\TH:i:s\Z'),
        ]), $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('code', 'rankast_bad_date');
    }

    public function test_due_articoli_con_lo_stesso_slug_non_si_pestano(): void
    {
        $this->world();

        $this->postJson('/rankast/v1/posts', $this->articolo(), $this->headers())->assertCreated();
        $this->postJson('/rankast/v1/posts', $this->articolo(['ref' => 'draft-382']), $this->headers())->assertCreated();

        $this->assertSame(['backup-wordpress', 'backup-wordpress-2'], Post::orderBy('id')->pluck('slug')->all());
    }

    public function test_la_copertina_viene_scaricata_dentro_al_sito_una_volta_sola(): void
    {
        $this->world();
        Storage::fake('public');

        $pixel = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');

        Http::fake(['*' => Http::response($pixel, 200, ['Content-Type' => 'image/png'])]);

        $this->postJson('/rankast/v1/posts', $this->articolo([
            'featured_image' => ['url' => 'https://app.rankast.ai/media/cover.png', 'alt' => 'Copertina'],
        ]), $this->headers())->assertCreated();

        $cover = Post::sole()->featured_image;
        $this->assertStringContainsString('/storage/rankast/cover-', $cover);
        Storage::disk('public')->assertExists('rankast/'.basename($cover));

        // Ripubblicata: stesso indirizzo, stesso file, nessuna seconda copia.
        $this->postJson('/rankast/v1/posts', $this->articolo([
            'featured_image' => ['url' => 'https://app.rankast.ai/media/cover.png', 'alt' => 'Copertina'],
        ]), $this->headers())->assertOk();

        $this->assertCount(1, Storage::disk('public')->files('rankast'));
    }

    public function test_le_immagini_di_rankast_dentro_l_articolo_diventano_immagini_del_sito(): void
    {
        $this->world();
        Storage::fake('public');

        $pixel = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
        Http::fake(['*' => Http::response($pixel, 200, ['Content-Type' => 'image/png'])]);

        $html = '<p>uno</p><img src="https://app.rankast.ai/media/figura.png" alt="x">'
            .'<img src="https://cdn.altrui.it/loro.png" alt="y">';

        $this->postJson('/rankast/v1/posts', $this->articolo(['content' => $html]), $this->headers())->assertCreated();

        $body = Post::sole()->body;
        $this->assertStringNotContainsString('app.rankast.ai', $body);
        $this->assertStringContainsString('/storage/rankast/figura-', $body);
        // Le immagini di terzi si lasciano dove sono: non sono nostre da copiare.
        $this->assertStringContainsString('https://cdn.altrui.it/loro.png', $body);
    }

    public function test_la_sonda_scrive_e_cancella_senza_lasciare_residui(): void
    {
        $this->world();

        $response = $this->postJson('/rankast/v1/probe', [], $this->headers());

        $response->assertOk()->assertJsonPath('ok', true)->assertJsonPath('deleted', true);
        $this->assertNotNull($response->json('created_id'));
        $this->assertSame(0, Post::count());
    }

    public function test_le_categorie_e_gli_autori_si_leggono_e_una_categoria_si_crea(): void
    {
        [$user, $category] = $this->world();
        User::create(['name' => 'Direttore', 'email' => 'direttore@blog.test']);

        $this->getJson('/rankast/v1/categories', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Sicurezza WordPress')
            ->assertJsonPath('data.0.slug', 'sicurezza-wordpress');

        $this->getJson('/rankast/v1/authors', $this->headers())
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.username', 'redazione@blog.test');

        $this->postJson('/rankast/v1/categories', ['name' => 'Backup'], $this->headers())
            ->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('slug', 'backup');

        // Stesso nome: la stessa categoria, non una seconda.
        $this->postJson('/rankast/v1/categories', ['name' => 'Backup'], $this->headers())
            ->assertOk()
            ->assertJsonPath('created', false);

        $this->assertSame(2, Category::count());
    }

    public function test_gli_ultimi_articoli_si_leggono_col_loro_indirizzo(): void
    {
        $this->world();
        $this->postJson('/rankast/v1/posts', $this->articolo(), $this->headers())->assertCreated();

        $this->getJson('/rankast/v1/recent?limit=5', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.0.titolo', 'Backup di WordPress: la guida')
            ->assertJsonPath('data.0.url', 'https://blog.test/blog/backup-wordpress')
            ->assertJsonPath('data.0.meta_description', 'Come si fa il backup.');
    }

    public function test_senza_autori_configurati_pubblica_comunque(): void
    {
        config()->set('rankast.authors.model', false);
        $this->world();

        $this->postJson('/rankast/v1/posts', $this->articolo(['author' => null]), $this->headers())
            ->assertCreated();

        $this->assertNull(Post::sole()->user_id);
    }
}
