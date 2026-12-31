<?php

namespace Modules\Tagtoa\App\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    protected string $moduleNamespace = 'Modules\Tagtoa\App\Http\Controllers';

    public function boot(): void
    {
        parent::boot();
    }

    /**
     * Middleware propres au module, posés sur TOUTES ses pages web. Une seule liste, partagée avec les tests (TestCase) : ce que la
     * suite exerce est exactement ce qui tourne en production, jamais une copie qui dérive.
     */
    public const MODULE_MIDDLEWARE = [
        \Modules\Tagtoa\App\Http\Middleware\SetLocale::class,
        \Modules\Tagtoa\App\Http\Middleware\SecurityHeaders::class,
        \Modules\Tagtoa\App\Http\Middleware\FriendlyErrors::class,
    ];

    public function map(): void
    {
        $this->mapApiRoutes();
        $this->mapWebRoutes();
    }

    protected function mapWebRoutes(): void
    {
        Route::middleware(array_merge(['web'], self::MODULE_MIDDLEWARE))
            ->namespace($this->moduleNamespace)
            ->group(module_path('Tagtoa', '/routes/web.php'));
    }

    protected function mapApiRoutes(): void
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->moduleNamespace)
            ->group(module_path('Tagtoa', '/routes/api.php'));
    }
}
