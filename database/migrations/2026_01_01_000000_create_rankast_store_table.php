<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo scaffale del connector: una tabella (scope, chiave, valore).
 *
 * Ci stanno il token (solo l'HMAC), l'utente abbinato, la corrispondenza
 * fra i riferimenti di Rankast e gli id dei tuoi articoli, le immagini già
 * scaricate e i tentativi di abbinamento falliti. Niente nei file di
 * configurazione, che `config:cache` congela.
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = (string) config('rankast.table', 'rankast_store');

        Schema::connection(config('rankast.connection'))->create($name, function (Blueprint $table) {
            $table->id();
            $table->string('scope', 32);
            $table->string('k', 191);
            $table->text('v')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['scope', 'k']);
        });
    }

    public function down(): void
    {
        Schema::connection(config('rankast.connection'))
            ->dropIfExists((string) config('rankast.table', 'rankast_store'));
    }
};
