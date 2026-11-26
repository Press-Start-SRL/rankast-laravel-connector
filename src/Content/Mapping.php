<?php

namespace Rankast\Connector\Content;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Schema;
use Rankast\Connector\RankastException;
use Throwable;

/**
 * Dove sta il contenuto di questa applicazione.
 *
 * Tre strati, dal più forte al più debole: quello che c'è in
 * config/rankast.php, il preset, e il riconoscimento automatico delle
 * colonne (i nomi che in Laravel si usano sempre). Così un blog con le
 * convenzioni normali parte con RANKAST_MODEL e nient'altro, e uno strano
 * si inchioda campo per campo.
 *
 * In configurazione: null = cercala da te, false = non ce l'ho, "nome" =
 * usa questa.
 */
class Mapping
{
    /** I nomi che si incontrano, in ordine di probabilità. */
    private const CANDIDATES = [
        'title' => ['title', 'titolo', 'name', 'heading', 'headline'],
        'slug' => ['slug', 'permalink', 'uri'],
        'body' => ['body', 'content', 'content_html', 'html', 'testo', 'corpo', 'text'],
        'excerpt' => ['excerpt', 'summary', 'subtitle', 'abstract', 'sommario', 'riassunto', 'intro'],
        'meta_description' => ['meta_description', 'metadesc', 'meta_desc', 'seo_description', 'meta_descrizione', 'description'],
        'published_at' => ['published_at', 'publish_date', 'published_on', 'posted_at', 'data_pubblicazione', 'pubblicato_at'],
        'author' => ['user_id', 'author_id', 'autore_id', 'utente_id', 'created_by'],
        'cover' => ['featured_image', 'cover_image', 'cover', 'image', 'thumbnail', 'copertina', 'immagine'],
        'cover_alt' => ['featured_image_caption', 'image_alt', 'cover_alt', 'alt', 'image_caption'],
        'ref' => ['rankast_ref', 'external_ref', 'external_id'],
    ];

    private const STATUS_COLUMNS = ['status', 'state', 'stato'];

    private const FLAG_COLUMNS = ['published', 'is_published', 'pubblicato', 'is_active', 'active', 'visible', 'is_visible'];

    private const CATEGORY_RELATIONS = ['categories', 'category', 'categorie', 'categoria', 'topic', 'topics', 'section'];

    private const CATEGORY_COLUMNS = ['category_id', 'categoria_id', 'topic_id', 'section_id'];

    private const TAG_RELATIONS = ['tags', 'tag', 'etichette'];

    private const AUTHOR_RELATIONS = ['user', 'author', 'autore', 'utente'];

    private const USERNAME_FIELDS = ['username', 'email', 'slug', 'handle'];

    private const NAME_FIELDS = ['name', 'display_name', 'full_name', 'nome', 'title'];

    /** @var array<string, mixed> */
    private array $resolved = [];

    /** @var list<string>|null */
    private ?array $columns = null;

    public function __construct(private readonly array $config) {}

    public static function fromConfig(?array $config = null): self
    {
        return new self(Presets::apply($config ?? (array) config('rankast', [])));
    }

    public function config(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? $this->config : data_get($this->config, $key, $default);
    }

    // ─── Il modello dell'articolo ────────────────────────────────────────

    public function modelClass(): string
    {
        $class = $this->config('content.model');

        if (! is_string($class) || $class === '') {
            throw RankastException::invalid(
                'rankast_no_model',
                'Il connector non sa quale modello contiene gli articoli: imposta RANKAST_MODEL nel .env (o un preset) e lancia "php artisan rankast:check".',
            );
        }

        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            throw RankastException::invalid(
                'rankast_bad_model',
                "Il modello configurato [{$class}] non esiste o non è un modello Eloquent.",
            );
        }

