# Contratto HTTP — Rankast Connector per Laravel ↔ piattaforma

Pacchetto Composer `rankast/laravel-connector`, installato nell'applicazione
Laravel del cliente. Espone un gruppo di rotte sotto un prefisso
configurabile (`RANKAST_ROUTE_PREFIX`, default `rankast/v1`):

```
{site}/rankast/v1/<azione>
```

Tutte le risposte sono JSON. Errori: `{"code": "<snake_case>", "message": "<leggibile, in italiano>"}`
con lo stato HTTP giusto, come il plugin di Joomla 3.

**La differenza con WordPress e Joomla.** Lì l'articolo sta sempre nella stessa
tabella con le stesse colonne. In Laravel no: il modello degli articoli, le sue
colonne, le relazioni e il modo di dire "pubblicato" cambiano da applicazione a
applicazione. Quindi il connector ha una **mappatura** in `config/rankast.php`
(più `.env`), e `GET /diagnostics` racconta alla piattaforma com'è fatta questa
applicazione prima di pubblicarci sopra. Se la mappatura non è a posto, il
connector lo dice (`rankast_mapping_broken`) invece di scrivere a caso.

## Autenticazione

- Header **`X-Rankast-Token: <token>`**. MAI `Authorization`: su molti hosting in
  CGI quell'header non arriva fino a PHP.
- Fallback se un proxy toglie gli header custom: campo `rankast_token` nel corpo
  JSON (solo POST).
- Il pacchetto salva solo l'HMAC del token (`hash_hmac('sha256', $token, APP_KEY)`)
  e confronta a tempo costante.
- Le richieste autenticate girano come l'utente Laravel dell'abbinamento
  (`Auth::setUser()`): observer, policy ed eventi dell'applicazione vedono una
  persona, non un ospite.
- Token assente/errato → 401 `rankast_unauthorized`. Non abbinato → 401
  `rankast_not_paired`.
- Pacchetto assente, spento (`RANKAST_ENABLED=false`) o prefisso diverso:
  risponde l'applicazione del cliente, non noi (nessun `code`). L'adapter lo
  riconosce e lo dice al cliente come `rankast_no_connector`.

## Abbinamento (pairing)

Laravel non ha un pannello come WordPress: il codice lo genera artisan.

1. Il cliente lancia `php artisan rankast:pair` (eventualmente
   `--as=redazione@sito.it` per legarlo a un utente). Il comando stampa un
   **codice monouso** (`XXXX-XXXX-XXXX`, maiuscole e cifre senza 0/O/1/I), valido
   dieci minuti, e il link già pronto
   `{app_url}/connetti/laravel?site_url=<APP_URL>&connector_url=<base delle rotte>&code=<codice>`.
   Se la mappatura non è a posto il comando si rifiuta di generarlo (`--force`
   per insistere).
2. Il cliente apre il link, sceglie il sito web su Rankast e conferma.
3. La piattaforma chiama server-to-server:

`POST /pair` (pubblico, validato dal codice, throttle 30/min)
```json
{"code": "ABCD-EFGH-JKLM", "platform": "rankast", "callback_site_id": 12}
```
Risposta 200:
```json
{
  "token": "<64 caratteri esadecimali>",
  "site_url": "https://blog.example.com",
  "connector_url": "https://blog.example.com/rankast/v1",
  "user": {"id": 7, "username": "redazione@blog.example.com", "display_name": "Redazione Blog"},
  "connector_version": "1.0.0",
  "laravel_version": "12.30.1",
  "php_version": "8.3.12",
  "model": "App\\Models\\Post"
}
```
`connector_url` è la base delle rotte come la vede l'applicazione: la piattaforma
se la segna e la riusa, così un prefisso personalizzato
(`RANKAST_ROUTE_PREFIX`) non si deve indovinare a ogni pubblicazione.

Il codice si consuma al primo uso (anche se poi la piattaforma fallisce). Codice
scaduto o già usato → 400 `rankast_invalid_code`. Un nuovo abbinamento sostituisce
il token precedente. Rate limit: 10 tentativi falliti/ora per IP → 429
`rankast_rate_limited`.

## Diagnosi

