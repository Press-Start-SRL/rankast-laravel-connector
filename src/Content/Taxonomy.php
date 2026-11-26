<?php

namespace Rankast\Connector\Content;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Str;
use Rankast\Connector\RankastException;

/**
 * Categorie e tag, qualunque forma abbiano in questa applicazione: una
 * belongsTo, una belongsToMany, una morphToMany (spatie/laravel-tags) o
 * perfino una colonna sola.
 *
 * Sulle categorie non si ripiega mai: se Rankast manda una categoria che
 * qui non c'è, l'articolo si ferma. Un pezzo finito nella categoria
 * sbagliata è peggio di un pezzo non uscito.
 */
class Taxonomy
{
    public function __construct(private readonly Mapping $mapping) {}

    // ─── Categorie ───────────────────────────────────────────────────────

    /** @return list<array{id: int|string, name: string, slug: string, parent: int|string|null}> */
    public function categories(): array
    {
        $model = $this->mapping->categoryModel();

        if (! $this->mapping->hasCategories() || ! $model) {
            return [];
        }

        $name = $this->mapping->categoryField('name') ?? 'name';
        $slug = $this->mapping->categoryField('slug');
        $parent = $this->mapping->categoryField('parent');

        return $model::query()->limit(500)->get()->map(fn (Model $category) => [
            'id' => $category->getKey(),
            'name' => (string) ($category->{$name} ?? ''),
            'slug' => (string) ($slug ? ($category->{$slug} ?? '') : Str::slug((string) ($category->{$name} ?? ''))),
            'parent' => $parent ? $category->{$parent} : null,
        ])->values()->all();
    }

    public function findCategory(mixed $id): ?Model
    {
        $model = $this->mapping->categoryModel();

        return $model ? $model::query()->find($id) : null;
    }

    /** @return array{id: int|string, name: string, slug: string, created: bool} */
    public function createCategory(string $name): array
    {
        if (! $this->mapping->createsCategories()) {
            throw RankastException::invalid(
                'rankast_categories_readonly',
                'Questo sito non permette a Rankast di creare categorie: creala tu e poi riprova.',
            );
        }

        $model = $this->mapping->categoryModel();
        $nameField = $this->mapping->categoryField('name') ?? 'name';
        $slugField = $this->mapping->categoryField('slug');

        $existing = $model::query()->where($nameField, $name)->first();

        if ($existing) {
            return $this->describeCategory($existing, false);
        }

        $category = new $model;
        $category->{$nameField} = $name;

        if ($slugField) {
            $category->{$slugField} = $this->freeSlug($model, $slugField, Str::slug($name));
        }

        $category->save();

        return $this->describeCategory($category, true);
    }

    /** @return array{id: int|string, name: string, slug: string, created: bool} */
    private function describeCategory(Model $category, bool $created): array
    {
        $nameField = $this->mapping->categoryField('name') ?? 'name';
        $slugField = $this->mapping->categoryField('slug');
        $name = (string) ($category->{$nameField} ?? '');

        return [
            'id' => $category->getKey(),
            'name' => $name,
            'slug' => (string) ($slugField ? ($category->{$slugField} ?? '') : Str::slug($name)),
            'created' => $created,
        ];
    }

    /**
     * Le categorie che Rankast manda, controllate una per una. Niente
     * ripieghi: id sconosciuto o lista vuota fermano l'articolo.
     *
     * @param  list<int|string>  $ids
     * @return list<Model>
     */
    public function resolveCategories(array $ids): array
    {
        if (! $this->mapping->hasCategories()) {
            return [];
        }

        if ($ids === []) {
            throw RankastException::invalid(
                'rankast_unknown_category',
                'L\'articolo non ha una categoria: scegli in Rankast la categoria del sito a cui legare questo argomento.',
            );
        }

        $categories = [];

        foreach ($ids as $id) {
            $category = $this->findCategory($id);

            if (! $category) {
                throw RankastException::invalid(
                    'rankast_unknown_category',
                    "La categoria [{$id}] non esiste su questo sito: scegline un'altra in Rankast.",
                );
            }

            $categories[] = $category;
        }

        return $categories;
    }

