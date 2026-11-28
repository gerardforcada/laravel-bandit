<?php

namespace Forcada\Bandit\Http\Controllers;

use Forcada\Bandit\Bandit;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receives the impressions and rewards browsers report. The body is read as JSON
 * whatever its content type, since beacons cannot set one freely.
 */
final class EventController
{
    private const LIMIT = 50;

    public function __invoke(Request $request, Bandit $bandit): Response
    {
        $events = json_decode($request->getContent(), true)['events'] ?? null;

        if (! is_array($events) || count($events) > self::LIMIT) {
            return new Response('', 422);
        }

        foreach ($events as $event) {
            $type = is_array($event) ? ($event['type'] ?? null) : null;

            if ($type === 'impression') {
                $this->impression($bandit, $event);
            } elseif ($type === 'reward') {
                $this->reward($bandit, $event);
            }
        }

        $response = new Response('', 204);

        // No cookie middleware runs here, so the trial cookie is attached by hand.
        foreach ($bandit->cookies() as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function impression(Bandit $bandit, array $event): void
    {
        if (is_string($event['experiment'] ?? null) && is_string($event['variant'] ?? null)) {
            $bandit->clientImpression($event['experiment'], $event['variant']);
        }
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function reward(Bandit $bandit, array $event): void
    {
        $value = $event['value'] ?? 1.0;

        if (is_string($event['goal'] ?? null) && is_numeric($value)) {
            $bandit->reward($event['goal'], (float) $value);
        }
    }
}
