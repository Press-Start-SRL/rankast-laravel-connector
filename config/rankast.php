<?php

/*
|--------------------------------------------------------------------------
| Rankast Connector
|--------------------------------------------------------------------------
|
| WordPress e Joomla hanno uno schema fisso: un articolo sta sempre nella
| stessa tabella, con le stesse colonne. Laravel no. Quindi qui si descrive
| una volta per tutte dov'è il contenuto di questa applicazione: quale
| modello, quali colonne, come si dice "pubblicato", chi firma, dove vanno
| le immagini. Rankast parla solo con quello che c'è scritto qui.
|
| Tre modi di compilarlo, dal più pigro al più preciso:
|
|   1. Solo RANKAST_MODEL nel .env. Il connector guarda la tabella del
|      modello e riconosce da sé le colonne con i nomi che si usano di
|      solito (title, slug, body, published_at, user_id, ...) e le relazioni
|      categories()/tags(). Per molte applicazioni basta questo.
|   2. Un preset (RANKAST_PRESET), se il blog è uno dei pacchetti noti.
|   3. Questo file, dove ogni campo si può inchiodare alla colonna giusta.
|
| Chi vince su chi: quello che scrivi qui batte il preset, il preset batte
| il riconoscimento automatico.
|
| In ogni campo: null = "cercala da te", false = "questa applicazione non ce
| l'ha, non scriverla", "nome_colonna" = usa questa e basta.
|
| Dopo ogni modifica: `php artisan rankast:check`. Controlla modello,
| colonne e relazioni contro il database vero e dice cosa non torna, prima
| che se ne accorga una pubblicazione.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Interruttore
    |--------------------------------------------------------------------------
    |
    | A false le rotte del connector non vengono nemmeno registrate: il
    | pacchetto resta installato e l'applicazione non espone niente. Comodo
    | per tenerlo spento in staging.
    |
    */

    'enabled' => env('RANKAST_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Dove sta Rankast
    |--------------------------------------------------------------------------
    |
    | Serve per due cose: il link di abbinamento che stampa `rankast:pair` e
    | il riconoscimento delle immagini da portare dentro al sito (quelle che
    | negli articoli sono ancora ospitate da Rankast).
    |
    */

    'app_url' => env('RANKAST_APP_URL', 'https://app.rankast.ai'),

    /*
    |--------------------------------------------------------------------------
    | Rotte del connector
    |--------------------------------------------------------------------------
    |
    | `prefix` è la base degli indirizzi (es. https://sito.it/rankast/v1/...).
    | Cambiarlo è legittimo: l'indirizzo lo comunica l'abbinamento e Rankast
    | se lo ricorda.
    |
    | `middleware` è vuoto di proposito: queste rotte non hanno sessione né
    | CSRF, si autenticano col token di Rankast. Se la tua app ha un gruppo
    | "api" con cose che ti servono (CORS, trim, ...) mettilo qui.
    |
    */

    'route' => [
        'prefix' => env('RANKAST_ROUTE_PREFIX', 'rankast/v1'),
        'middleware' => [],
        'domain' => env('RANKAST_ROUTE_DOMAIN'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Preset
    |--------------------------------------------------------------------------
    |
    | Mappatura già pronta per i pacchetti di blog noti: "canvas"
    | (austintoddj/canvas), "wink" (themsaid/wink), "blog" (le convenzioni
    | di un blog fatto in casa: App\Models\Post, categories(), tags()).
    |
    | I preset sono una comodità, non una garanzia: `rankast:check` dice se
    | combaciano davvero col tuo database.
    |
    */

    'preset' => env('RANKAST_PRESET'),

    /*
    |--------------------------------------------------------------------------
    | Il contenuto: qual è il modello dell'articolo
    |--------------------------------------------------------------------------
    |
    | `model` è l'unica cosa obbligatoria (o la dà il preset).
    |
    */

    'content' => [

        'model' => env('RANKAST_MODEL'),

        /*
        | Le colonne. Lasciate a null le cerca il connector tra i nomi
        | consueti; `rankast:check` ti dice quali ha trovato.
        |
        |   title            title, titolo, name, heading
        |   slug             slug, permalink, uri
        |   body             body, content, content_html, html, testo
        |   excerpt          excerpt, summary, subtitle, sommario
        |   meta_description meta_description, seo_description, metadesc
        |   published_at     published_at, publish_date, posted_at, data_pubblicazione
        |   author           user_id, author_id, autore_id, created_by
        |   cover            featured_image, cover_image, cover, image, copertina
        |   cover_alt        featured_image_caption, image_alt, cover_alt
        |   ref              rankast_ref, external_ref
        |
        | `ref` è il riferimento Rankast dell'articolo ("draft-381") ed è la
        | chiave con cui una ripubblicazione aggiorna lo stesso pezzo invece
        | di crearne un altro. Se aggiungi una colonna te lo vedi dal tuo
        | pannello; se non ce l'hai, se lo ricorda la tabella del connector.
        */
        'fields' => [
            'title' => env('RANKAST_FIELD_TITLE'),
            'slug' => env('RANKAST_FIELD_SLUG'),
            'body' => env('RANKAST_FIELD_BODY'),
            'excerpt' => env('RANKAST_FIELD_EXCERPT'),
            'meta_description' => env('RANKAST_FIELD_META_DESCRIPTION'),
            'published_at' => env('RANKAST_FIELD_PUBLISHED_AT'),
            'author' => env('RANKAST_FIELD_AUTHOR'),
            'cover' => env('RANKAST_FIELD_COVER'),
            'cover_alt' => env('RANKAST_FIELD_COVER_ALT'),
            'ref' => env('RANKAST_FIELD_REF'),
        ],

        /*
        | Come si dice "pubblicato" in questa applicazione.
        |
        | "published_at": la data decide. Vuota = bozza, passata = pubblicato,
        |                 futura = programmato. È il caso più comune.
        | "column":       una colonna di stato con i suoi valori (`values`).
        | "boolean":      una colonna vero/falso (`column`), più la data in
        |                 published_at.
        | "none":         l'applicazione non ha stati: esce tutto pubblicato.
        |
        | A null la strategia la sceglie il connector: colonna di stato se
        | c'è, altrimenti booleana, altrimenti la data.
        */
        'status' => [
            'strategy' => env('RANKAST_STATUS_STRATEGY'),
            'column' => env('RANKAST_STATUS_COLUMN'),
            'values' => [
                'draft' => env('RANKAST_STATUS_DRAFT'),
                'publish' => env('RANKAST_STATUS_PUBLISH'),
                // Il valore di "programmato", se la tua app ne ha uno. Senza,
                // le uscite future le tiene in coda Rankast e pubblica al
                // momento giusto: il risultato per il lettore è lo stesso.
                'future' => env('RANKAST_STATUS_FUTURE'),
            ],
        ],

        /*
        | Come si costruisce l'indirizzo pubblico di un articolo: serve a
        | Rankast per i link interni e per farti vedere il pezzo uscito.
        | Basta uno dei tre.
        |
        |   url      modello di indirizzo, con {slug} e {id}
        |            es. https://sito.it/blog/{slug}
        |   route    nome di una rotta tua, es. "posts.show"
        |   accessor metodo o attributo del modello, es. "url" per $post->url
        */
        'url' => env('RANKAST_URL_PATTERN'),
        'route' => env('RANKAST_URL_ROUTE'),
        'accessor' => env('RANKAST_URL_ACCESSOR'),

        /*
        | Colonne da riempire sempre, oltre a quelle mappate: quelle che il
        | tuo schema pretende e Rankast non conosce.
        | Es. ['locale' => 'it', 'type' => 'post'].
        */
        'defaults' => [],

        /*
        | Lo slug: se il tuo modello se lo genera da sé (sluggable, boot,
        | observer) mettilo a false e il connector non lo tocca.
        */
        'write_slug' => env('RANKAST_WRITE_SLUG', true),

        /*
        | Colonna con cui ordinare "gli ultimi articoli", che Rankast legge
        | per i link interni e per non riscrivere pezzi che hai già.
        | A null: la data di pubblicazione, se non c'è created_at.
        */
        'recent_order' => env('RANKAST_RECENT_ORDER'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Categorie
    |--------------------------------------------------------------------------
    |
    | Rankast lega ogni argomento della linea editoriale a una categoria del
    | sito, e pubblica lì.
    |
    | `relation` è il nome della relazione sul modello dell'articolo
    | (belongsTo, belongsToMany o hasOne: va bene qualunque), e da quella il
    | connector ricava anche il modello. In alternativa `column` scrive
    | direttamente una colonna (es. category_id).
    |
    | A null le cerca da sé: relazione categories() o category(), oppure la
    | colonna category_id. `model` a false = questa applicazione non ha
    | categorie, Rankast smette di chiederle.
    |
    */

    'categories' => [
        'model' => env('RANKAST_CATEGORY_MODEL'),
        'relation' => env('RANKAST_CATEGORY_RELATION'),
        'column' => env('RANKAST_CATEGORY_COLUMN'),
        'fields' => [
            'name' => env('RANKAST_CATEGORY_NAME'),
            'slug' => env('RANKAST_CATEGORY_SLUG'),
            'parent' => env('RANKAST_CATEGORY_PARENT'),
        ],
        // Rankast può creare una categoria quando aggiungi un argomento che
        // sul sito non ne ha ancora una.
        'create' => env('RANKAST_CATEGORY_CREATE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tag
    |--------------------------------------------------------------------------
    |
    | Come le categorie: relazione tags(), modello ricavato da lì. Con
    | spatie/laravel-tags funziona così com'è.
    |
    */

    'tags' => [
        'model' => env('RANKAST_TAG_MODEL'),
        'relation' => env('RANKAST_TAG_RELATION'),
        'fields' => [
            'name' => env('RANKAST_TAG_NAME'),
            'slug' => env('RANKAST_TAG_SLUG'),
        ],
        'create' => env('RANKAST_TAG_CREATE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Autori
    |--------------------------------------------------------------------------
    |
    | Chi firma gli articoli: Rankast mostra questa lista e tu scegli
    | l'autore nelle impostazioni del sito web.
    |
    | `username` è il campo con cui Rankast chiama un autore: stabile e
    | unico (email, username, slug). `scope` è uno scope del modello e
    | `filter` delle where semplici, per non esporre tutti gli utenti
    | dell'applicazione: es. ['is_editor' => true].
    |
    */

    'authors' => [
        'model' => env('RANKAST_AUTHOR_MODEL'),
        'fields' => [
            'username' => env('RANKAST_AUTHOR_USERNAME'),
            'name' => env('RANKAST_AUTHOR_NAME'),
        ],
        'scope' => env('RANKAST_AUTHOR_SCOPE'),
        'filter' => [],
        'limit' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Immagini
    |--------------------------------------------------------------------------
    |
    | Le copertine e le immagini dentro l'articolo vengono scaricate dentro
    | il tuo sito: il giorno che smetti con Rankast gli articoli restano con
    | le loro figure. Stesso indirizzo di partenza = stesso file, non si
    | scarica due volte.
    |
    | `store_as` dice cosa scrivere nella colonna della copertina: "url"
    | l'indirizzo completo, "path" il percorso sul disco.
    |
    */

    'media' => [
        'disk' => env('RANKAST_MEDIA_DISK', 'public'),
        'path' => env('RANKAST_MEDIA_PATH', 'rankast'),
        'store_as' => env('RANKAST_MEDIA_STORE_AS', 'url'),
        'localize_inline' => env('RANKAST_MEDIA_LOCALIZE', true),
        'max_bytes' => (int) env('RANKAST_MEDIA_MAX_BYTES', 12 * 1024 * 1024),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sitemap
    |--------------------------------------------------------------------------
    |
    | Rankast la legge per capire com'è fatto il sito. Se non la dichiari
    | prova /sitemap.xml.
    |
    */

    'sitemap' => env('RANKAST_SITEMAP_URL'),

    /*
    |--------------------------------------------------------------------------
    | Abbinamento
    |--------------------------------------------------------------------------
    |
    | Laravel non ha un pannello come WordPress, quindi il codice monouso lo
    | genera `php artisan rankast:pair`. `user` è l'utente a cui si lega
    | l'abbinamento (email, username o id): è l'autore di ripiego ed è
    | l'utente che il connector "diventa" mentre scrive, così observer,
    | policy ed eventi tuoi vedono una persona e non un ospite.
    |
    */

    'pairing' => [
        'user' => env('RANKAST_PAIRING_USER'),
        'ttl' => 600,
    ],

    /*
    |--------------------------------------------------------------------------
    | Dove il connector tiene le sue cose
    |--------------------------------------------------------------------------
    |
    | Una tabella sola (scope, chiave, valore): token, utente abbinato,
    | riferimenti degli articoli, immagini già scaricate. Non nei file di
    | configurazione, che vengono messi in cache.
    |
    */

    'table' => env('RANKAST_TABLE', 'rankast_store'),

    'connection' => env('RANKAST_CONNECTION'),

];
