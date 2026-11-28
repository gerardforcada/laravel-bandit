<?php

namespace Forcada\Bandit\Contracts;

use Illuminate\Http\Request;

/**
 * Says what is known about the visitor behind a request, for experiments that tell
 * visitors apart. It runs on every request an experiment is used in, including the ones
 * browsers send to report events, so it should rely on what every request carries:
 * headers, cookies, the signed-in user.
 */
interface AttributeResolver
{
    /**
     * @return array<string, mixed> attribute => value, for example ['device' => 'mobile']
     */
    public function attributes(Request $request): array;
}
