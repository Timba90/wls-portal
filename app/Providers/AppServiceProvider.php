<?php

namespace App\Providers;

use App\Models\Certificate;
use App\Models\Contact;
use App\Models\Customer;
use App\Models\CustomerService;
use App\Models\Domain;
use App\Models\Product;
use App\Models\Project;
use App\Models\Subscription;
use App\Passport\ClientIdMetadataClientRepository;
use App\Support\LicenseCostCalculator;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Bridge\ClientRepository;
use Laravel\Passport\Passport;
use TallStackUi\Facades\TallStackUi;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(LicenseCostCalculator::class);
        /*
         * Der Device-Grant wird nicht genutzt, und sein Endpunkt
         * `oauth/device/code` waere ohne Anmeldung erreichbar. Der Schalter
         * steht hier und nicht in boot(): Passport legt seine Routen beim
         * Booten an, und dort waere er zu spaet.
         */
        Passport::$deviceCodeGrantEnabled = false;

        /*
         * Clients duerfen sich ueber ein Metadatendokument ausweisen. Passport
         * loest seine Bridge aus dem Container auf, deshalb reicht es, hier
         * eine erweiterte Fassung einzutragen — der Rest von Passport bleibt
         * unberuehrt.
         */
        $this->app->bind(ClientRepository::class, ClientIdMetadataClientRepository::class);
    }

    public function boot(): void
    {
        // DB-Schutz (12/2026): DB-zerstörende artisan-Befehle + PHPUnit blockieren — auf allem außer testing/local.
        // Hintergrund: Cron-Agent leerte am 29.11.2026 per PHPUnit die Prod-DB (APP_ENV war production).
        // Bewusst nicht nur 'production': manche Prod-Instanzen tragen fälschlich APP_ENV=staging.
        $dbGuardActive = ! $this->app->environment('testing', 'local');
        if ($dbGuardActive && $this->app->runningInConsole()) {
            $this->app['events']->listen(\Illuminate\Console\Events\CommandStarting::class, function ($event) {
                $blocked = ['test', 'migrate:fresh', 'migrate:reset', 'migrate:refresh', 'db:wipe'];
                if (in_array($event->command, $blocked, true)) {
                    fwrite(STDERR, "BLOCKED: '{$event->command}' ist auf dieser Umgebung gesperrt (DB-Schutz).\n");
                    exit(1);
                }
            });
        }
        // PHPUnit direkt (vendor/bin/phpunit) umgeht artisan: außerhalb testing → harter Stopp.
        if ($dbGuardActive
            && (defined('PHPUNIT_COMPOSER_INSTALL') || class_exists('PHPUnit\Framework\TestCase', false))) {
            fwrite(STDERR, "BLOCKED: PHPUnit auf dieser Umgebung (APP_ENV=" . $this->app->environment() . "). Tests laufen nur mit APP_ENV=testing.\n");
            exit(1);
        }
        // // Ende DB-Schutz v3
        $this->configurePasswordRules();
        $this->configureModels();
        $this->configureLicenseCostCache();
        $this->configureUrls();
        $this->configureNavigationCounts();
        $this->configureFormFieldPaddings();
        $this->configureProgressTrack();
        $this->configureOAuth();

        Date::use(Carbon::class);
    }

    /**
     * OAuth fuer den MCP-Server.
     *
     * Bewusst eng gefasst: nur der Autorisierungscode-Fluss mit PKCE, ein
     * einziger Geltungsbereich, keine Selbstregistrierung von Clients und
     * kein Device-Grant. Dessen Endpunkt `oauth/device/code` waere ohne
     * Anmeldung erreichbar, und das Portal hat ausser Anmeldung und
     * Passwort-Ruecksetzung keine offenen Seiten.
     */
    private function configureOAuth(): void
    {
        Passport::tokensCan([
            Registrar::OAUTH_SCOPE => 'Zugriff auf den MCP-Server im eigenen Namen',
        ]);

        // Das Geheimnis eines Clients hasht Passport von sich aus; im Klartext
        // ist es nur beim Anlegen zu sehen.

        // Die Zustimmungsseite in der Gestaltung der Anwendung: deutsch, dunkel
        // und mit dem, was der Zugriff bedeutet, statt nur dem Namen des
        // Geltungsbereichs.
        Passport::authorizationView('oauth.authorize');

        Passport::tokensExpireIn(
            now()->addMinutes(config('portal.mcp.oauth.access_token_minutes')),
        );

        Passport::refreshTokensExpireIn(
            now()->addDays(config('portal.mcp.oauth.refresh_token_days')),
        );
    }

    /**
     * Waagerechte Polsterung der Eingabefelder.
     *
     * TallStackUI gibt fuer das Basisfeld nur `py-1.5` aus und ueberlaesst die
     * waagerechte Polsterung dem Forms-Plugin. Das laedt das Paket allerdings
     * selbst mit `strategy: 'class'`, und seine Felder tragen kein
     * `form-input` — der Text klebte deshalb am linken Rand.
     *
     * Die Korrektur sitzt hier statt an 150 einzelnen Aufrufen. Felder mit
     * Symbol, Prefix oder Suffix bringen eigene Polsterungsklassen mit
     * (`pl-3 pr-0`, `pl-8`, `pr-8`); die stehen in Tailwinds Sortierung hinter
     * `px-3` und behalten deshalb die Oberhand.
     */
    private function configureFormFieldPaddings(): void
    {
        foreach (['input', 'textarea', 'number', 'tag', 'currency', 'password', 'date', 'time'] as $component) {
            TallStackUi::customize()
                ->form($component)
                ->block('input.base')
                ->append('px-3');
        }

        // Die Auswahlfelder haengen an einem eigenen Einstiegspunkt.
        foreach (['styled', 'native'] as $component) {
            TallStackUi::customize()
                ->select($component)
                ->block('input.base')
                ->append('px-3');
        }
    }

    /**
     * Fortschrittsleiste auf die Flaechentokens des Entwurfs bringen.
     *
     * TallStackUI faerbt die Spur fest mit `bg-gray-200 dark:bg-gray-700`. Das
     * ist im dauerhaften Dunkelmodus deutlich heller als jede andere Flaeche
     * der Anwendung; `bg-raised` ist derselbe Ton wie Tabellenkopf und
     * Kennzahlkacheln.
     */
    private function configureProgressTrack(): void
    {
        TallStackUi::customize()
            ->progress()
            ->block('simple.wrapper')
            ->replace('bg-gray-200 dark:bg-gray-700', 'bg-raised');
    }

    /**
     * Passwörter: mindestens 12 Zeichen mit Groß- und Kleinbuchstaben, Zahl und
     * Sonderzeichen. Kein automatischer Ablauf.
     */
    private function configurePasswordRules(): void
    {
        Password::defaults(fn (): Password => Password::min(12)
            ->mixedCase()
            ->numbers()
            ->symbols());
    }

    private function configureLicenseCostCache(): void
    {
        $invalidate = fn () => app(LicenseCostCalculator::class)->invalidate();
        CustomerService::saved($invalidate);
        CustomerService::deleted($invalidate);
        Product::saved($invalidate);
        Product::deleted($invalidate);
        Project::deleted($invalidate);
    }

    private function configureModels(): void
    {
        Model::shouldBeStrict(! app()->isProduction());
        Model::automaticallyEagerLoadRelationships();
    }

    /**
     * Zaehler der Seitennavigation.
     *
     * Nur fuer das angemeldete Layout und nur einmal je Request — der
     * once()-Helfer verhindert, dass verschachtelte Livewire-Komponenten die
     * Abfragen wiederholen.
     */
    private function configureNavigationCounts(): void
    {
        View::composer('components.layouts.app', function (ViewContract $view): void {
            $view->with('navCounts', once(fn (): array => [
                'customers' => Customer::query()->active()->count(),
                'projects' => Project::query()->running()->count(),
                'services' => CustomerService::query()->active()->count(),
                'contacts' => Contact::query()->active()->count(),
                'products' => Product::query()->active()->count(),
                'domains' => Domain::query()->count(),
                'certificates' => Certificate::query()->count(),
                'subscriptions' => Subscription::query()->count(),
            ]));
        });
    }

    private function configureUrls(): void
    {
        if (app()->isProduction()) {
            URL::forceScheme('https');
        }
    }
}
