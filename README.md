# Rankast Connector per Laravel

Collega la tua applicazione Laravel a [Rankast](https://rankast.ai): gli
articoli nascono su Rankast e finiscono nei **tuoi** modelli, con i tuoi
observer, i tuoi eventi e le tue policy. Niente API generica, niente copia e
incolla.

In WordPress un articolo sta sempre in `wp_posts`. In Laravel no: il modello, le
colonne, le relazioni e il modo di dire "pubblicato" sono diversi in ogni
applicazione. Per questo il connector ha una mappatura: gli dici dov'è il tuo
contenuto, una volta, e lui scrive lì.

Requisiti: PHP 8.1+, Laravel 10, 11 o 12.

## Installazione

```bash
composer require rankast/laravel-connector
php artisan vendor:publish --tag=rankast-config
php artisan migrate
```

La migrazione crea una tabella sola (`rankast_store`): token, utente abbinato,
riferimenti degli articoli, immagini già scaricate.

## Configurazione

### Il caso facile

Se il tuo blog ha le convenzioni che si usano di solito, basta una riga:

```dotenv
RANKAST_MODEL="App\Models\Post"
```

Il connector guarda la tabella del modello e riconosce da sé `title`, `slug`,
`body`, `excerpt`, `meta_description`, `published_at`, `user_id`,
`featured_image`, e le relazioni `categories()` e `tags()`. Verifica che abbia
capito bene:

```bash
php artisan rankast:check
```

### Un preset

Se il blog è uno dei pacchetti noti:

```dotenv
RANKAST_PRESET=canvas   # austintoddj/canvas
RANKAST_PRESET=wink     # themsaid/wink
RANKAST_PRESET=blog     # App\Models\Post con categories()/tags()
```

I preset sono un punto di partenza, non una garanzia: `rankast:check` dice se
combaciano col tuo database. Quello che scrivi in `config/rankast.php` vince
sempre sul preset.

### Uno schema tutto tuo

In `config/rankast.php`, campo per campo. In ogni casella: `null` = "cercala
da te", `false` = "non ce l'ho, non scriverla", `"nome_colonna"` = usa questa.

```php
'content' => [
    'model' => App\Models\Articolo::class,
    'fields' => [
        'title' => 'headline',
        'slug' => 'url_key',
        'body' => 'corpo_html',
        'excerpt' => false,          // questa app non ce l'ha
        'meta_description' => 'seo_desc',
        'published_at' => 'data_uscita',
        'author' => 'redattore_id',
        'cover' => 'immagine',
        'ref' => 'rankast_ref',      // opzionale: così lo vedi dal tuo pannello
    ],
    'status' => [
        'strategy' => 'column',
        'column' => 'stato',
        'values' => ['draft' => 'bozza', 'publish' => 'pubblicato', 'future' => 'programmato'],
    ],
    'url' => 'https://sito.it/notizie/{slug}',
],
```

Le quattro strategie per gli stati:

| strategia | com'è fatta l'app |
| --- | --- |
| `published_at` | la data decide: vuota = bozza, futura = programmato |
| `column` | una colonna di stato coi suoi valori |
| `boolean` | una colonna vero/falso, più la data |
| `none` | nessuno stato: esce tutto pubblicato |

Se non ne scegli una, la indovina lui: colonna di stato se c'è, altrimenti
booleana, altrimenti la data.

### Le altre cose che si configurano

| chiave `.env` | a cosa serve |
| --- | --- |
| `RANKAST_ROUTE_PREFIX` | la base delle rotte del connector (default `rankast/v1`) |
| `RANKAST_ENABLED` | a `false` il connector non registra nulla |
| `RANKAST_AUTHOR_MODEL` / `RANKAST_AUTHOR_USERNAME` | chi può firmare e con che campo si chiama |
| `RANKAST_AUTHOR_SCOPE` | uno scope del tuo modello: solo quegli utenti sono autori |
| `RANKAST_CATEGORY_RELATION` / `RANKAST_CATEGORY_COLUMN` | dove vive la categoria dell'articolo |
| `RANKAST_CATEGORY_CREATE` | se Rankast può creare categorie nuove |
| `RANKAST_TAG_RELATION` / `RANKAST_TAG_CREATE` | i tag (con spatie/laravel-tags funziona così com'è) |
| `RANKAST_MEDIA_DISK` / `RANKAST_MEDIA_PATH` | dove finiscono le immagini scaricate |
| `RANKAST_MEDIA_STORE_AS` | nella colonna della copertina: `url` o `path` |
| `RANKAST_URL_PATTERN` / `RANKAST_URL_ROUTE` / `RANKAST_URL_ACCESSOR` | come si costruisce l'indirizzo di un articolo |
| `RANKAST_SITEMAP_URL` | la tua sitemap, se non è `/sitemap.xml` |
| `RANKAST_PAIRING_USER` | l'utente a cui legare l'abbinamento |
| `RANKAST_TABLE` / `RANKAST_CONNECTION` | tabella e connessione del connector |

Il file pubblicato è commentato riga per riga: è lui la documentazione completa.

## Collegare il sito a Rankast

```bash
php artisan rankast:pair --as=redazione@tuosito.it
```

Stampa un codice monouso (dieci minuti) e il link da aprire su Rankast. Scegli
il sito web, confermi, e Rankast scambia il codice con un token: del token
resta qui solo un HMAC, e dal browser non passa mai.

L'utente di `--as` è l'autore di ripiego ed è l'utente che il connector
"diventa" mentre scrive: i tuoi observer, le tue policy e i tuoi eventi vedono
una persona vera, non un ospite.

Per scollegare: `php artisan rankast:disconnect` (o dalla pagina Canali di
Rankast).

## I tre comandi

```bash
php artisan rankast:check         # come ho capito la tua applicazione, e cosa non torna
php artisan rankast:check --json  # la diagnosi completa, la stessa che legge Rankast
php artisan rankast:pair          # il codice per abbinare il sito
php artisan rankast:disconnect    # cancella il token
```

## Cosa fa, in pratica

- **Pubblica e ripubblica senza duplicati**: l'idempotenza sta sul riferimento
  Rankast dell'articolo, quindi un retry aggiorna lo stesso record.
- **Non ripiega mai in silenzio**: autore che non esiste, categoria che non
  esiste, stato che la tua app non sa fare sono errori che tornano a Rankast,
  non scelte prese al posto tuo.
- **Porta le immagini dentro al tuo sito**: copertine e figure nel corpo
  dell'articolo vengono scaricate sul tuo disco. Il giorno che smetti con
  Rankast, i tuoi articoli restano interi.
- **Scrive dai tuoi modelli**, in transazione: cast, mutator, observer, eventi,
  slug generati da te si comportano come sempre.
- **Non tocca nient'altro**: nessun middleware globale, nessuna rotta tua
  modificata, nessun observer registrato.

## Quando la mappatura non basta

Se il tuo contenuto non si descrive con colonne (file, API esterna, modello con
una logica sua), implementa l'interfaccia e rilegala nel container:

```php
use Rankast\Connector\Content\ContentRepository;

$this->app->bind(ContentRepository::class, MioRepository::class);
```

Abbinamento, token, rotte e diagnosi continuano a funzionare come sono.

## Sicurezza

Il token sta nel database solo come HMAC con `APP_KEY`. Le rotte del connector
non hanno sessione né CSRF: si autenticano col token, nell'header
`X-Rankast-Token`. La diagnosi non espone credenziali, e la lista degli autori
la filtri tu con `authors.scope`.

Trovato un problema di sicurezza? Scrivi a supporto@rankast.ai, non aprire una
issue pubblica.

## Il contratto

`CONTRACT.md` ha tutti gli endpoint, le risposte e i codici di errore: è il
documento che la piattaforma e questo pacchetto si sono promessi.

## Licenza

MIT.
