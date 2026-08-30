<?php

namespace BookStack\App\Providers;

use BookStack\Access\SocialDriverManager;
use BookStack\Activity\Models\Comment;
use BookStack\Activity\Tools\ActivityLogger;
use BookStack\Entities\Models\Book;
use BookStack\Entities\Models\Bookshelf;
use BookStack\Entities\Models\Chapter;
use BookStack\Entities\Models\Page;
use BookStack\Exceptions\BookStackExceptionHandlerPage;
use BookStack\Http\HttpRequestService;
use BookStack\Permissions\PermissionApplicator;
use BookStack\Settings\SettingService;
use BookStack\Util\CspService;
use BookStack\Util\Database\CrossDatabaseBlueprint;
use BookStack\Util\Database\PostgresConnection;
use Illuminate\Contracts\Foundation\ExceptionRenderer;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Fluent;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Custom container bindings to register.
     * @var string[]
     */
    public array $bindings = [
        ExceptionRenderer::class => BookStackExceptionHandlerPage::class,
    ];

    /**
     * Custom singleton bindings to register.
     * @var string[]
     */
    public array $singletons = [
        'activity' => ActivityLogger::class,
        SettingService::class => SettingService::class,
        SocialDriverManager::class => SocialDriverManager::class,
        CspService::class => CspService::class,
        HttpRequestService::class => HttpRequestService::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PermissionApplicator::class, function ($app) {
            return new PermissionApplicator(null);
        });

        // Use our own PostgreSQL connection, which brings a query grammar that keeps
        // LIKE comparisons case-insensitive in the way MySQL does.
        Connection::resolverFor('pgsql', function ($connection, $database, $prefix, $config) {
            return new PostgresConnection($connection, $database, $prefix, $config);
        });

        // Use our own schema blueprint, which smooths over the differences between
        // the database systems we support, for all schema changes.
        $this->app->bind(Blueprint::class, function ($app, array $parameters) {
            return new CrossDatabaseBlueprint(
                $parameters['connection'],
                $parameters['table'],
                $parameters['callback'] ?? null,
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Set root URL
        $appUrl = config('app.url');
        if ($appUrl) {
            $isHttps = str_starts_with($appUrl, 'https://');
            URL::forceRootUrl($appUrl);
            URL::forceScheme($isHttps ? 'https' : 'http');
        }

        // Set SMTP mail driver to use a local domain matching the app domain,
        // which helps avoid defaulting to a 127.0.0.1 domain
        if ($appUrl) {
            $hostName = parse_url($appUrl, PHP_URL_HOST) ?: null;
            config()->set('mail.mailers.smtp.local_domain', $hostName);
        }

        // Allow longer string lengths after upgrade to utf8mb4
        Schema::defaultStringLength(191);

        // Teach the PostgreSQL grammar about the "citext" type, which our schema
        // blueprint uses for text columns so that they compare case-insensitively
        // in the same way MySQL's default collation does.
        PostgresGrammar::macro('typeCitext', fn (Fluent $column) => 'citext');

        // Set morph-map for our relations to friendlier aliases
        Relation::enforceMorphMap([
            'bookshelf' => Bookshelf::class,
            'book'      => Book::class,
            'chapter'   => Chapter::class,
            'page'      => Page::class,
            'comment'   => Comment::class,
        ]);
    }
}
