<?php

namespace Rankast\Connector\Console;

use Illuminate\Console\Command;
use Rankast\Connector\Content\Mapping;
use Rankast\Connector\Http\Controllers\PairController;
use Rankast\Connector\Pairing;

/**
 * Il codice monouso per abbinare il sito a Rankast.
 *
 * In WordPress e Joomla lo mostra il pannello del plugin; qui non c'è un
 * pannello, quindi lo stampa questo comando. Il codice vale dieci minuti,
 * si consuma al primo uso e sostituisce quello precedente.
 */
class PairCommand extends Command
{
    protected $signature = 'rankast:pair
        {--as= : Utente a cui legare l\'abbinamento (email, username o id); è anche l\'autore di ripiego}
        {--force : Genera il codice anche se la mappatura dei contenuti non è a posto}';

    protected $description = 'Genera il codice per collegare questo sito a Rankast';

    public function handle(Pairing $pairing, Mapping $mapping): int
    {
        $problems = $mapping->problems();

        if ($problems !== []) {
            $this->components->error('La mappatura dei contenuti non è a posto:');

            foreach ($problems as $problem) {
                $this->line('  • '.$problem);
            }

            $this->newLine();
            $this->line('Sistemala in config/rankast.php e controlla con "php artisan rankast:check".');

            if (! $this->option('force')) {
                return self::FAILURE;
            }

            $this->newLine();
            $this->components->warn('Si va avanti comunque (--force): Rankast collegherà il sito ma non potrà pubblicare.');
        }

        $pair = $pairing->newCode($this->option('as'));
        $siteUrl = rtrim((string) config('app.url'), '/');
        $appUrl = rtrim((string) config('rankast.app_url'), '/');
        $connectorUrl = PairController::connectorUrl();
        $link = $appUrl.'/connetti/laravel?site_url='.urlencode($siteUrl)
            .'&connector_url='.urlencode($connectorUrl)
            .'&code='.urlencode($pair['code']);
        $minuti = (int) ceil(($pair['expires'] - time()) / 60);

        $this->newLine();
        $this->components->twoColumnDetail('<fg=green;options=bold>Codice</>', '<options=bold>'.$pair['code'].'</>');
        $this->components->twoColumnDetail('Vale', $minuti.' minuti, un uso solo');
        $this->components->twoColumnDetail('Indirizzo del sito', $siteUrl);
        $this->components->twoColumnDetail('Rotte del connector', $connectorUrl);
        $this->components->twoColumnDetail('Autore di ripiego', $pair['user']['display_name'] ?? '<fg=yellow>nessuno</>');
        $this->newLine();
        $this->line('Apri questo link e conferma su Rankast:');
        $this->line('  <fg=cyan>'.$link.'</>');
        $this->newLine();

        if (! $pair['user'] && $mapping->hasAuthors()) {
            $this->components->warn('Nessun utente legato all\'abbinamento: usa --as=email@tua, o imposta RANKAST_PAIRING_USER, se vuoi che gli articoli abbiano una firma.');
        }

        if (str_contains($siteUrl, 'localhost') || str_contains($siteUrl, '127.0.0.1') || str_contains($siteUrl, '.test')) {
            $this->components->warn('APP_URL punta a un indirizzo locale: Rankast deve poter raggiungere questo sito da internet per completare l\'abbinamento.');
        }

        return self::SUCCESS;
    }
}
