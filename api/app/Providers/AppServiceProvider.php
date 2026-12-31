<?php

namespace App\Providers;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        // Contrato: objetos saem sem envelope "data". A lista paginada monta o seu próprio envelope.
        JsonResource::withoutWrapping();
    }
}
