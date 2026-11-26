<?php

namespace Rankast\Connector\Content;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Rankast\Connector\Media\Images;
use Rankast\Connector\Pairing;
use Rankast\Connector\RankastException;
use Rankast\Connector\Store;
use Throwable;

/**
 * Gli articoli, scritti sui modelli del cliente secondo la mappatura.
 *
 * Due regole che non si piegano: l'idempotenza sta sul riferimento Rankast
 * ("draft-381"), quindi un retry aggiorna lo stesso articolo invece di
 * crearne un altro; e non si ripiega mai in silenzio — autore che non
 * esiste, categoria che non esiste, stato che questa app non sa fare sono
 * errori, non scelte nostre.
 */
class EloquentPosts implements ContentRepository
{
    public function __construct(
        private readonly Mapping $mapping,
        private readonly Taxonomy $taxonomy,
        private readonly Authors $authors,
        private readonly Images $images,
        private readonly Store $store,
        private readonly Pairing $pairing,
    ) {}

    public function findByRef(string $ref): ?array
    {
        $post = $this->modelByRef($ref);

        return $post ? $this->describe($post, $ref) : null;
    }

    public function upsert(array $payload): array
    {
        $this->ensureMappingUsable();

        $ref = trim((string) ($payload['ref'] ?? ''));

        if ($ref === '') {
            throw RankastException::invalid('rankast_missing_ref', 'Manca il riferimento dell\'articolo.');
        }

        $status = (string) ($payload['status'] ?? 'draft');

        if (! in_array($status, ['draft', 'publish', 'future'], true)) {
            throw RankastException::invalid('rankast_bad_status', "Stato [{$status}] non previsto: draft, publish o future.");
        }

        $date = $this->date($payload['date_gmt'] ?? null, $status);
        $author = $this->author($payload['author'] ?? null);
        $categories = $this->mapping->hasCategories()
            ? $this->taxonomy->resolveCategories(array_values((array) ($payload['categories'] ?? [])))
            : [];

        $html = $this->images->localize(
            (string) ($payload['content'] ?? ''),
            (string) $this->mapping->config('app_url', ''),
        );

        $cover = null;

        if ($this->mapping->field('cover') && ! empty($payload['featured_image']['url'])) {
            $cover = $this->images->fetch((string) $payload['featured_image']['url']);
        }

        $existing = $this->modelByRef($ref);
        $post = $existing ?? $this->mapping->newModel();
        $created = $existing === null;

        $this->fill($post, $payload, $html, $author, $cover, $status, $date);
        $this->taxonomy->applyCategoriesBeforeSave($post, $categories);

        try {
            DB::connection($post->getConnectionName())->transaction(function () use ($post, $categories, $payload, $ref) {
                $post->save();

                $this->taxonomy->applyCategoriesAfterSave($post, $categories);
                $this->taxonomy->syncTags($post, array_values((array) ($payload['tags'] ?? [])));

                if (! $this->mapping->field('ref')) {
                    $this->store->set('ref', $ref, (string) $post->getKey());
                }
            });
        } catch (RankastException $e) {
            throw $e;
        } catch (Throwable $e) {
            // L'errore del database detto in italiano, con il motivo vero
            // appresso: è quasi sempre una colonna obbligatoria che questa
            // mappatura non riempie.
            throw new RankastException(
                'rankast_write_failed',
                'Non si è riuscito a salvare l\'articolo: '.Str::limit($e->getMessage(), 300),
                422,
                $e,
            );
        }

        return $this->describe($post->refresh(), $ref) + ['created' => $created];
    }

    public function recent(int $limit): array
    {
        $this->ensureMappingUsable();

        $title = $this->mapping->field('title');
        $slug = $this->mapping->field('slug');
        $meta = $this->mapping->field('meta_description');
        $order = $this->mapping->recentOrderColumn();

        $query = $this->mapping->newModel()->newQuery();

        if ($order) {
            $query->orderByDesc($order);
        }

        return $query->limit(max(1, min($limit, 100)))->get()->map(fn (Model $post) => [
            'titolo' => (string) ($title ? $post->{$title} : ''),
            'slug' => (string) ($slug ? $post->{$slug} : ''),
            'url' => $this->url($post),
            'meta_description' => $meta ? ($post->{$meta} ?? null) : null,
        ])->values()->all();
    }

