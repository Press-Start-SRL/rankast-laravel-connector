<?php

namespace Rankast\Connector\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * Lo schema che nessuno indovinerebbe: colonne con nomi propri e uno stato
 * a parole. Serve a provare che con la configurazione a mano si pubblica
 * comunque.
 */
class Articolo extends Model
{
    protected $table = 'articoli';

    protected $guarded = [];

    protected $casts = ['data_uscita' => 'datetime'];
}
