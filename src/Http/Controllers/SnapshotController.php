<?php

namespace Forcada\Bandit\Http\Controllers;

use Forcada\Bandit\Snapshots\SnapshotPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the snapshots as a cacheable document, so browsers and edge workers can choose
 * variants without reaching the application.
 */
final class SnapshotController
{
    public function __invoke(Request $request, SnapshotPublisher $publisher): Response
    {
        $response = JsonResponse::fromJsonString($publisher->document());
        $response->setEtag(sha1((string) $response->getContent()));
        $response->setPublic();
        $response->setMaxAge((int) config('bandit.snapshots.max_age'));
        $response->isNotModified($request);

        return $response;
    }
}
