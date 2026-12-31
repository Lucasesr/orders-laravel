<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $fillable = ['public_id', 'name', 'email', 'password', 'role'];

    protected $hidden = ['password', 'remember_token'];

    public function isManager(): bool
    {
        return $this->role === 'manager';
    }

    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }
}