        return $class;
    }

    public function newModel(): Model
    {
        $class = $this->modelClass();

        return new $class;
    }

    public function configuredModel(): ?string
    {
        $class = $this->config('content.model');

        return is_string($class) && $class !== '' ? $class : null;
    }

    public function usable(): bool
    {
        try {
            $this->modelClass();
        } catch (RankastException) {
            return false;
        }

        return $this->problems() === [];
    }

    // ─── Le colonne ──────────────────────────────────────────────────────

    /** La colonna di un campo di Rankast, o null se questa app non ce l'ha. */
    public function field(string $name): ?string
    {
        return $this->resolved['field.'.$name] ??= $this->resolveField($name);
    }

    /** @return array<string, string|null> tutti i campi, come risolti */
    public function fields(): array
    {
        $fields = [];

        foreach (array_keys(self::CANDIDATES) as $name) {
            $fields[$name] = $this->field($name);
        }

        return $fields;
    }

    private function resolveField(string $name): ?string
    {
        $configured = $this->config("content.fields.{$name}");

        if ($configured === false) {
            return null;
        }

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        foreach (self::CANDIDATES[$name] ?? [] as $candidate) {
            if ($this->hasColumn($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function writesSlug(): bool
    {
        return $this->config('content.write_slug', true) !== false && $this->field('slug') !== null;
    }

    public function defaults(): array
    {
        return (array) $this->config('content.defaults', []);
    }

    public function recentOrderColumn(): ?string
    {
        $configured = $this->config('content.recent_order');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return $this->field('published_at') ?? ($this->hasColumn('created_at') ? 'created_at' : null);
    }

    // ─── Stati ───────────────────────────────────────────────────────────

    public function statusStrategy(): string
    {
        $configured = $this->config('content.status.strategy');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        if ($this->firstColumn(self::STATUS_COLUMNS)) {
            return 'column';
        }

        if ($this->firstColumn(self::FLAG_COLUMNS)) {
            return 'boolean';
        }

        return $this->field('published_at') ? 'published_at' : 'none';
    }

    public function statusColumn(): ?string
    {
        $configured = $this->config('content.status.column');

        if ($configured === false) {
            return null;
        }

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return match ($this->statusStrategy()) {
            'column' => $this->firstColumn(self::STATUS_COLUMNS),
            'boolean' => $this->firstColumn(self::FLAG_COLUMNS),
            default => null,
        };
    }

    /** Il valore con cui questa app scrive uno stato di Rankast. */
    public function statusValue(string $state): mixed
    {
        $configured = $this->config("content.status.values.{$state}");

        if ($configured !== null) {
            return $configured;
        }

        // Nessun valore per "future": le uscite future le tiene Rankast, che
        // pubblica al momento giusto. Meglio che inventare un enum.
        return match ($state) {
            'draft' => 'draft',
            'publish' => 'published',
            default => null,
        };
    }

    /** L'app sa programmare un'uscita futura da sé? */
    public function supportsScheduling(): bool
    {
        return match ($this->statusStrategy()) {
            'published_at' => $this->field('published_at') !== null,
            'column' => $this->statusValue('future') !== null && $this->field('published_at') !== null,
            default => false,
        };
    }

    // ─── Categorie ───────────────────────────────────────────────────────

    public function hasCategories(): bool
    {
        if ($this->config('categories.model') === false || $this->config('categories.relation') === false) {
            return false;
        }

        return $this->categoryRelation() !== null || $this->categoryColumn() !== null;
    }

    public function categoryRelation(): ?string
    {
        return $this->resolved['category.relation'] ??= $this->resolveRelation(
            $this->config('categories.relation'),
            self::CATEGORY_RELATIONS,
        );
    }

    public function categoryColumn(): ?string
    {
        $configured = $this->config('categories.column');

        if ($configured === false) {
            return null;
        }

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return $this->categoryRelation() ? null : $this->firstColumn(self::CATEGORY_COLUMNS);
    }

    public function categoryModel(): ?string
    {
        $configured = $this->config('categories.model');

        if (is_string($configured) && $configured !== '' && class_exists($configured)) {
            return $configured;
        }

        $relation = $this->relationObject($this->categoryRelation());

        return $relation ? $relation->getRelated()::class : null;
    }

    public function categoryField(string $name): ?string
    {
        $configured = $this->config("categories.fields.{$name}");

        if ($configured === false) {
            return null;
        }

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $model = $this->categoryModel();

        if (! $model) {
            return null;
        }

        $candidates = match ($name) {
            'name' => ['name', 'title', 'nome', 'label'],
            'slug' => ['slug', 'permalink', 'uri'],
            'parent' => ['parent_id', 'parent'],
            default => [],
        };

        return $this->firstColumnOf($model, $candidates);
    }

    public function createsCategories(): bool
    {
        return $this->hasCategories() && $this->config('categories.create', true) !== false;
    }

    // ─── Tag ─────────────────────────────────────────────────────────────

    public function hasTags(): bool
    {
        return $this->config('tags.relation') !== false && $this->tagRelation() !== null;
    }

    public function tagRelation(): ?string
    {
        return $this->resolved['tag.relation'] ??= $this->resolveRelation(
            $this->config('tags.relation'),
            self::TAG_RELATIONS,
        );
    }

    public function tagModel(): ?string
    {
        $configured = $this->config('tags.model');

        if (is_string($configured) && $configured !== '' && class_exists($configured)) {
            return $configured;
        }

        $relation = $this->relationObject($this->tagRelation());

        return $relation ? $relation->getRelated()::class : null;
    }

    public function tagField(string $name): ?string
    {
        $configured = $this->config("tags.fields.{$name}");

        if ($configured === false) {
            return null;
        }

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $model = $this->tagModel();

        if (! $model) {
            return null;
        }

        return $this->firstColumnOf($model, $name === 'slug' ? ['slug', 'permalink'] : ['name', 'title', 'nome', 'label']);
    }

    public function createsTags(): bool
    {
        return $this->hasTags() && $this->config('tags.create', true) !== false;
    }

    // ─── Autori ──────────────────────────────────────────────────────────

    public function hasAuthors(): bool
    {
        return $this->config('authors.model') !== false
            && $this->authorModel() !== null
            && ($this->field('author') !== null || $this->authorRelation() !== null);
    }

    public function authorModel(): ?string
    {
        $configured = $this->config('authors.model');

        if (is_string($configured) && $configured !== '' && class_exists($configured)) {
            return $configured;
        }

        $relation = $this->relationObject($this->authorRelation());

        if ($relation) {
            return $relation->getRelated()::class;
        }

        return class_exists('App\\Models\\User') ? 'App\\Models\\User' : null;
    }

    public function authorRelation(): ?string
    {
        return $this->resolved['author.relation'] ??= $this->resolveRelation(null, self::AUTHOR_RELATIONS);
    }

    public function authorUsernameField(): string
    {
        $configured = $this->config('authors.fields.username');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $model = $this->authorModel();

        return ($model ? $this->firstColumnOf($model, self::USERNAME_FIELDS) : null) ?? 'email';
    }

    public function authorNameField(): string
    {
        $configured = $this->config('authors.fields.name');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $model = $this->authorModel();

        return ($model ? $this->firstColumnOf($model, self::NAME_FIELDS) : null) ?? $this->authorUsernameField();
    }

    public function authorScope(): ?string
    {
        $scope = $this->config('authors.scope');

        return is_string($scope) && $scope !== '' ? $scope : null;
    }

    public function authorFilter(): array
    {
        return (array) $this->config('authors.filter', []);
    }

    public function authorLimit(): int
    {
        return max(1, (int) $this->config('authors.limit', 100));
    }

    // ─── Diagnosi della mappatura ────────────────────────────────────────

    /**
     * Quello che impedisce di pubblicare. Lista vuota = si può scrivere.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $class = $this->configuredModel();

        if (! $class) {
            return ['Non è configurato il modello degli articoli: imposta RANKAST_MODEL nel .env (o scegli un preset).'];
        }

        if (! class_exists($class)) {
            return ["Il modello configurato [{$class}] non esiste."];
        }

        if (! is_subclass_of($class, Model::class)) {
            return ["La classe configurata [{$class}] non è un modello Eloquent."];
        }

        if ($this->columns() === []) {
            return ["La tabella [{$this->table()}] del modello {$class} non esiste o non si riesce a leggere."];
        }

        $problems = [];

        foreach (['title' => 'titolo', 'body' => 'contenuto'] as $field => $label) {
            if (! $this->field($field)) {
                $problems[] = "Non si capisce in quale colonna va il {$label} dell'articolo: scrivila in config/rankast.php (content.fields.{$field}).";
            }
        }

        // Colonne messe a mano che nella tabella non ci sono: è un errore di
        // configurazione, e scoprirlo adesso costa meno che a pubblicazione.
        foreach ($this->fields() as $field => $column) {
            if ($column !== null && ! $this->hasColumn($column)) {
                $problems[] = "La colonna [{$column}] configurata per \"{$field}\" non c'è nella tabella {$this->table()}.";
            }
        }

        $statusColumn = $this->statusColumn();

        if (in_array($this->statusStrategy(), ['column', 'boolean'], true)) {
            if (! $statusColumn) {
                $problems[] = 'La strategia degli stati è "'.$this->statusStrategy().'" ma non si capisce quale colonna la tiene: scrivila in config/rankast.php (content.status.column).';
            } elseif (! $this->hasColumn($statusColumn)) {
                $problems[] = "La colonna di stato [{$statusColumn}] non c'è nella tabella {$this->table()}.";
            }
        }

        if ($this->statusStrategy() === 'column' && $this->statusValue('publish') === null) {
            $problems[] = 'Manca il valore con cui questa applicazione dice "pubblicato" (content.status.values.publish).';
        }

        if ($this->config('categories.model') && ! is_string($this->categoryModel())) {
            $problems[] = 'Il modello delle categorie configurato non esiste.';
        }

        return $problems;
    }

    /**
     * Quello che si può pubblicare comunque, ma è bene sapere.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        if ($this->problems() !== []) {
            return [];
        }

        $warnings = [];

        if (! $this->field('slug')) {
            $warnings[] = 'Il modello non ha una colonna slug: gli articoli useranno quello che decide la tua applicazione.';
        }

        if (! $this->field('meta_description')) {
            $warnings[] = 'Nessuna colonna per la meta description: Rankast la scrive sul suo, ma sul sito non uscirà.';
        }

        if (! $this->field('cover')) {
            $warnings[] = 'Nessuna colonna per la copertina: le immagini di copertina non arriveranno sul sito.';
        }

        if (! $this->hasCategories()) {
            $warnings[] = 'Nessuna categoria: gli articoli escono senza categoria e Rankast non la chiederà.';
        }

        if (! $this->hasTags()) {
            $warnings[] = 'Nessuna relazione per i tag: i tag degli articoli non vengono scritti.';
        }

        if (! $this->hasAuthors()) {
            $warnings[] = 'Nessun autore: gli articoli non avranno una firma e Rankast non chiederà chi firma.';
        }

        if (! $this->supportsScheduling()) {
            $warnings[] = 'Questa applicazione non sa programmare un\'uscita futura: le uscite programmate le tiene Rankast e le pubblica al momento giusto.';
        }

        if ($this->statusStrategy() === 'none') {
            $warnings[] = 'Questa applicazione non ha stati: le bozze non esistono, e l\'articolo di prova del controllo resta visibile il tempo di una richiesta.';
        }

        if (! $this->field('ref')) {
            $warnings[] = 'Nessuna colonna per il riferimento Rankast: lo tiene la tabella del connector (funziona, ma dal tuo pannello non si vede).';
        }

        if (! $this->config('content.url') && ! $this->config('content.route') && ! $this->config('content.accessor')) {
            $warnings[] = 'Non è configurato come si costruisce l\'indirizzo di un articolo (content.url, content.route o content.accessor): si userà APP_URL più lo slug.';
        }

        return $warnings;
    }

    public function table(): string
    {
        try {
            return $this->newModel()->getTable();
        } catch (RankastException) {
            return '?';
        }
    }

    public function hasColumn(string $column): bool
    {
        return in_array($column, $this->columns(), true);
    }

    /** @return list<string> */
    public function columns(): array
    {
        if ($this->columns !== null) {
            return $this->columns;
        }

        try {
            $model = $this->newModel();
            $this->columns = Schema::connection($model->getConnectionName())->getColumnListing($model->getTable());
        } catch (Throwable) {
            $this->columns = [];
        }

        return $this->columns;
    }

    /** @param list<string> $candidates */
    private function firstColumn(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if ($this->hasColumn($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** @param list<string> $candidates */
    private function firstColumnOf(string $modelClass, array $candidates): ?string
    {
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            return null;
        }

        try {
            $model = new $modelClass;
            $columns = Schema::connection($model->getConnectionName())->getColumnListing($model->getTable());
        } catch (Throwable) {
            return null;
        }

        foreach ($candidates as $candidate) {
            if (in_array($candidate, $columns, true)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Il nome della relazione: quella configurata se c'è, altrimenti il
     * primo dei nomi consueti che sul modello esiste davvero ed è una
     * relazione Eloquent.
     *
     * @param  list<string>  $candidates
     */
    private function resolveRelation(mixed $configured, array $candidates): ?string
    {
        if ($configured === false) {
            return null;
        }

        if (is_string($configured) && $configured !== '') {
            return $this->relationObject($configured) ? $configured : null;
        }

        foreach ($candidates as $candidate) {
            if ($this->relationObject($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** La relazione, se quel metodo sul modello esiste e restituisce una relazione. */
    public function relationObject(?string $name): ?Relation
    {
        if ($name === null || $name === '' || ! method_exists($this->configuredModel() ?? '', $name)) {
            return null;
        }

        try {
            $relation = $this->newModel()->{$name}();
        } catch (Throwable) {
            return null;
        }

        return $relation instanceof Relation ? $relation : null;
    }
}
