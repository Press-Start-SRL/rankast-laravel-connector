<?php

namespace Rankast\Connector\Content;

/**
 * Mappature già pronte per i casi che si incontrano più spesso. Sono un
 * punto di partenza, non una garanzia: `rankast:check` le confronta col
 * database vero e dice cosa non torna.
 *
 * Quello che sta in config/rankast.php vince sempre sul preset, quindi si
 * può partire da un preset e correggere due colonne.
 */
class Presets
{
    /** @return array<string, string> nome => a cosa serve */
    public static function all(): array
    {
        return [
            'blog' => 'Blog fatto in casa con le convenzioni Laravel (App\Models\Post, categories(), tags())',
            'canvas' => 'austintoddj/canvas',
            'wink' => 'themsaid/wink',
        ];
    }

    /** @return array<string, mixed> la parte di configurazione che il preset riempie */
    public static function get(?string $name): array
    {
        return match ($name) {
            'blog' => self::blog(),
            'canvas' => self::canvas(),
            'wink' => self::wink(),
            default => [],
        };
    }

    /**
     * Il preset sotto la configurazione dell'utente: quello che l'utente ha
     * scritto vince, quello che ha lasciato a null lo riempie il preset.
     * false resta false: vuol dire "questa applicazione non ce l'ha".
     */
    public static function apply(array $config): array
    {
        $preset = self::get(is_string($config['preset'] ?? null) ? $config['preset'] : null);

        return $preset === [] ? $config : self::merge($preset, $config);
    }

    private static function merge(array $preset, array $user): array
    {
        foreach ($preset as $key => $value) {
            if (! array_key_exists($key, $user) || $user[$key] === null) {
                $user[$key] = $value;

                continue;
            }

            if (is_array($value) && is_array($user[$key])) {
                $user[$key] = self::merge($value, $user[$key]);
            }
        }

        return $user;
    }

    /**
     * Un blog fatto in casa: il modello e le relazioni si dicono, le
     * colonne le riconosce il connector (sono quelle che si usano sempre).
     */
    private static function blog(): array
    {
        return [
            'content' => [
                'model' => 'App\\Models\\Post',
            ],
            'categories' => [
                'relation' => 'categories',
            ],
            'tags' => [
                'relation' => 'tags',
            ],
            'authors' => [
                'model' => 'App\\Models\\User',
            ],
        ];
    }

    private static function canvas(): array
    {
        return [
            'content' => [
                'model' => 'Canvas\\Models\\Post',
                'fields' => [
                    'title' => 'title',
                    'slug' => 'slug',
                    'body' => 'body',
                    'excerpt' => 'summary',
                    // Canvas tiene la description dentro la colonna `meta`
                    // (JSON): Rankast non la scrive, la metti tu dal pannello
                    // se ti serve.
                    'meta_description' => null,
                    'published_at' => 'published_at',
                    'author' => 'user_id',
                    'cover' => 'featured_image',
                    'cover_alt' => 'featured_image_caption',
                    'ref' => null,
                ],
                'status' => ['strategy' => 'published_at'],
                'recent_order' => 'published_at',
            ],
            'categories' => [
                'model' => 'Canvas\\Models\\Topic',
                'relation' => 'topic',
                'fields' => ['name' => 'name', 'slug' => 'slug', 'parent' => null],
            ],
            'tags' => [
                'model' => 'Canvas\\Models\\Tag',
                'relation' => 'tags',
                'fields' => ['name' => 'name', 'slug' => 'slug'],
            ],
            'authors' => [
                'model' => 'App\\Models\\User',
                'fields' => ['username' => 'email', 'name' => 'name'],
            ],
        ];
    }

    private static function wink(): array
    {
        return [
            'content' => [
                'model' => 'Wink\\WinkPost',
                'fields' => [
                    'title' => 'title',
                    'slug' => 'slug',
                    'body' => 'body',
                    'excerpt' => 'excerpt',
                    'meta_description' => null,
                    'published_at' => 'publish_date',
                    'author' => 'author_id',
                    'cover' => 'featured_image',
                    'cover_alt' => 'featured_image_caption',
                    'ref' => null,
                ],
                'status' => [
                    'strategy' => 'boolean',
                    'column' => 'published',
                ],
                'recent_order' => 'publish_date',
            ],
            // Wink non ha categorie, solo tag.
            'categories' => ['model' => null, 'relation' => null, 'column' => null],
            'tags' => [
                'model' => 'Wink\\WinkTag',
                'relation' => 'tags',
                'fields' => ['name' => 'name', 'slug' => 'slug'],
            ],
            'authors' => [
                'model' => 'Wink\\WinkAuthor',
                'fields' => ['username' => 'slug', 'name' => 'name'],
            ],
        ];
    }
}
