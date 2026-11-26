<?php

namespace Rankast\Connector\Tests\Feature;

use Rankast\Connector\Content\Mapping;
use Rankast\Connector\Store;
use Rankast\Connector\Tests\Fixtures\Articolo;
use Rankast\Connector\Tests\Fixtures\Category;
use Rankast\Connector\Tests\Fixtures\Post;
use Rankast\Connector\Tests\Fixtures\User;
use Rankast\Connector\Tests\TestCase;

/**
 * La mappatura: il punto dove un connector per Laravel si distingue da uno
 * per WordPress. Qui si prova che un blog con le convenzioni normali si
 * riconosce da sé e che uno con nomi tutti suoi si pubblica configurandolo.
 */
class MappingTest extends TestCase
{
    public function test_un_blog_con_le_convenzioni_normali_si_riconosce_da_se(): void
    {
        $mapping = app(Mapping::class);

        $this->assertSame([
            'title' => 'title',
            'slug' => 'slug',
            'body' => 'body',
            'excerpt' => 'excerpt',
            'meta_description' => 'meta_description',
            'published_at' => 'published_at',
            'author' => 'user_id',
            'cover' => 'featured_image',
            'cover_alt' => null,
            'ref' => null,
        ], $mapping->fields());

        $this->assertSame('published_at', $mapping->statusStrategy());
        $this->assertTrue($mapping->supportsScheduling());
        $this->assertSame('categories', $mapping->categoryRelation());
        $this->assertSame(Category::class, $mapping->categoryModel());
        $this->assertSame('tags', $mapping->tagRelation());
        $this->assertTrue($mapping->hasAuthors());
        $this->assertSame([], $mapping->problems());
    }

    public function test_uno_schema_con_nomi_tutti_suoi_si_pubblica_configurandolo(): void
    {
        config()->set('rankast.content.model', Articolo::class);
        config()->set('rankast.content.fields', [
            'title' => 'headline_txt',
            'slug' => 'url_key',
            'body' => 'copy_html',
            'excerpt' => false,
            'meta_description' => false,
            'published_at' => 'data_uscita',
            'author' => false,
            'cover' => false,
            'cover_alt' => false,
            'ref' => false,
        ]);
        config()->set('rankast.content.status', [
            'strategy' => 'column',
            'column' => 'state_code',
            'values' => ['draft' => 'bozza', 'publish' => 'pubblicato', 'future' => 'programmato'],
        ]);
        config()->set('rankast.content.url', 'https://blog.test/notizie/{slug}');
        config()->set('rankast.categories.model', false);
        config()->set('rankast.tags.relation', false);
        config()->set('rankast.authors.model', false);

        $mapping = app(Mapping::class);
        $this->assertSame([], $mapping->problems());
        $this->assertSame('column', $mapping->statusStrategy());
        $this->assertTrue($mapping->supportsScheduling());
        $this->assertFalse($mapping->hasCategories());

        $this->world();

        $this->postJson('/rankast/v1/posts', [
            'ref' => 'draft-9',
            'title' => 'Una notizia',
            'slug' => 'una-notizia',
            'content' => '<p>Testo</p>',
            'status' => 'publish',
        ], $this->headers())
            ->assertCreated()
            ->assertJsonPath('status', 'publish')
            ->assertJsonPath('url', 'https://blog.test/notizie/una-notizia');

        $articolo = Articolo::sole();
        $this->assertSame('Una notizia', $articolo->headline_txt);
        $this->assertSame('<p>Testo</p>', $articolo->copy_html);
        $this->assertSame('pubblicato', $articolo->state_code);
        $this->assertNotNull($articolo->data_uscita);

        // Il riferimento, senza una colonna dove scriverlo, lo tiene il
        // connector: una ripubblicazione aggiorna lo stesso articolo.
        $this->postJson('/rankast/v1/posts', [
            'ref' => 'draft-9',
            'title' => 'Una notizia corretta',
            'content' => '<p>Testo</p>',
            'status' => 'publish',
        ], $this->headers())->assertOk()->assertJsonPath('id', $articolo->id);

        $this->assertSame(1, Articolo::count());
        $this->assertSame('bozza', (string) config('rankast.content.status.values.draft'));
    }

    public function test_una_colonna_configurata_che_non_esiste_si_dice_subito(): void
    {
        config()->set('rankast.content.fields.body', 'colonna_inventata');

        $problems = app(Mapping::class)->problems();

        $this->assertNotEmpty($problems);
        $this->assertStringContainsString('colonna_inventata', $problems[0]);

        $this->world();

        $this->postJson('/rankast/v1/posts', [
            'ref' => 'draft-1',
            'title' => 'x',
            'content' => '<p>x</p>',
            'status' => 'publish',
            'categories' => [1],
        ], $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('code', 'rankast_mapping_broken');
    }

    public function test_senza_modello_configurato_il_connector_lo_dice_invece_di_rompersi(): void
    {
        config()->set('rankast.content.model', null);

        $problems = app(Mapping::class)->problems();

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('RANKAST_MODEL', $problems[0]);
    }

    public function test_un_app_senza_stati_pubblica_e_basta(): void
    {
        config()->set('rankast.content.fields.published_at', false);
        config()->set('rankast.content.status.strategy', 'none');

        $mapping = app(Mapping::class);
        $this->assertSame([], $mapping->problems());
        $this->assertFalse($mapping->supportsScheduling());

        $this->world();

        $this->postJson('/rankast/v1/posts', [
            'ref' => 'draft-5',
            'title' => 'Senza stati',
            'content' => '<p>x</p>',
            'status' => 'publish',
            'categories' => [1],
        ], $this->headers())->assertCreated()->assertJsonPath('status', 'publish');

        $this->assertNull(Post::sole()->published_at);

        // Un'uscita programmata, qui, non si può: meglio dirlo che perderla.
        $this->postJson('/rankast/v1/posts', [
            'ref' => 'draft-6',
            'title' => 'Programmata',
            'content' => '<p>x</p>',
            'status' => 'future',
            'date_gmt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z'),
            'categories' => [1],
        ], $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('code', 'rankast_no_scheduling');
    }

    public function test_il_preset_riempie_quello_che_non_hai_scritto(): void
    {
        config()->set('rankast.preset', 'blog');
        config()->set('rankast.content.model', Post::class);

        $mapping = app(Mapping::class);

        // Il modello è quello scritto da noi, non App\Models\Post del preset.
        $this->assertSame(Post::class, $mapping->configuredModel());
        $this->assertSame('categories', $mapping->categoryRelation());
    }

    public function test_rankast_check_dice_se_si_puo_pubblicare(): void
    {
        $this->artisan('rankast:check')->assertExitCode(0);

        config()->set('rankast.content.model', null);
        app()->forgetInstance(Mapping::class);

        $this->artisan('rankast:check')->assertExitCode(1);
    }

    public function test_rankast_pair_stampa_il_codice_e_il_link(): void
    {
        User::create(['name' => 'Redazione', 'email' => 'redazione@blog.test']);

        $this->artisan('rankast:pair --as=redazione@blog.test')
            ->expectsOutputToContain('connetti/laravel')
            ->assertExitCode(0);

        $this->assertNotNull(app(Store::class)->get('state', 'pair_hash'));
    }
}
