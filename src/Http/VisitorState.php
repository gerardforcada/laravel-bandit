<?php

namespace Forcada\Bandit\Http;

use Forcada\Bandit\Context;
use Forcada\Bandit\Contracts\BotDetector;
use Illuminate\Contracts\Cookie\QueueingFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The visitor behind one request: identity, bot flag and the assignments held in cookies.
 */
final class VisitorState
{
    private const ID = '/^[A-Za-z0-9-]{8,64}$/';

    private ?string $visitorId = null;

    private ?bool $bot = null;

    /** @var array<string, string> */
    private array $assignments;

    private bool $personal = false;

    /**
     * @param  array{name: string, visitor: string, lifetime: int, path: string, domain: ?string, secure: ?bool, same_site: ?string}  $cookie
     */
    public function __construct(
        private readonly Request $request,
        private readonly QueueingFactory $cookies,
        private readonly ?BotDetector $detector,
        private readonly array $cookie,
    ) {
        $this->assignments = AssignmentCookie::decode($this->read($cookie['name']));
    }

    /**
     * What is known about the visitor, without giving an id to one that has none.
     */
    public function context(): Context
    {
        return new Context($this->visitorId ?? $this->knownVisitorId(), $this->isBot());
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

    private function read(string $name): ?string
    {
        $value = $this->request->cookies->get($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function queue(string $name, string $value): void
    {
        $this->personal = true;

        $this->cookies->queue($this->cookies->make(
            $name,
            $value,
            $this->cookie['lifetime'],
            $this->cookie['path'],
            $this->cookie['domain'],
            $this->cookie['secure'],
            false,
            false,
            $this->cookie['same_site'],
        ));
    }
}
