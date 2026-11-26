<?php

namespace Rankast\Connector\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Rankast\Connector\Store;
use Throwable;

/**
 * Le immagini degli articoli vengono portate dentro al sito del cliente:
 * copertine e figure nel corpo. Il giorno che smette con Rankast gli
 * articoli restano con le loro immagini, e non ci sono hotlink verso di noi.
 *
 * Stesso indirizzo di partenza = stesso file: la corrispondenza sta nello
 * scaffale `media` del connector, così una ripubblicazione non riempie il
 * disco di copie.
 */
class Images
{
    public function __construct(
        private readonly Store $store,
        private readonly array $config,
    ) {}

    /**
     * Scarica un'immagine e restituisce come riferirla.
     *
     * @return array{path: string, url: string}|null null = non si è potuta scaricare
     */
    public function fetch(string $url): ?array
    {
        $url = trim($url);

        if ($url === '' || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $key = hash('sha256', $url);
        $known = $this->store->get('media', $key);

        if (is_string($known) && $known !== '' && $this->disk()->exists($known)) {
            return $this->describe($known);
        }

        $body = $this->download($url);

        if ($body === null) {
            return null;
        }

        $extension = $this->extension($body) ?? $this->extensionFromUrl($url);

        if ($extension === null) {
            return null;
        }

        $path = $this->folder().'/'.$this->filename($url, $key, $extension);

        try {
            $this->disk()->put($path, $body);
        } catch (Throwable) {
            return null;
        }

        $this->store->set('media', $key, $path);

        return $this->describe($path);
    }

    /**
     * Le immagini dell'articolo ospitate da Rankast diventano immagini del
     * sito. Quelle di altri (cdn del cliente, terze parti) si lasciano dove
     * sono: non sono nostre da copiare.
     */
    public function localize(string $html, string $appUrl): string
    {
        if (! ($this->config['localize_inline'] ?? true) || $html === '') {
            return $html;
        }

        $host = parse_url($appUrl, PHP_URL_HOST);

        if (! $host) {
            return $html;
        }

        return (string) preg_replace_callback(
            '#(<img\b[^>]*?\bsrc=["\'])([^"\']+)(["\'])#i',
            function (array $m) use ($host) {
                if (! str_contains(Str::lower($m[2]), Str::lower($host))) {
                    return $m[0];
                }

                $local = $this->fetch($m[2]);

                return $local ? $m[1].$local['url'].$m[3] : $m[0];
            },
            $html,
        );
    }

    /** Il disco è scrivibile? Lo si prova davvero, non si indovina. */
    public function writable(): bool
    {
        $probe = $this->folder().'/.rankast-probe';

        try {
            $this->disk()->put($probe, 'ok');
            $ok = $this->disk()->exists($probe);
            $this->disk()->delete($probe);

            return $ok;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{disk: string, path: string, writable: bool, store_as: string} */
    public function diagnostics(): array
    {
        return [
            'disk' => (string) ($this->config['disk'] ?? 'public'),
            'path' => $this->folder(),
            'writable' => $this->writable(),
            'store_as' => (string) ($this->config['store_as'] ?? 'url'),
        ];
    }

    /** Quello che va scritto nella colonna della copertina. */
    public function reference(array $image): string
    {
        return ($this->config['store_as'] ?? 'url') === 'path' ? $image['path'] : $image['url'];
    }

    /** @return array{path: string, url: string} */
    private function describe(string $path): array
    {
        $url = $path;

        try {
            $url = $this->disk()->url($path);
        } catch (Throwable) {
            // Disco senza URL pubblico (local non linkato): resta il percorso,
            // che è comunque quello che il sito usa per servirla.
        }

        return ['path' => $path, 'url' => $url];
    }

    private function download(string $url): ?string
    {
        $max = (int) ($this->config['max_bytes'] ?? 12 * 1024 * 1024);

        try {
            $response = Http::timeout(30)
                ->connectTimeout(10)
                ->withHeaders(['User-Agent' => 'Rankast-Connector/1.0'])
                ->get($url);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();

        return $body !== '' && strlen($body) <= $max ? $body : null;
    }

    /** L'estensione dal contenuto, non dal nome: il nome lo scrive chiunque. */
    private function extension(string $body): ?string
    {
        $info = @getimagesizefromstring($body);

        return match ($info['mime'] ?? null) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/avif' => 'avif',
            default => null,
        };
    }

    private function extensionFromUrl(string $url): ?string
    {
        $extension = Str::lower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg'], true)
            ? ($extension === 'jpeg' ? 'jpg' : $extension)
            : null;
    }

    private function filename(string $url, string $key, string $extension): string
    {
        $base = Str::slug(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME));
        $base = $base !== '' ? Str::limit($base, 60, '') : 'immagine';

        return $base.'-'.substr($key, 0, 8).'.'.$extension;
    }

    private function folder(): string
    {
        return trim((string) ($this->config['path'] ?? 'rankast'), '/') ?: 'rankast';
    }

    private function disk(): Filesystem
    {
        return Storage::disk($this->config['disk'] ?? 'public');
    }
}
