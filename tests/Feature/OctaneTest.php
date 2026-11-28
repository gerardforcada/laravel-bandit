<?php

namespace Laravel\Octane\Events {
    if (! class_exists(WorkerStarting::class)) {
        class WorkerStarting
        {
            public function __construct(public $app) {}
        }
    }
}

namespace {
    use Forcada\Bandit\Bandit;
    use Forcada\Bandit\Contracts\SnapshotStore;
    use Forcada\Bandit\Contracts\StatsStore;
    use Illuminate\Support\Facades\Exceptions;
    use Laravel\Octane\Events\WorkerStarting;

    it('creates its services when an octane worker starts', function () {
        expect($this->app->resolved(Bandit::class))->toBeFalse();

        event(new WorkerStarting($this->app));

        expect($this->app->resolved(Bandit::class))->toBeTrue()
            ->and($this->app->resolved(SnapshotStore::class))->toBeTrue()
            ->and($this->app->resolved(StatsStore::class))->toBeTrue();
    });

    it('lets the worker start when a service cannot be created', function () {
        Exceptions::fake();
        $this->reconfigure(['bandit.stats.driver' => 'nope']);

        event(new WorkerStarting($this->app));

        Exceptions::assertReported(InvalidArgumentException::class);
    });

    it('serves many visitors from the same long-lived services', function () {
        $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
        event(new WorkerStarting($this->app));
        $bandit = $this->app->make(Bandit::class);

        $first = $this->visit('/component', visitor: null);
        $second = $this->visit('/component', ['hero' => 'c'], 'second-visitor-0001');
        $bot = $this->visit('/component', agent: 'Googlebot/2.1 (+http://www.google.com/bot.html)', visitor: null);

        $first->assertSee('BBB');
        $second->assertSee('CCC');
        $bot->assertSee('AAA');

        expect($this->app->make(Bandit::class))->toBe($bandit)
            ->and($this->cookie($first))->toBe('hero.b')
            ->and($this->cookie($second))->toBeNull()
            ->and($this->cookie($bot))->toBeNull()
            ->and($this->stats('b')['impressions'])->toBe(1)
            ->and($this->stats('c')['impressions'])->toBe(1);
    });
}
