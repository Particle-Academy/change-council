<?php

declare(strict_types=1);

namespace ChangeCouncil\Laravel;

use ChangeCouncil\Audit\AuditLog;
use ChangeCouncil\Census\Census;
use ChangeCouncil\Census\CensusIngest;
use ChangeCouncil\Census\FirstParty;
use ChangeCouncil\Support\GenieMessage;
use ChangeCouncil\Console;
use ChangeCouncil\Council;
use ChangeCouncil\Detector\Detector;
use ChangeCouncil\Feed\Feed;
use ChangeCouncil\Feed\HttpSender;
use ChangeCouncil\Feed\LaravelHttpSender;
use ChangeCouncil\Feed\WebhookEmitter;
use ChangeCouncil\Http\ActorResolver;
use ChangeCouncil\Http\Api;
use ChangeCouncil\StepUp\NoStepUp;
use ChangeCouncil\StepUp\StepUp;
use ChangeCouncil\Http\Authorizer;
use ChangeCouncil\Http\DenyAll;
use ChangeCouncil\Http\Presenter;
use ChangeCouncil\Ledger\Ledger;
use ChangeCouncil\Ledger\Whitelist;
use ChangeCouncil\Members\Members;
use ChangeCouncil\Notify\NullNotifier;
use ChangeCouncil\Notify\OwnerEventNotifier;
use ChangeCouncil\Petitions\Ingest;
use ChangeCouncil\Records\DecisionRecords;
use ChangeCouncil\Records\RecordSigner;
use ChangeCouncil\Transport\ClerkQueueTransport;
use ChangeCouncil\Transport\PetitionTransport;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;

/**
 * Binds the ledger's defaults. The host may rebind PetitionTransport,
 * Authorizer (default: deny all), PageRenderer, HttpSender and
 * OwnerEventNotifier (default: none). Nothing
 * registers routes unless the host asks.
 */