    public function probe(): array
    {
        $this->ensureMappingUsable();

        $post = $this->mapping->newModel();
        $suffix = Str::lower(Str::random(6));

        $this->fill($post, [
            'title' => 'Rankast — prova di scrittura',
            'excerpt' => 'Prova tecnica di Rankast, cancellata subito.',
            'slug' => 'rankast-prova-'.$suffix,
            'meta_description' => null,
        ], '<p>Prova tecnica di Rankast. Questo articolo viene cancellato subito.</p>', $this->author(null), null, 'draft', null);

        $categories = $this->mapping->hasCategories()
            ? array_slice(array_filter([$this->firstCategory()]), 0, 1)
            : [];

        $this->taxonomy->applyCategoriesBeforeSave($post, $categories);

        $id = null;

        try {
            $post->save();
            $id = $post->getKey();
            $this->taxonomy->applyCategoriesAfterSave($post, $categories);
        } catch (Throwable $e) {
            if ($id !== null) {
                $this->forceDelete($post);
            }

            throw new RankastException(
                'rankast_probe_failed',
                'La prova di scrittura è fallita: '.Str::limit($e->getMessage(), 300),
                500,
                $e,
            );
        }

        $deleted = $this->forceDelete($post);

        if (! $deleted) {
            throw new RankastException(
                'rankast_probe_failed',
                "L'articolo di prova è stato creato (id {$id}) ma non si è riuscito a cancellarlo: cancellalo a mano.",
                500,
            );
        }

        return ['ok' => true, 'created_id' => $id, 'deleted' => true];
    }

    // ─── Dentro ──────────────────────────────────────────────────────────

    private function fill(Model $post, array $payload, string $html, ?Model $author, ?array $cover, string $status, ?CarbonImmutable $date): void
    {
        $set = function (string $field, mixed $value) use ($post) {
            $column = $this->mapping->field($field);

            if ($column !== null && $value !== null) {
                $post->{$column} = $value;
            }
        };

        $set('title', (string) ($payload['title'] ?? ''));
        $set('body', $html);
        $set('excerpt', $payload['excerpt'] ?? null);
        $set('meta_description', $payload['meta_description'] ?? null);
        $set('ref', $payload['ref'] ?? null);

        if ($cover) {
            $set('cover', $this->images->reference($cover));
            $set('cover_alt', $payload['featured_image']['alt'] ?? null);
        }

        if ($author && ($column = $this->mapping->field('author'))) {
            $post->{$column} = $author->getKey();
        }

        if ($this->mapping->writesSlug() && ! empty($payload['slug'])) {
            $post->{$this->mapping->field('slug')} = $this->freeSlug($post, (string) $payload['slug']);
        }

        foreach ($this->mapping->defaults() as $column => $value) {
            $post->{$column} = $value;
        }

        $this->applyStatus($post, $status, $date);
    }

    /** Lo stato, nella forma che questa applicazione usa. */
    private function applyStatus(Model $post, string $status, ?CarbonImmutable $date): void
    {
        $strategy = $this->mapping->statusStrategy();
        $column = $this->mapping->statusColumn();
        $dateColumn = $this->mapping->field('published_at');

        if ($status === 'future' && ! $this->mapping->supportsScheduling()) {
            throw RankastException::invalid(
                'rankast_no_scheduling',
                'Questo sito non sa programmare un\'uscita futura: Rankast la terrà in coda e pubblicherà al momento giusto.',
            );
        }

        $when = match ($status) {
            'publish' => $date ?? CarbonImmutable::now(),
            'future' => $date,
            default => null,
        };

        match ($strategy) {
            'column' => $post->{$column} = $this->mapping->statusValue($status),
            'boolean' => $post->{$column} = $status !== 'draft',
            default => null,
        };

        if ($dateColumn) {
            // Con la data come stato, la bozza è la data vuota. Negli altri
            // casi la data resta quella dell'uscita e non si cancella.
            //
            // La data arriva in UTC e si converte nel fuso dell'applicazione
            // prima di scriverla: Eloquent salva le cifre dell'istante che
            // gli si dà, quindi su un'app con APP_TIMEZONE=Europe/Rome una
            // data UTC uscirebbe un'ora prima del previsto.
            if ($strategy === 'published_at' || $when !== null) {
                $post->{$dateColumn} = $when?->setTimezone($this->timezone());
            }
        }
    }

    private function timezone(): string
    {
        $tz = config('app.timezone');

        return is_string($tz) && $tz !== '' ? $tz : 'UTC';
    }

    /** @return array{id: int|string, url: ?string, status: string, ref: string} */
    private function describe(Model $post, string $ref): array
    {
        return [
            'id' => $post->getKey(),
            'url' => $this->url($post),
            'status' => $this->statusOf($post),
            'ref' => $ref,
        ];
    }

    private function statusOf(Model $post): string
    {
        $dateColumn = $this->mapping->field('published_at');
        $date = $dateColumn ? $post->{$dateColumn} : null;
        $future = $date !== null && CarbonImmutable::parse($date)->isFuture();

        return match ($this->mapping->statusStrategy()) {
            'published_at' => $date === null ? 'draft' : ($future ? 'future' : 'publish'),
            'column' => $this->statusFromColumn($post, $future),
            'boolean' => ! $post->{$this->mapping->statusColumn()} ? 'draft' : ($future ? 'future' : 'publish'),
            default => 'publish',
        };
    }

