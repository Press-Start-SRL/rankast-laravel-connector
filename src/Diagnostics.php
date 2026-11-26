<?php

namespace Rankast\Connector;

use Illuminate\Foundation\Application;
use Rankast\Connector\Content\Authors;
use Rankast\Connector\Content\Mapping;
use Rankast\Connector\Content\Taxonomy;
use Rankast\Connector\Media\Images;

/**
 * La fotografia del sito che Rankast legge prima di pubblicarci sopra:
 * com'è mappato il contenuto, chi può firmare, che categorie ci sono, se
 * il disco delle immagini è scrivibile, cosa questa applicazione non sa
 * fare.
 *
 * Qui dentro non c'è niente di segreto: nessun token, nessuna credenziale,
 * nessun dato dei clienti del sito.
 */
class Diagnostics
{
    public const VERSION = '1.0.0';

    public function __construct(
        private readonly Mapping $mapping,
        private readonly Authors $authors,
        private readonly Taxonomy $taxonomy,
        private readonly Images $images,
        private readonly Pairing $pairing,
    ) {}

    public function all(): array
    {
        $problems = $this->mapping->problems();
        $ok = $problems === [];
        $user = $this->pairing->user();

        return [
            'connector_version' => self::VERSION,
            'laravel_version' => Application::VERSION,
            'php_version' => PHP_VERSION,
            'site_url' => rtrim((string) config('app.url'), '/'),
            'app_env' => (string) config('app.env'),
            'preset' => $this->mapping->config('preset'),
            'model' => $this->mapping->configuredModel(),
            'table' => $this->mapping->table(),

            'mapping' => [
                'ok' => $ok,
                'problems' => $problems,
                'warnings' => $this->mapping->warnings(),
                'fields' => $this->mapping->fields(),
                'status' => [
                    'strategy' => $this->mapping->statusStrategy(),
                    'column' => $this->mapping->statusColumn(),
                    'scheduling' => $this->mapping->supportsScheduling(),
                ],
                'categories' => [
                    'model' => $this->mapping->categoryModel(),
                    'relation' => $this->mapping->categoryRelation(),
                    'column' => $this->mapping->categoryColumn(),
                ],
                'tags' => [
                    'model' => $this->mapping->tagModel(),
                    'relation' => $this->mapping->tagRelation(),
                ],
                'authors' => [
                    'model' => $this->mapping->authorModel(),
                    'username' => $this->mapping->authorUsernameField(),
                ],
            ],

            // L'utente con cui gira il connector: i permessi sono i suoi,
            // perché è lui che l'applicazione vede salvare.
            'user' => $user ? $this->authors->describe($user) + [
                'can' => [
                    'create' => $ok,
                    'publish' => $ok,
                    'create_categories' => $this->mapping->createsCategories(),
                ],
            ] : null,

            'authors' => $this->authors->all(),
            'categories' => $this->taxonomy->categories(),
            'tags_count' => $this->taxonomy->tagsCount(),
            'media' => $this->images->diagnostics(),
            'sitemap' => $this->sitemap(),

            'capabilities' => [
                'categories' => $this->mapping->hasCategories(),
                'create_categories' => $this->mapping->createsCategories(),
                'authors' => $this->mapping->hasAuthors(),
                'tags' => $this->mapping->hasTags(),
                'scheduling' => $this->mapping->supportsScheduling(),
            ],
        ];
    }

    /** @return array{url: ?string, provider: string} */
    private function sitemap(): array
    {
        $configured = $this->mapping->config('sitemap');

        if (is_string($configured) && $configured !== '') {
            return ['url' => $configured, 'provider' => 'config'];
        }

        $base = rtrim((string) config('app.url'), '/');

        if (is_file(public_path('sitemap.xml'))) {
            return ['url' => $base.'/sitemap.xml', 'provider' => 'file'];
        }

        if (class_exists('Spatie\\Sitemap\\Sitemap')) {
            return ['url' => $base.'/sitemap.xml', 'provider' => 'spatie'];
        }

        return ['url' => null, 'provider' => 'none'];
    }
}
