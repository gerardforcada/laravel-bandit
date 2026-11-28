<?php

namespace Forcada\Bandit\Http;

use Closure;
use Forcada\Bandit\Clock;
use Forcada\Bandit\Context;
use Forcada\Bandit\Contracts\BotDetector;
use Illuminate\Contracts\Cookie\QueueingFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The visitor behind one request: identity, bot flag and the assignments held in cookies.
 */
final class VisitorState
{
    private const ID = '/^[A-Za-z0-9-]{8,64}$/';

    private ?string $visitorId = null;

    private ?bool $bot = null;

    /** @var array<string, mixed>|null */
    private ?array $attributes = null;

    /** @var array<string, string> */
    private array $assignments;

    /** @var array<string, array{variant: string, until: int}> */
    private array $trials;

    /** @var array<string, Cookie> */
    private array $queued = [];

    private bool $personal = false;

    /**
     * @param  Closure(Request): array<string, mixed>  $resolveAttributes
     * @param  array{name: string, visitor: string, trials: string, lifetime: int, path: string, domain: ?string, secure: ?bool, same_site: ?string}  $cookie
     */
    public function __construct(
        private readonly Request $request,
        private readonly QueueingFactory $cookies,
        private readonly ?BotDetector $detector,
        private readonly Closure $resolveAttributes,
        private readonly array $cookie,
    ) {
        $this->assignments = AssignmentCookie::decode($this->read($cookie['name']));
        $this->trials = TrialCookie::decode($this->read($cookie['trials']));
    }

    /**
     * What is known about the visitor, without giving an id to one that has none.
     */
    public function context(): Context
    {
        return new Context($this->visitorId ?? $this->knownVisitorId(), $this->isBot(), $this->attributes());
    }

    /**
     * What the application says it knows about the visitor, asked once per request.
     *
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return $this->attributes ??= ($this->resolveAttributes)($this->request);
    }

    /**
     * The visitor's id, created and sent as a cookie when the request brought none.
     */
    public function visitorId(): string
    {
        if ($this->visitorId !== null) {
            return $this->visitorId;
        }

        $id = $this->read($this->cookie['visitor']);

        if ($id === null || ! preg_match(self::ID, $id)) {
            $id = (string) Str::uuid();
            $this->queue($this->cookie['visitor'], $id);
        }

        return $this->visitorId = $id;
    }

    /**
     * The visitor's id, only when the request brought a valid one.
     */
    public function knownVisitorId(): ?string
    {
        $id = $this->read($this->cookie['visitor']);

        return $id !== null && preg_match(self::ID, $id) ? $id : null;
    }

    public function isBot(): bool
    {
        return $this->bot ??= $this->detector?->isBot($this->request) ?? false;
    }

    public function assignment(string $experiment): ?string
    {
        return $this->assignments[$experiment] ?? null;
    }

    public function assign(string $experiment, string $variant): void
    {
        $this->assignments[$experiment] = $variant;
        $this->queue($this->cookie['name'], AssignmentCookie::encode($this->assignments));
    }

    /**
     * Whether the visitor's cookie shows an open trial for this variant.
     */
    public function seen(string $experiment, string $variant): bool
    {
        $trial = $this->trials[$experiment] ?? null;

        return $trial !== null && $trial['variant'] === $variant && $trial['until'] > Clock::now();
    }

    /**
     * Remember in the visitor's cookie that a trial is open until the given time.
     */
    public function markSeen(string $experiment, string $variant, int $until): void
    {
        $now = Clock::now();

        $this->trials = array_filter($this->trials, fn (array $trial) => $trial['until'] > $now);
        $this->trials[$experiment] = ['variant' => $variant, 'until' => $until];

        $this->queue($this->cookie['trials'], TrialCookie::encode($this->trials));
    }

    /**
     * The cookies this request sets, for responses that do not send queued cookies.
     *
     * @return list<Cookie>
     */
    public function queued(): array
    {
        return array_values($this->queued);
    }

    /**
     * Record that the response is specific to this visitor.
     */
    public function markPersonal(): void
    {
        $this->personal = true;
    }

    /**
     * Whether the response is specific to this visitor: it sets one of their cookies, or
     * was rendered without regard to the variants they hold.
     */
    public function personal(): bool
    {
        return $this->personal;
    }

    /**
     * @return array<string, string>
     */
    public function assignments(): array
    {
        return $this->assignments;
    }

    /**
     * A cookie's value, when it is a plain one. Browsers can be made to send a list
     * under a cookie's name; that is treated as no cookie at all.
     */
    private function read(string $name): ?string
    {
        $value = $this->request->cookies->all()[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function queue(string $name, string $value): void
    {
        $this->personal = true;

        $this->queued[$name] = $this->cookies->make(
            $name,
            $value,
            $this->cookie['lifetime'],
            $this->cookie['path'],
            $this->cookie['domain'],
            $this->cookie['secure'],
            false,
            false,
            $this->cookie['same_site'],
        );

        $this->cookies->queue($this->queued[$name]);
    }
}
