<?php

namespace Rankast\Connector\Content;

/**
 * Quello che Rankast chiede a questa applicazione sugli articoli.
 *
 * L'implementazione normale (EloquentPosts) lavora sulla mappatura di
 * config/rankast.php e basta per quasi tutti. Se il tuo contenuto sta in un
 * posto che una mappatura non descrive (file, API esterna, modello con
 * logica sua), implementa questa interfaccia e legala nel container:
 *
 *   $this->app->bind(Rankast\Connector\Content\ContentRepository::class, MioRepository::class);
 *
 * Il resto del connector (abbinamento, token, rotte, diagnosi) continua a
 * funzionare com'è.
 */
interface ContentRepository
{
    /** @return array{id: int|string, url: ?string, status: string, ref: string}|null */
    public function findByRef(string $ref): ?array;

    /**
     * Crea o aggiorna l'articolo di quel riferimento: è la chiave di
     * idempotenza, un secondo tentativo non deve produrre due articoli.
     *
     * @param  array{ref: string, title?: string, slug?: ?string, content?: string, excerpt?: ?string, status?: string, date_gmt?: ?string, author?: ?string, categories?: list<int|string>, tags?: list<string>, meta_description?: ?string, featured_image?: ?array{url?: string, alt?: string}}  $payload
     * @return array{id: int|string, url: ?string, status: string, ref: string, created: bool}
     */
    public function upsert(array $payload): array;

    /** @return list<array{titolo: string, slug: string, url: ?string, meta_description: ?string}> */
    public function recent(int $limit): array;

    /**
     * Scrive e cancella: un GET che risponde non dimostra che si possa
     * pubblicare.
     *
     * @return array{ok: bool, created_id: int|string|null, deleted: bool}
     */
    public function probe(): array;
}
