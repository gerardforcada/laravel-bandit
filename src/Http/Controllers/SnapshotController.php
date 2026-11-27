<?php

namespace Forcada\Bandit\Http\Controllers;

use Forcada\Bandit\Bandit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the snapshots as a cacheable document, so browsers and edge workers can choose
 * variants without reaching the application.
 */
final class SnapshotController
{
    public function __invoke(Request $request, Bandit $bandit): Response
    {
        $response = new JsonResponse(['experiments' => (object) $bandit->snapshots()]);
        $maxAge = (int) config('bandit.snapshots.max_age', 30);

        $response->setEtag(sha1((string) $response->getContent()));
        $response->setPublic();
        $response->setMaxAge($maxAge);
        $response->isNotModified($request);

        return $response;
    }
}