    private function statusFromColumn(Model $post, bool $future): string
    {
        $value = $post->{$this->mapping->statusColumn()};

        foreach (['draft', 'future', 'publish'] as $state) {
            if ($this->mapping->statusValue($state) !== null && $value == $this->mapping->statusValue($state)) {
                return $state === 'publish' && $future ? 'future' : $state;
            }
        }

        return $future ? 'future' : 'publish';
    }

    private function url(Model $post): ?string
    {
        $slug = ($column = $this->mapping->field('slug')) ? (string) $post->{$column} : '';

        if ($pattern = $this->mapping->config('content.url')) {
            return str_replace(['{slug}', '{id}'], [$slug, (string) $post->getKey()], (string) $pattern);
        }

        if ($name = $this->mapping->config('content.route')) {
            foreach ([[$post], ['slug' => $slug], [$post->getKey()]] as $parameters) {
                try {
                    return route($name, $parameters);
                } catch (Throwable) {
                    continue;
                }
            }
        }

        if ($accessor = $this->mapping->config('content.accessor')) {
            try {
                $value = method_exists($post, $accessor) ? $post->{$accessor}() : $post->{$accessor};

                if (is_string($value) && $value !== '') {
                    return $value;
                }
            } catch (Throwable) {
                // Accessor che non regge: meglio l'indirizzo di ripiego che un 500.
            }
        }

        $base = rtrim((string) config('app.url'), '/');

        return $slug !== '' ? $base.'/'.ltrim($slug, '/') : $base;
    }

    private function modelByRef(string $ref): ?Model
    {
        if ($column = $this->mapping->field('ref')) {
            return $this->mapping->newModel()->newQuery()->where($column, $ref)->first();
        }

        $id = $this->store->get('ref', $ref);

        if ($id === null) {
            return null;
        }

        $post = $this->mapping->newModel()->newQuery()->find($id);

        if (! $post) {
            // L'articolo è stato cancellato dal pannello del cliente: si
            // dimentica il riferimento, così la prossima pubblicazione ne
            // scrive uno nuovo invece di cercare un record che non c'è.
            $this->store->forget('ref', $ref);
        }

        return $post;
    }

    private function author(mixed $username): ?Model
    {
        if (! $this->mapping->hasAuthors()) {
            return null;
        }

        if (is_string($username) && trim($username) !== '') {
            return $this->authors->findOrFail(trim($username));
        }

        // Nessun autore indicato: firma chi ha fatto l'abbinamento.
        return $this->pairing->user();
    }

    private function date(mixed $raw, string $status): ?CarbonImmutable
    {
        if ($raw === null || $raw === '') {
            if ($status === 'future') {
                throw RankastException::invalid('rankast_missing_date', 'Per un\'uscita programmata serve la data (date_gmt).');
            }

            return null;
        }

        try {
            $date = CarbonImmutable::parse((string) $raw)->utc();
        } catch (Throwable) {
            throw RankastException::invalid('rankast_bad_date', "Data [{$raw}] non valida: serve il formato ISO 8601 UTC.");
        }

        if ($status === 'future' && ! $date->isFuture()) {
            throw RankastException::invalid('rankast_bad_date', 'La data di un\'uscita programmata deve essere nel futuro.');
        }

        return $date;
    }

    private function firstCategory(): ?Model
    {
        $model = $this->mapping->categoryModel();

        return $model ? $model::query()->first() : null;
    }

    /** Lo slug libero: -2, -3, … Uno slug rifiutato sarebbe un articolo non uscito. */
    private function freeSlug(Model $post, string $slug): string
    {
        $column = $this->mapping->field('slug');
        $slug = Str::slug($slug) !== '' ? Str::slug($slug) : 'articolo';
        $candidate = $slug;
        $suffix = 1;

        while ($this->slugTaken($post, $column, $candidate)) {
            $candidate = $slug.'-'.(++$suffix);
        }

        return $candidate;
    }

    private function slugTaken(Model $post, string $column, string $slug): bool
    {
        $query = $this->mapping->newModel()->newQuery()->where($column, $slug);

        if ($post->exists) {
            $query->whereKeyNot($post->getKey());
        }

        return $query->exists();
    }

    /** Cancellazione vera anche con i SoftDeletes: la prova non lascia residui. */
    private function forceDelete(Model $post): bool
    {
        try {
            return (bool) (method_exists($post, 'forceDelete') ? $post->forceDelete() : $post->delete());
        } catch (Throwable) {
            return false;
        }
    }

    private function ensureMappingUsable(): void
    {
        $problems = $this->mapping->problems();

        if ($problems !== []) {
            throw RankastException::invalid(
                'rankast_mapping_broken',
                'La mappatura dei contenuti non è a posto: '.implode(' ', $problems),
            );
        }
    }
}
