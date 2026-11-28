<?php

namespace Forcada\Bandit;

use Closure;
use Forcada\Bandit\Contracts\BotDetector;
use Forcada\Bandit\Contracts\EventLog;
use Forcada\Bandit\Contracts\ExperimentRepository;
use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Experiments\ConfigExperimentRepository;
use Forcada\Bandit\Experiments\ExperimentManager;
use Forcada\Bandit\Http\AssignmentCookie;
use Forcada\Bandit\Http\VisitorState;
use Forcada\Bandit\Math\Sampler;
use Forcada\Bandit\Selectors\SelectorRegistry;
use Forcada\Bandit\Trials\TrialStore;
use Illuminate\Container\Container as ContainerInstance;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Cookie\QueueingFactory;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;
use WeakMap;

/**
 * Entry point of the package: chooses variants for the current visitor and records
 * their impressions and rewards.
 */
class Bandit
{
    /**
     * Visitors by request, read from the container's current request on every call so a
     * long-lived worker never serves one request with the state of another.
     *
     * @var WeakMap<Request, VisitorState>
     */
    private WeakMap $visitors;

    /** @var (Closure(Request): array<string, mixed>)|null */
    private ?Closure $attributeResolver = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $config,
    ) {
        $this->visitors = new WeakMap;
    }

    /**
     * The variant the current visitor gets. When the package is switched off, the visitor
     * is a bot or anything fails, this is the experiment's control, or $fallback when the
     * experiment itself cannot be resolved.
     */
    public function variant(string $experiment, ?string $fallback = null): string
    {
        try {
            return $this->choose($this->experiment($experiment));
        } catch (Throwable $exception) {
            return $this->recover($exception, $experiment, $fallback);
        }
    }

    public function is(string $experiment, string $variant, ?string $fallback = null): bool
    {
        return $this->variant($experiment, $fallback) === $variant;
    }

    /**
     * Whether the visitor gets this variant, counting the impression when they do.
     */
    public function shows(string $experiment, string $variant, ?string $fallback = null): bool
    {
        if (! $this->is($experiment, $variant, $fallback)) {
            return false;
        }

        $this->impression($experiment);

        return true;
    }

    /**
     * Count that the visitor saw their variant. In "client" impressions mode this does
     * nothing: the browser reports what it rendered.
     */
    public function impression(string $experiment): void
    {
        if ($this->config['impressions'] !== 'server') {
            return;
        }

        $this->guard(function () use ($experiment) {
            $definition = $this->experiment($experiment);
            $visitor = $this->visitor();
            $variant = $visitor->assignment($experiment);

            if ($variant !== null && $this->tracks($definition, $visitor) && ! $visitor->seen($experiment, $variant)) {
                $this->recordImpression($definition, $visitor, $visitor->visitorId(), $variant);
            }
        });
    }

    /**
     * Count an impression reported by the browser.
     */
    public function clientImpression(string $experiment, string $variant): void
    {
        $this->guard(function () use ($experiment, $variant) {
            $definition = $this->experiments()->find($experiment);
            $visitor = $this->visitor();
            $visitorId = $visitor->knownVisitorId();

            if ($definition === null || $visitorId === null || ! $this->tracks($definition, $visitor) || $visitor->seen($experiment, $variant)) {
                return;
            }

            $snapshot = $this->snapshot($definition);

            if ($this->selectors()->for($snapshot)->serves($snapshot, $definition, $visitor->context(), $variant)) {
                $this->recordImpression($definition, $visitor, $visitorId, $variant);
            }
        });
    }

    /**
     * Report that the current visitor reached a goal. Every experiment with that goal in
     * which the visitor has an open trial is rewarded, once.
     */
    public function reward(string $goal, float $value = 1.0): void
    {
        $this->guard(function () use ($goal, $value) {
            $visitor = $this->visitor();
            $visitorId = $visitor->knownVisitorId();

            if ($visitorId === null) {
                return;
            }

            foreach ($this->experiments()->all() as $experiment) {
                if ($experiment->goal !== $goal || ! $this->tracks($experiment, $visitor)) {
                    continue;
                }

                $trial = $this->trials()->current($experiment, $visitorId);

                if ($trial === null || ! $this->trials()->convert($experiment, $visitorId, $trial)) {
                    continue;
                }

                $amount = $experiment->reward === RewardType::Binary ? 1.0 : $value;

                $this->container->make(StatsStore::class)->record(
                    $experiment->name, $trial->segment, $trial->variant,
                    rewards: 1, rewardSum: $amount, rewardSquares: $amount * $amount,
                );

                $this->container->make(EventLog::class)->record(
                    EventLog::REWARD, $experiment, $trial->variant, $trial->segment, $visitor->context(), $amount,
                );
            }
        });
    }

    /**
     * The visitor's variant for each of the given experiments, or for all of them.
     *
     * @param  list<string>|null  $experiments
     * @return array<string, string> experiment => variant
     */
    public function assignments(?array $experiments = null): array
    {
        $assignments = [];

        foreach ($experiments ?? array_keys($this->guard(fn () => $this->experiments()->all()) ?? []) as $experiment) {
            $assignments[$experiment] = $this->variant($experiment);
        }

        return $assignments;
    }

    /**
     * A string identifying the variants this visitor holds, for use in a cache key.
     */
    public function cacheKey(): string
    {
        return AssignmentCookie::encode($this->visitor()->assignments());
    }

    /**
     * Whether a shared cache may store the response under the visitor's cache key. False
     * when the response sets a cookie of this visitor, or when a bot was served: bots get
     * the control whatever variants their cookie names.
     */
    public function cacheable(): bool
    {
        return ! $this->visitor()->personal();
    }

    /**
     * The cookies this request sets, for responses that do not send queued cookies.
     *
     * @return list<Cookie>
     */
    public function cookies(): array
    {
        return $this->visitor()->queued();
    }

    /**
     * The marker the browser reads to report an impression, in "client" impressions mode.
     */
    public function marker(string $experiment, ?string $variant = null): string
    {
        if ($this->config['impressions'] !== 'client') {
            return '';
        }

        $variant ??= $this->variant($experiment);

        return '<template data-bandit-impression="'.e("{$experiment}.{$variant}").'"></template>';
    }

    /**
     * What browsers and edge workers need to choose variants themselves.
     *
     * @return array<string, array<string, mixed>> experiment => public snapshot
     */
    public function snapshots(): array
    {
        $public = [];

        foreach ($this->experiments()->all() as $experiment) {
            $snapshot = $this->snapshot($experiment);

            $public[$experiment->name] = [
                'enabled' => $this->enabled() && $experiment->enabled,
                'control' => $experiment->control,
                'segments' => (object) $experiment->segments,
                'type' => $snapshot->type,
                'version' => $snapshot->version,
                'payload' => $snapshot->payload,
            ];
        }

        ksort($public, SORT_STRING);

        return $public;
    }

    /**
     * Register an experiment in code. The definition takes the keys of a config entry.
     *
     * @param  array<string, mixed>  $definition
     */
    public function define(string $name, array $definition): void
    {
        $this->container->make(ConfigExperimentRepository::class)->define($name, $definition);
    }

    /**
     * Register a driver for the experiment definitions.
     *
     * @param  Closure(Container): ExperimentRepository  $creator
     */
    public function extend(string $driver, Closure $creator): void
    {
        $this->container->make(ExperimentManager::class)->extend($driver, $creator);
    }

    /**
     * Say how to tell what is known about the visitor behind a request, for experiments
     * with segments. Takes the place of the resolver class named in the config file.
     *
     * @param  (Closure(Request): array<string, mixed>)|null  $resolver
     */
    public function resolveAttributesUsing(?Closure $resolver): void
    {
        $this->attributeResolver = $resolver;
    }

    /**
     * What is known about the current visitor, as experiments with segments see it.
     *
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return $this->visitor()->attributes();
    }

    public function enabled(): bool
    {
        return (bool) $this->config['enabled'];
    }

    private function choose(Experiment $experiment): string
    {
        $visitor = $this->visitor();

        if (! $this->tracks($experiment, $visitor)) {
            if ($this->enabled() && $experiment->enabled) {
                $visitor->markPersonal();
            }

            return $experiment->control;
        }

        $snapshot = $this->snapshot($experiment);
        $selector = $this->selectors()->for($snapshot);
        $context = $visitor->context();
        $held = $visitor->assignment($experiment->name);

        if ($held !== null && $selector->serves($snapshot, $experiment, $context, $held)) {
            return $held;
        }

        $variant = $selector->select($snapshot, $experiment, $context, $this->container->make(Sampler::class)->uniform());
        $visitor->assign($experiment->name, $variant);

        return $variant;
    }

    /**
     * Whether the experiment is running for this visitor.
     */
    private function tracks(Experiment $experiment, VisitorState $visitor): bool
    {
        return $this->enabled() && $experiment->enabled && ! $visitor->isBot();
    }

    /**
     * Open the visitor's trial, counting the impression unless one was already open, and
     * note it in their cookie so later views need not ask the trial store.
     */
    private function recordImpression(Experiment $experiment, VisitorState $visitor, string $visitorId, string $variant): void
    {
        $context = $visitor->context();
        $segment = $context->segment($experiment);

        [$trial, $opened] = $this->trials()->open($experiment, $visitorId, $variant, $segment);

        $visitor->markSeen($experiment->name, $variant, $trial->startedAt + $experiment->window);

        if (! $opened) {
            return;
        }

        $this->container->make(StatsStore::class)->record($experiment->name, $segment, $variant, impressions: 1);
        $this->container->make(EventLog::class)->record(EventLog::IMPRESSION, $experiment, $variant, $segment, $context);
    }

    private function recover(Throwable $exception, string $experiment, ?string $fallback): string
    {
        if ($exception instanceof UnknownExperiment && $fallback === null) {
            throw $exception;
        }

        $this->container->make(ExceptionHandler::class)->report($exception);

        try {
            $control = $this->experiments()->find($experiment)?->control;
        } catch (Throwable) {
            $control = null;
        }

        return $control ?? $fallback ?? throw $exception;
    }

    /**
     * Run tracking code that must never break the request.
     */
    private function guard(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $exception) {
            $this->container->make(ExceptionHandler::class)->report($exception);

            return null;
        }
    }

    /**
     * What the learner last stored for the experiment, or an even split before its first run.
     */
    private function snapshot(Experiment $experiment): Snapshot
    {
        return $this->snapshotStore()->get($experiment->name) ?? Snapshot::even($experiment);
    }

    private function experiment(string $name): Experiment
    {
        return $this->experiments()->find($name) ?? throw new UnknownExperiment($name);
    }

    private function visitor(): VisitorState
    {
        $application = ContainerInstance::getInstance();
        $request = $application->make('request');

        return $this->visitors[$request] ??= new VisitorState(
            $request,
            $application->make(QueueingFactory::class),
            $this->config['bots']['exclude'] ? $this->container->make(BotDetector::class) : null,
            fn (Request $request) => $this->resolveAttributes($request),
            $this->config['cookie'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveAttributes(Request $request): array
    {
        if ($this->attributeResolver !== null) {
            return ($this->attributeResolver)($request);
        }

        $resolver = $this->config['attributes']['resolver'];

        return $resolver === null ? [] : $this->container->make($resolver)->attributes($request);
    }

    private function experiments(): ExperimentRepository
    {
        return $this->container->make(ExperimentRepository::class);
    }

    private function snapshotStore(): SnapshotStore
    {
        return $this->container->make(SnapshotStore::class);
    }

    private function selectors(): SelectorRegistry
    {
        return $this->container->make(SelectorRegistry::class);
    }

    private function trials(): TrialStore
    {
        return $this->container->make(TrialStore::class);
    }
}
