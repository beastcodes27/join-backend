<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $attributes = ['status' => 'active', 'is_admin' => false];

    protected $fillable = ['firebase_uid', 'name', 'username', 'email', 'email_verified_at', 'password', 'avatar', 'status', 'is_admin'];

    protected $hidden = ['password', 'remember_token', 'firebase_uid'];

    protected function casts(): array
    {
        return ['is_admin' => 'boolean'];
    }

    public function meetings(): HasMany
    {
        return $this->hasMany(Meeting::class, 'host_id');
    }
}
