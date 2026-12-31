<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Spatie\Permission\Traits\HasRoles;

/**
 * Utilisateur TAGTOA.
 *
 * `tenant_id` est l'identifiant du COMPTE (le propriétaire) : le module s'en
 * sert pour tout cloisonner (voir Modules\Tagtoa\App\Support\Host). Il est
 * attribué une fois à la création et ne change jamais — c'est une frontière de
 * sécurité, d'où son absence de `$fillable` : aucun formulaire ne peut le poser.
 */
class User extends Authenticatable
{
    use HasFactory, HasRoles, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'phone'];

    protected $hidden = ['password', 'remember_token'];

    /**
     * Actif par défaut — aussi EN MÉMOIRE. Sans cela, un utilisateur tout juste
     * créé a `is_active = null` jusqu'au prochain chargement (la valeur par
     * défaut ne vit qu'en base) et ValidUser le prendrait pour un compte
     * désactivé.
     */
    protected $attributes = ['is_active' => true];

    protected static function booted(): void
    {
        static::creating(function (self $user) {
            $user->tenant_id ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'is_active'         => 'boolean',
        ];
    }
}