    /**
     * Categoria da scrivere sul record prima di salvarlo: colonna diretta o
     * belongsTo, che vivono sulla riga dell'articolo.
     *
     * @param  list<Model>  $categories
     */
    public function applyCategoriesBeforeSave(Model $post, array $categories): void
    {
        if ($categories === []) {
            return;
        }

        $first = $categories[0];

        if ($column = $this->mapping->categoryColumn()) {
            $post->{$column} = $first->getKey();

            return;
        }

        $relation = $this->mapping->relationObject($this->mapping->categoryRelation());

        if ($relation instanceof BelongsTo) {
            $post->{$relation->getForeignKeyName()} = $first->getKey();
        }
    }

    /**
     * Categorie da legare dopo il salvataggio: le molti-a-molti hanno
     * bisogno dell'id dell'articolo.
     *
     * @param  list<Model>  $categories
     */
    public function applyCategoriesAfterSave(Model $post, array $categories): void
    {
        if ($categories === []) {
            return;
        }

        $name = $this->mapping->categoryRelation();
        $relation = $this->mapping->relationObject($name);

        if (! $relation || ! $name) {
            return;
        }

        $keys = array_map(fn (Model $c) => $c->getKey(), $categories);

        if ($relation instanceof BelongsToMany || $relation instanceof MorphToMany) {
            $post->{$name}()->sync($keys);
        } elseif ($relation instanceof HasOneOrMany) {
            // Caso raro (categoria figlia dell'articolo): non si tocca nulla,
            // meglio non inventare righe nelle tabelle del cliente.
        }
    }

    // ─── Tag ─────────────────────────────────────────────────────────────

    /** @param list<string> $names */
    public function syncTags(Model $post, array $names): void
    {
        $names = array_values(array_filter(array_map('trim', $names)));

        if ($names === [] || ! $this->mapping->hasTags()) {
            return;
        }

        // spatie/laravel-tags: ha il suo metodo, e i suoi tag hanno campi
        // (type, locale) che non ci riguardano.
        if (method_exists($post, 'syncTags')) {
            $post->syncTags($names);

            return;
        }

        $relationName = $this->mapping->tagRelation();
        $relation = $this->mapping->relationObject($relationName);
        $model = $this->mapping->tagModel();

        if (! $relation || ! $relationName || ! $model) {
            return;
        }

        $nameField = $this->mapping->tagField('name') ?? 'name';
        $slugField = $this->mapping->tagField('slug');
        $keys = [];

        foreach ($names as $name) {
            $tag = $model::query()->where($nameField, $name)->first();

            if (! $tag && $this->mapping->createsTags()) {
                $tag = new $model;
                $tag->{$nameField} = $name;

                if ($slugField) {
                    $tag->{$slugField} = $this->freeSlug($model, $slugField, Str::slug($name));
                }

                $tag->save();
            }

            if ($tag) {
                $keys[] = $tag->getKey();
            }
        }

        if ($keys !== [] && ($relation instanceof BelongsToMany || $relation instanceof MorphToMany)) {
            $post->{$relationName}()->sync($keys);
        }
    }

    public function tagsCount(): int
    {
        $model = $this->mapping->tagModel();

        return $model && $this->mapping->hasTags() ? (int) $model::query()->count() : 0;
    }

    /** Uno slug libero: -2, -3, … come fa Laravel con tutto il resto. */
    private function freeSlug(string $model, string $column, string $slug): string
    {
        $slug = $slug !== '' ? $slug : 'rankast';
        $candidate = $slug;
        $suffix = 1;

        while ($model::query()->where($column, $candidate)->exists()) {
            $candidate = $slug.'-'.(++$suffix);
        }

        return $candidate;
    }
}