`GET /diagnostics` (auth) → 200
```json
{
  "connector_version": "1.0.0",
  "laravel_version": "12.30.1",
  "php_version": "8.3.12",
  "site_url": "https://blog.example.com",
  "app_env": "production",
  "preset": null,
  "model": "App\\Models\\Post",
  "table": "posts",

  "mapping": {
    "ok": true,
    "problems": [],
    "warnings": ["Nessuna colonna per la meta description: …"],
    "fields": {"title": "title", "slug": "slug", "body": "body", "excerpt": "excerpt",
               "meta_description": null, "published_at": "published_at",
               "author": "user_id", "cover": "featured_image", "cover_alt": null, "ref": null},
    "status": {"strategy": "published_at", "column": null, "scheduling": true},
    "categories": {"model": "App\\Models\\Category", "relation": "categories", "column": null},
    "tags": {"model": "App\\Models\\Tag", "relation": "tags"},
    "authors": {"model": "App\\Models\\User", "username": "email"}
  },

  "user": {"id": 7, "username": "redazione@blog.example.com", "display_name": "Redazione Blog",
           "can": {"create": true, "publish": true, "create_categories": true}},
  "authors": [{"id": 7, "username": "redazione@blog.example.com", "display_name": "Redazione Blog"}],
  "categories": [{"id": 12, "name": "Sicurezza", "slug": "sicurezza", "parent": null}],
  "tags_count": 42,
  "media": {"disk": "public", "path": "rankast", "writable": true, "store_as": "url"},
  "sitemap": {"url": "https://blog.example.com/sitemap.xml", "provider": "file"},

  "capabilities": {"categories": true, "create_categories": true, "authors": true,
                   "tags": true, "scheduling": false}
}
```

- `mapping.problems` non vuoto = **non si può pubblicare**: sono errori di
  configurazione (modello che non esiste, colonna configurata che non c'è,
  strategia degli stati senza colonna). L'adapter li mostra come errori del
  canale.
- `mapping.warnings` = si pubblica, ma qualcosa non arriverà sul sito (nessuna
  colonna per la copertina, nessun autore, ...). Avvisi, non errori.
- `capabilities.scheduling` false = questa applicazione non sa programmare
  un'uscita futura: Rankast la tiene in coda e pubblica al momento giusto.
- `sitemap.provider`: `config` | `file` | `spatie` | `none`.
- Qui non c'è niente di segreto: nessun token, nessuna credenziale, nessun dato
  degli utenti del sito oltre alla lista degli autori.

## Sonda di scrittura (health check)

`POST /probe` (auth) → crea un articolo in bozza con i modelli del cliente e lo
cancella (`forceDelete`, quindi niente residui nemmeno con i SoftDeletes).
Risposta 200 `{"ok": true, "created_id": 123, "deleted": true}`. Qualsiasi
fallimento → 500 `rankast_probe_failed` con il motivo vero appresso (è quasi
sempre una colonna obbligatoria che la mappatura non riempie).

## Articoli

Riferimento esterno = stringa della piattaforma (es. `draft-381`). È la chiave
di idempotenza. Sta nella colonna configurata in `content.fields.ref`, se il
cliente ne ha una (così si vede dal suo pannello), altrimenti nello scaffale
`ref` della tabella del connector.

`GET /posts/by-ref/{ref}` (auth) → 200
`{"id": 55, "url": "…", "status": "publish|future|draft", "ref": "draft-381"}`
oppure 404 `rankast_not_found`. Se l'articolo è stato cancellato dal pannello del
cliente il riferimento si dimentica, e la pubblicazione successiva ne scrive uno
nuovo invece di cercare un record che non c'è.

