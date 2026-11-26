<?php

namespace Rankast\Connector\Console;

use Illuminate\Console\Command;
use Rankast\Connector\Content\Mapping;
use Rankast\Connector\Content\Presets;
use Rankast\Connector\Diagnostics;
use Rankast\Connector\Media\Images;
use Rankast\Connector\Pairing;

/**
 * Dice come il connector ha capito questa applicazione: quale modello,
 * quali colonne, quali relazioni, cosa non torna.
 *
 * È il comando da lanciare dopo ogni modifica a config/rankast.php, prima
 * di abbinare e prima di dare la colpa a Rankast.
 */
class CheckCommand extends Command
{
    protected $signature = 'rankast:check {--json : Stampa la diagnosi completa, la stessa che legge Rankast}';

    protected $description = 'Controlla la mappatura dei contenuti di questa applicazione';

    public function handle(Mapping $mapping, Pairing $pairing, Images $images, Diagnostics $diagnostics): int
    {
        if ($this->option('json')) {
            $this->line(json_encode($diagnostics->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $mapping->problems() === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();
        $this->components->twoColumnDetail('<options=bold>Rankast Connector</>', Diagnostics::VERSION);
        $this->components->twoColumnDetail('Preset', $mapping->config('preset') ?: 'nessuno ('.implode(', ', array_keys(Presets::all())).')');
        $this->components->twoColumnDetail('Modello', $mapping->configuredModel() ?: '<fg=red>non configurato</>');
        $this->components->twoColumnDetail('Tabella', $mapping->table());
        $this->components->twoColumnDetail('Abbinato a Rankast', $pairing->isPaired() ? '<fg=green>sì</>' : 'no');

        $user = $pairing->user();
        $this->components->twoColumnDetail('Utente dell\'abbinamento', $user ? (string) $user->getKey() : '<fg=yellow>nessuno</>');

        $this->newLine();
        $this->line('<options=bold>Colonne</>');

        foreach ($mapping->fields() as $field => $column) {
            $this->components->twoColumnDetail($field, $column ?? '<fg=gray>—</>');
        }

        $this->newLine();
        $this->line('<options=bold>Stati</>');
        $this->components->twoColumnDetail('strategia', $mapping->statusStrategy());
        $this->components->twoColumnDetail('colonna', $mapping->statusColumn() ?? '<fg=gray>—</>');
        $this->components->twoColumnDetail('bozza / pubblicato / programmato', implode(' / ', [
            var_export($mapping->statusValue('draft'), true),
            var_export($mapping->statusValue('publish'), true),
            var_export($mapping->statusValue('future'), true),
        ]));
        $this->components->twoColumnDetail('uscite programmate', $mapping->supportsScheduling() ? 'le fa il sito' : 'le tiene Rankast');

        $this->newLine();
        $this->line('<options=bold>Relazioni</>');
        $this->components->twoColumnDetail('categorie', $mapping->hasCategories()
            ? ($mapping->categoryRelation() ?? 'colonna '.$mapping->categoryColumn()).' → '.($mapping->categoryModel() ?? '?')
            : '<fg=gray>nessuna</>');
        $this->components->twoColumnDetail('tag', $mapping->hasTags()
            ? $mapping->tagRelation().' → '.($mapping->tagModel() ?? '?')
            : '<fg=gray>nessuno</>');
        $this->components->twoColumnDetail('autori', $mapping->hasAuthors()
            ? ($mapping->authorModel().' per '.$mapping->authorUsernameField())
            : '<fg=gray>nessuno</>');

        $this->newLine();
        $this->line('<options=bold>Immagini</>');
        $media = $images->diagnostics();
        $this->components->twoColumnDetail('disco', $media['disk'].' / '.$media['path']);
        $this->components->twoColumnDetail('scrivibile', $media['writable'] ? '<fg=green>sì</>' : '<fg=red>no</>');

        $problems = $mapping->problems();
        $warnings = $mapping->warnings();

        $this->newLine();

        foreach ($warnings as $warning) {
            $this->components->warn($warning);
        }

        if ($problems === []) {
            $this->components->info('La mappatura è a posto: Rankast può pubblicare qui.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->components->error($problem);
        }

        return self::FAILURE;
    }
}