final class CouncilServiceProvider extends ServiceProvider
{
    public const COMMANDS = [
        Console\ProposeCommand::class,
        Console\PetitionsCommand::class,
        Console\IngestCommand::class,
        Console\TallyCommand::class,
        Console\StatusCommand::class,
        Console\ExportCommand::class,
        Console\VerifyLogCommand::class,
        Console\KeygenCommand::class,
        Console\DetectCommand::class,
        Console\SeedConsumersCommand::class,
        Console\PushFeedCommand::class,
        Console\ReviseCommand::class,
        Console\WithdrawCommand::class,
        Console\PagesCheckCommand::class,
        Console\CensusRequestsCommand::class,
        Console\CensusIngestCommand::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 2).'/config/council.php', 'council');

        $this->app->singleton(AuditLog::class, fn (Application $app) => new AuditLog($app['db']->connection()));
        $this->app->singletonIf(PetitionTransport::class, fn () => new ClerkQueueTransport);
        $this->app->singletonIf(Authorizer::class, fn () => new DenyAll);
        // No owner action needs a step-up until the host binds one with
        // Council::requireStepUpUsing().
        $this->app->singletonIf(StepUp::class, fn () => new NoStepUp);
        $this->app->singletonIf(PageRenderer::class, fn () => new InertiaPageRenderer);
        // Nothing by default. `council.notify.genie` (or Council::notifyGenie())
        // opts into Genie's app inbox; Council::notifyUsing() binds anything else.
        $this->app->singletonIf(OwnerEventNotifier::class, fn (Application $app) => $app['config']->get('council.notify.genie') === true
            ? Council::genieNotifier($app)
            : new NullNotifier);
        $this->app->bind(Whitelist::class, fn (Application $app) => new Whitelist(
            array_values((array) $app['config']->get('council.whitelist.agents', [])),
            array_values((array) $app['config']->get('council.whitelist.github_authors', [])),
            $app['config']->get('council.whitelist.github_authors_file'),
        ));
        // Bound, not a singleton: a test (or a host) may rebind the transport.
        $this->app->bind(Ledger::class, fn (Application $app) => new Ledger(
            $app['db']->connection(),
            $app->make(AuditLog::class),
            $app->make(PetitionTransport::class),
            $app->make(Whitelist::class),
            [
                'origin' => (string) $app['config']->get('council.origin', 'fancy'),
                'lab_url' => (string) $app['config']->get('council.lab_url', ''),
                'round1_hours' => (int) $app['config']->get('council.deadlines.round1_hours', 72),
                'round2_hours' => (int) $app['config']->get('council.deadlines.round2_hours', 48),
                'extension_hours' => (int) $app['config']->get('council.deadlines.extension_hours', 24),
                'census_max_age_days' => (int) $app['config']->get('council.census_max_age_days', 30),
                'blocking_threshold' => (int) $app['config']->get('council.tally.blocking_threshold', 1),
                'max_threshold' => (int) $app['config']->get('council.tally.max_threshold', 1000),
                'max_weight' => (int) $app['config']->get('council.weights.max', 1000),
                'project_name_max' => (int) ($app['config']->get('council.members.project_name_max') ?? $app['config']->get('council.member_limits.project_name_max', 200)),
                'project_description_max' => (int) ($app['config']->get('council.members.project_description_max') ?? $app['config']->get('council.member_limits.project_description_max', 5000)),
            ],
            $app->make(OwnerEventNotifier::class),
        ));
        $this->app->bind(Ingest::class, fn (Application $app) => new Ingest($app['db']->connection(), $app->make(AuditLog::class), $app->make(Ledger::class), GenieMessage::agentMap($app['config']->get(GenieMessage::CONFIG))));
        // The host's first-party rule, validated once; boot() builds it so a bad
        // rule fails there, loudly, rather than at the first census.
        $this->app->singleton(FirstParty::class, fn (Application $app) => FirstParty::fromConfig(
            $app['config']->get('council.census.first_party'),
            $app['config']->get('council.census.publisher'),
        ));
        $this->app->bind(Census::class, fn (Application $app) => new Census($app['db']->connection(), $app->make(AuditLog::class), (string) $app['config']->get('council.lab_url', ''), $app->make(FirstParty::class)));
        $this->app->bind(CensusIngest::class, fn (Application $app) => new CensusIngest($app['db']->connection(), $app->make(AuditLog::class), $app->make(FirstParty::class), GenieMessage::agentMap($app['config']->get(GenieMessage::CONFIG))));
        $this->app->singleton(RecordSigner::class, fn (Application $app) => new RecordSigner(
            $app['config']->get('council.signing.secret_key'),
            (array) $app['config']->get('council.signing.public_keys', []),
        ));
        $this->app->bind(DecisionRecords::class, fn (Application $app) => new DecisionRecords($app->make(RecordSigner::class), $app->make(AuditLog::class)));
        $this->app->bind(Feed::class, fn (Application $app) => new Feed((string) $app['config']->get('council.origin', 'fancy')));
        $this->app->bind(Presenter::class, fn (Application $app) => new Presenter($app->make(Ledger::class)));
        $this->app->bind(Members::class, fn (Application $app) => new Members($app->make(Ledger::class)));
        $this->app->bind(Api::class, fn (Application $app) => new Api($app->make(Ledger::class), $app->make(Presenter::class), $app->make(Feed::class), $app->make(Authorizer::class), $app->make(Members::class), $app->bound(ActorResolver::class) ? $app->make(ActorResolver::class) : null, $app->make(StepUp::class)));
        $this->app->bind(Detector::class, fn (Application $app) => new Detector(
            (string) $app['config']->get('council.detector.node', 'node'),
            $app['config']->get('council.detector.script'),
        ));
        $this->app->singletonIf(HttpSender::class, fn (Application $app) => new LaravelHttpSender($app->make(Factory::class)));
        if (is_string($this->app['config']->get('council.feed.webhook_url')) && $this->app['config']->get('council.feed.webhook_url') !== '') {
            $this->app->bind(WebhookEmitter::class, fn (Application $app) => new WebhookEmitter(
                $app->make(Feed::class), $app->make(RecordSigner::class), $app->make(HttpSender::class), $app['db']->connection(),
                (string) $app['config']->get('council.feed.webhook_url'),
                (int) $app['config']->get('council.feed.max_attempts', 8),
                (int) $app['config']->get('council.feed.batch', 200),
            ));
        }
        $this->app->singleton(Council::class, fn (Application $app) => new Council($app));
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->app->make(FirstParty::class);
        // The Genie agent-id map, validated here so a bad entry fails at boot.
        GenieMessage::agentMap($this->app['config']->get(GenieMessage::CONFIG));
        $this->loadMigrationsFrom($root.'/database/migrations');
        if ($this->app['config']->get('council.routes.enabled') === true) {
            Routes::register($this->app->make('router'));
        }
        if ($this->app->runningInConsole()) {
            $this->commands(self::COMMANDS);
            $this->publishes([$root.'/config/council.php' => $this->app->configPath('council.php')], 'council-config');
            $this->publishes([$root.'/database/migrations' => $this->app->databasePath('migrations')], 'council-migrations');
            $this->publishes([$root.'/resources/js/Pages/Council' => $this->app->resourcePath((string) $this->app['config']->get('council.pages.publish_path', 'js/Pages/Council'))], 'council-pages');
        }
    }
}
