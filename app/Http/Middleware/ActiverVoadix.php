<?php

namespace App\Http\Middleware;

use App\Support\Marque;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Pose la marque et la langue des pages servies sur le domaine VOADIX. */
class ActiverVoadix
{
    public function handle(Request $request, Closure $next, string $langue): Response
    {
        (new Marque('voadix', $langue))->activer();

        return $next($request);
    }
}
