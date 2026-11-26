<?php

namespace Rankast\Connector\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Rankast\Connector\Content\Authors;
use Rankast\Connector\Content\ContentRepository;
use Rankast\Connector\Content\Taxonomy;
use Rankast\Connector\Diagnostics;
use Rankast\Connector\Pairing;
use Rankast\Connector\RankastException;

/**
 * Tutto quello che Rankast fa su un sito abbinato. Le risposte hanno la
 * stessa forma degli altri connector (WordPress, Joomla): dall'altra parte
 * c'è lo stesso adapter.
 */
class ConnectorController
{
    public function __construct(
        private readonly ContentRepository $posts,
        private readonly Taxonomy $taxonomy,
        private readonly Authors $authors,
        private readonly Diagnostics $diagnostics,
        private readonly Pairing $pairing,
    ) {}

    public function diagnostics(): JsonResponse
    {
        return response()->json($this->diagnostics->all());
    }

    /** Scrive e cancella: la prova che si possa pubblicare davvero. */
    public function probe(): JsonResponse
    {
        return response()->json($this->posts->probe());
    }

    public function byRef(string $ref): JsonResponse
    {
        $post = $this->posts->findByRef($ref);

        if (! $post) {
            throw RankastException::notFound("Nessun articolo con riferimento \"{$ref}\".");
        }

        return response()->json($post);
    }

    /** Crea o aggiorna l'articolo di quel riferimento. */
    public function upsert(Request $request): JsonResponse
    {
        $data = Payload::validated($request, [
            'ref' => ['required', 'string', 'max:64'],
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'content' => ['required', 'string'],
            'excerpt' => ['nullable', 'string'],
            'status' => ['required', 'in:draft,publish,future'],
            'date_gmt' => ['nullable', 'string', 'max:40'],
            'author' => ['nullable', 'string', 'max:255'],
            'categories' => ['nullable', 'array'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:100'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'featured_image' => ['nullable', 'array'],
            'featured_image.url' => ['nullable', 'url'],
            'featured_image.alt' => ['nullable', 'string', 'max:255'],
        ]);

        $result = $this->posts->upsert($data);

        return response()->json($result, $result['created'] ? 201 : 200);
    }

    public function categories(): JsonResponse
    {
        return response()->json(['data' => $this->taxonomy->categories()]);
    }

    public function createCategory(Request $request): JsonResponse
    {
        $data = Payload::validated($request, ['name' => ['required', 'string', 'max:120']]);

        $category = $this->taxonomy->createCategory($data['name']);

        return response()->json($category, $category['created'] ? 201 : 200);
    }

    public function authors(): JsonResponse
    {
        return response()->json(['data' => $this->authors->all()]);
    }

    public function recent(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->posts->recent((int) $request->integer('limit', 20))]);
    }

    /** Scollega: il token non vale più, il pacchetto resta installato. */
    public function disconnect(): JsonResponse
    {
        $this->pairing->disconnect();

        return response()->json(['ok' => true]);
    }
}
