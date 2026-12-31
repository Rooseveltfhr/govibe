<?php

use App\Providers\AppServiceProvider;
use Modules\Tagtoa\App\Providers\TagtoaServiceProvider;

return [
    AppServiceProvider::class,
    // Le module TAGTOA (dépendance Composer tagtoa/tagtoa). Auto-découverte
    // volontairement non utilisée : ce qui se charge doit se lire ici.
    TagtoaServiceProvider::class,
];
