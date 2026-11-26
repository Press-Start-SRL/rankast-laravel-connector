<?php

namespace Rankast\Connector\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Rankast\Connector\Pairing;
use Rankast\Connector\RankastServiceProvider;
use Rankast\Connector\Tests\Fixtures\Category;
use Rankast\Connector\Tests\Fixtures\Post;
use Rankast\Connector\Tests\Fixtures\User;

abstract class TestCase extends Orchestra
{
    protected string $token;

    protected function getPackageProviders($app): array
    {
        return [RankastServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.url', 'https://blog.test');
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('filesystems.disks.public', [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => 'https://blog.test/storage',
            'visibility' => 'public',
            'throw' => false,
        ]);

        // Il caso normale: il modello e nient'altro. Le colonne le trova lui.
        $app['config']->set('rankast.content.model', Post::class);
        $app['config']->set('rankast.content.url', 'https://blog.test/blog/{slug}');
        $app['config']->set('rankast.authors.model', User::class);
        $app['config']->set('rankast.authors.fields.username', 'email');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->tables();
    }

    /** Le tabelle di un'applicazione qualsiasi, quella che ci ospita. */
    protected function tables(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->boolean('is_editor')->default(true);
            $table->timestamps();
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('slug')->nullable();
            $table->text('body')->nullable();
            $table->text('excerpt')->nullable();
            $table->string('meta_description')->nullable();
            $table->string('featured_image')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->timestamps();
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->timestamps();
        });

        Schema::create('category_post', function (Blueprint $table) {
            $table->unsignedBigInteger('post_id');
            $table->unsignedBigInteger('category_id');
        });

        Schema::create('post_tag', function (Blueprint $table) {
            $table->unsignedBigInteger('post_id');
            $table->unsignedBigInteger('tag_id');
        });

        // Lo schema strano, per la mappatura a mano.
        Schema::create('articoli', function (Blueprint $table) {
            $table->id();
            $table->string('headline_txt');
            $table->string('url_key')->nullable();
            $table->text('copy_html')->nullable();
            $table->string('state_code')->default('bozza');
            $table->timestamp('data_uscita')->nullable();
            $table->timestamps();
        });
    }

    /** Il mondo minimo: un redattore, una categoria, il sito abbinato. */
    protected function world(): array
    {
        $user = User::create(['name' => 'Redazione Blog', 'email' => 'redazione@blog.test']);
        $category = Category::create(['name' => 'Sicurezza WordPress', 'slug' => 'sicurezza-wordpress']);

        $pairing = app(Pairing::class);
        $code = $pairing->newCode($user->email)['code'];
        $this->token = $pairing->exchange($code, '1.2.3.4', 12)['token'];

        return [$user, $category];
    }

    protected function headers(): array
    {
        return ['X-Rankast-Token' => $this->token, 'Accept' => 'application/json'];
    }
}
