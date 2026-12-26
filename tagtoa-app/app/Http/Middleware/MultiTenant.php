<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `multi_tenant` : un utilisateur sans compte (tenant_id) n'entre pas dans le back-office.
 *
 * Le cloisonnement lui-même est fait par le module (Support\Tenant + portée
 * automatique des modèles) ; ici on garantit seulement qu'il a une base sur
 * laquelle travailler. Mieux vaut un refus net qu'une portée « sans tenant ».
 */
class MultiTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_if(! $user || blank($user->tenant_id), 403);

        return $next($request);
    }
}
