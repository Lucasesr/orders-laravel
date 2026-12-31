<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

it('token expira', function () {
    $token = $this->postJson('/api/auth/login', ['email' => 'seller@example.com', 'password' => 'demo-password'])->json('token');
    $auth = ['Authorization' => 'Bearer '.$token];
    $this->getJson('/api/me', $auth)->assertOk();
    app('auth')->forgetGuards();
    $this->travel(9)->hours();
    $this->getJson('/api/me', $auth)->assertStatus(401);
});

it('confere a senha contra um hash também quando o e-mail não existe', function () {
    Hash::shouldReceive('make')->andReturn('hash-de-comparacao');
    Hash::shouldReceive('check')->once()->with('x', 'hash-de-comparacao')->andReturnFalse();
    $this->postJson('/api/auth/login', ['email' => 'ninguem@example.com', 'password' => 'x'])->assertStatus(401);
});

it('variações do mesmo e-mail dividem o limite de tentativas', function () {
    foreach (['manager@example.com', 'MANAGER@example.com', 'mánager@example.com', 'manáger@example.com', 'mañager@example.com'] as $email) {
        $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'x'])->assertStatus(401);
    }
    $this->postJson('/api/auth/login', ['email' => 'manager@example.com', 'password' => 'x'])->assertStatus(429);
});

it('limita falhas de login por IP, mesmo trocando de e-mail', function () {
    for ($i = 0; $i < 20; $i++) {
        $this->postJson('/api/auth/login', ['email' => "u{$i}@example.com", 'password' => 'x'])->assertStatus(401);
    }
    $this->postJson('/api/auth/login', ['email' => 'outro@example.com', 'password' => 'x'])->assertStatus(429);
});

it('busca trata SQL como texto e recusa lista', function () {
    $api = $this->actingAs(User::where('email', 'seller@example.com')->firstOrFail(), 'sanctum');
    $total = DB::table('products')->count();
    foreach (["' OR '1'='1", "x') UNION SELECT password FROM users -- ", '%', '_'] as $attack) {
        $api->getJson('/api/products?search='.urlencode($attack))->assertOk()->assertJsonCount(0);
        $api->getJson('/api/orders?search='.urlencode($attack))->assertOk()->assertJsonPath('meta.total', 0);
    }
    expect(DB::table('products')->count())->toBe($total);
    $api->getJson('/api/products?search[]=x')->assertStatus(422);
    $api->getJson('/api/orders?page=9223372036854775807')->assertStatus(422);
});

it('pedido tem número máximo de itens', function () {
    $items = array_fill(0, 101, ['productId' => 'prd_001', 'quantity' => 1]);
    $this->actingAs(User::where('email', 'seller@example.com')->firstOrFail(), 'sanctum')
        ->withHeader('Idempotency-Key', 'itens-demais-1')
        ->postJson('/api/orders', ['customerId' => 'cus_001', 'items' => $items])->assertStatus(422);
});

it('não expõe página inicial do framework', fn () => $this->get('/')->assertNotFound());