`POST /posts` (auth) — crea o aggiorna (upsert per `ref`):
```json
{
  "ref": "draft-381",
  "title": "Backup di WordPress: la guida",
  "slug": "backup-wordpress",
  "content": "<p>HTML già pronto</p>",
  "excerpt": "Testo breve opzionale",
  "status": "publish",
  "date_gmt": "2026-11-24T08:00:00Z",
  "author": "redazione@blog.example.com",
  "categories": [12],
  "tags": ["Laravel", "Backup"],
  "meta_description": "…",
  "featured_image": {"url": "https://app.rankast.ai/…/cover.jpg", "alt": "…"}
}
```
- `status`: `draft` | `publish` | `future`. Con `future` è obbligatorio
  `date_gmt`, nel futuro, e serve che l'applicazione sappia programmare:
  altrimenti 422 `rankast_no_scheduling` (e Rankast tiene l'uscita in coda).
- `date_gmt` è UTC, ISO 8601. Come lo scrive l'applicazione dipende dalla
  strategia degli stati: data sola, colonna di stato, booleano o nessuno stato.
- `author`: il campo `username` della diagnosi (email, username o slug: lo
  decide la mappatura). Se non esiste → 422 `rankast_unknown_author`, mai un
  ripiego silenzioso su qualcun altro. Assente: firma l'utente dell'abbinamento.
- `categories`: id esistenti del modello delle categorie; id inesistente o lista
  vuota → 422 `rankast_unknown_category`. Se l'applicazione non ha categorie, il
  campo si ignora e `capabilities.categories` è false.
- `tags`: nomi; quelli che non esistono li crea (`tags.create`). Con
  spatie/laravel-tags passa da `syncTags()`.
- `meta_description` va nella colonna mappata; se non c'è, non si scrive.
- `featured_image` viene **scaricata dentro il sito** (disco e cartella
  configurabili, default `public/rankast`) e scritta nella colonna della
  copertina come URL o come percorso (`media.store_as`). Stesso indirizzo =
  stesso file. Anche le immagini dentro l'articolo ospitate da Rankast vengono
  portate nel sito: il giorno che il cliente se ne va, gli articoli restano con
  le loro figure. Le immagini di terzi si lasciano dove sono.
- Lo slug si libera da solo (`-2`, `-3`…), così un indirizzo già preso non
  diventa un articolo non uscito. Se il modello del cliente genera lo slug da sé
  (`write_slug: false`), il connector non lo tocca.
- Si scrive passando dai modelli Eloquent del cliente, non con query dirette:
  observer, eventi, cast e mutator si comportano come sempre. Tutto in una
  transazione: categorie, tag e riferimento o ci sono tutti o non c'è l'articolo.
- Risposta 201 se creato, 200 se aggiornato:
```json
{"id": 55, "url": "https://blog.example.com/blog/backup-wordpress", "status": "publish", "ref": "draft-381", "created": true}
```

## Categorie e autori

`GET /categories` (auth) → `{"data": [{"id": 12, "name": "…", "slug": "…", "parent": null}]}`
`POST /categories` (auth) `{"name": "Backup"}` → 201 se creata, 200 se esisteva già
con quel nome: `{"id": 31, "name": "Backup", "slug": "backup", "created": true}`.
Serve quando il cliente aggiunge un argomento che sul sito non ha ancora una
categoria. Se `categories.create` è false → 422 `rankast_categories_readonly`.

`GET /authors` (auth) → `{"data": [{"id": 7, "username": "…", "display_name": "…"}]}`
(massimo `authors.limit`, filtrati da `authors.scope` / `authors.filter`: è il
cliente a decidere chi può firmare, non noi).

`GET /recent?limit=20` (auth) → `{"data": [{"titolo": "…", "slug": "…", "url": "…", "meta_description": "…"}]}`

## Disconnessione

`POST /disconnect` (auth) → 200 `{"ok": true}`: cancella il token. Lo stesso lo fa
`php artisan rankast:disconnect`. Il pacchetto resta installato.

## Codici di errore

| codice | stato | quando |
| --- | --- | --- |
| `rankast_unauthorized` | 401 | token assente o sbagliato |
| `rankast_not_paired` | 401 | sito non abbinato |
| `rankast_invalid_code` | 400 | codice scaduto, inventato o già usato |
| `rankast_rate_limited` | 429 | troppi tentativi di abbinamento falliti |
| `rankast_not_found` | 404 | nessun articolo con quel riferimento |
| `rankast_mapping_broken` | 422 | la mappatura non permette di scrivere |
| `rankast_unknown_author` | 422 | autore inesistente |
| `rankast_unknown_category` | 422 | categoria inesistente o assente |
| `rankast_no_scheduling` | 422 | l'applicazione non sa programmare |
| `rankast_bad_status` / `rankast_bad_date` / `rankast_missing_date` / `rankast_missing_ref` | 422 | richiesta malformata |
| `rankast_categories_readonly` | 422 | creazione categorie disattivata |
| `rankast_invalid_payload` | 422 | validazione della richiesta |
| `rankast_write_failed` | 422 | il database ha rifiutato il salvataggio |
| `rankast_probe_failed` | 500 | la prova di scrittura è fallita |

## Distribuzione e aggiornamenti

Il pacchetto sta su Packagist: `composer require rankast/laravel-connector`, e si
aggiorna con `composer update`. Non ci sono endpoint di download come per
WordPress e Joomla, perché in Laravel gli aggiornamenti li fa Composer.

La versione pubblicata è il tag git del repository, e deve coincidere con
`Rankast\Connector\Diagnostics::VERSION` (è quella che finisce nella diagnosi e
che la piattaforma mostra nei dettagli del canale).

## Quello che Laravel non fa da sé

- **Nessun pannello**: l'abbinamento passa da artisan, quindi serve accesso
  shell (o un deploy che lo esegua). Non è un plugin che si installa col mouse.
- **Nessuno schema standard**: senza mappatura il connector non sa dove
  scrivere. `rankast:check` è il modo di saperlo prima di pubblicare.
- **Sitemap**: non è nativa. Se il cliente non ne ha una, Rankast legge meno
  informazioni sul sito.
- **Manutenzione**: con `php artisan down` le rotte del connector non
  rispondono, quindi non si pubblica finché il sito resta giù.
