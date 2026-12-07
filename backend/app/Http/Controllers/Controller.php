<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Query strings carry booleans as "true" / "false", which Laravel's
     * boolean rule rejects: turn them into real booleans before validating.
     */
    protected function queryBooleans(Request $request, string ...$keys): void
    {
        foreach ($keys as $key) {
            if ($request->has($key)) {
                $value = $request->query($key);
                $request->merge([$key => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value]);
            }
        }
    }
}
