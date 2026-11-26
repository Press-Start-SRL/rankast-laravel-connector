<?php

namespace Rankast\Connector\Console;

use Illuminate\Console\Command;
use Rankast\Connector\Pairing;

/**
 * Scollega il sito: il token non vale più. Il pacchetto resta installato e
 * si può riabbinare quando si vuole.
 */
class DisconnectCommand extends Command
{
    protected $signature = 'rankast:disconnect';

    protected $description = 'Scollega questo sito da Rankast (cancella il token)';

    public function handle(Pairing $pairing): int
    {
        if (! $pairing->isPaired()) {
            $this->components->info('Questo sito non è collegato a Rankast.');

            return self::SUCCESS;
        }

        $pairing->disconnect();
        $this->components->info('Scollegato: il token non vale più. Per riabbinare: php artisan rankast:pair');

        return self::SUCCESS;
    }
}
