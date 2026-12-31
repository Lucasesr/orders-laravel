<?php

namespace App\Http\Controllers\Api;

use App\Enums\ProblemCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\ApiProblem;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    private const MAX_FAILURES = 5;

    private const MAX_FAILURES_PER_IP = 20;

    private const DECAY_SECONDS = 60;

    public function login(LoginRequest $request): JsonResponse
    {
        $key = 'login:'.Str::lower($request->string('email')).'|'.$request->ip();

        // Por IP também: senão basta trocar de e-mail a cada tentativa.
        $ipKey = 'login-ip:'.$request->ip();

        foreach ([[$key, self::MAX_FAILURES], [$ipKey, self::MAX_FAILURES_PER_IP]] as [$limitKey, $max]) {
            if (RateLimiter::tooManyAttempts($limitKey, $max)) {
                throw new ThrottleRequestsException('Too many login attempts.', null, ['Retry-After' => (string) RateLimiter::availableIn($limitKey)]);
            }
        }

        $user = User::query()->where('email', $request->string('email'))->first();
        // E-mail inexistente também passa por um hash: sem isso, a resposta mais rápida revelaria quem tem conta.
        $matches = Hash::check($request->string('password')->toString(), $user->password ?? self::dummyHash());
        if (! $user || ! $matches) {
            // Só falhas contam: login correto nunca bloqueia o próprio teste.
            RateLimiter::hit($key, self::DECAY_SECONDS);
            RateLimiter::hit($ipKey, self::DECAY_SECONDS);
            throw new ApiProblem(401, ProblemCode::InvalidCredentials, 'E-mail ou senha inválidos.');
        }

        RateLimiter::clear($key);

        return response()->json([
            'token' => $user->createToken('orders-web')->plainTextToken,
            'user' => new UserResource($user),
        ]);
    }

    /** Mesmo algoritmo e custo das senhas reais, guardado para não calcular um hash a mais por tentativa. */
    private static function dummyHash(): string
    {
        return Cache::rememberForever('login-dummy-hash', fn () => Hash::make(Str::random(40)));
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }
}
