<?php

namespace App\Support;

use App\Enums\ProblemCode;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Converte qualquer erro de /api em application/problem+json (RFC 9457).
 * Mensagens são fixas: nada de stack trace, classe ou SQL na resposta.
 */
final class ProblemResponse
{
    public static function from(Throwable $e, Request $request): JsonResponse
    {
        [$status, $code, $detail, $errors, $headers] = match (true) {
            $e instanceof ApiProblem => [$e->status, $e->problem, $e->getMessage(), $e->errors, []],
            $e instanceof ValidationException => [422, ProblemCode::ValidationFailed, 'Os dados enviados são inválidos.', $e->errors(), []],
            $e instanceof AuthenticationException => [401, ProblemCode::Unauthenticated, 'Autenticação necessária.', [], []],
            $e instanceof AccessDeniedHttpException => [403, ProblemCode::Forbidden, 'Ação não permitida para este perfil.', [], []],
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => [404, ProblemCode::NotFound, 'Recurso não encontrado.', [], []],
            $e instanceof MethodNotAllowedHttpException => [405, ProblemCode::MethodNotAllowed, 'Método não permitido.', [], []],
            $e instanceof ThrottleRequestsException => [429, ProblemCode::RateLimited, 'Muitas tentativas. Aguarde antes de tentar de novo.', [], ['Retry-After' => (string) ($e->getHeaders()['Retry-After'] ?? 60)]],
            $e instanceof HttpException && $e->getStatusCode() === 403 => [403, ProblemCode::Forbidden, 'Ação não permitida para este perfil.', [], []],
            default => [500, ProblemCode::InternalError, 'Erro interno. Tente novamente mais tarde.', [], []],
        };

        if ($status === 500) {
            report($e);
        }

        $body = [
            'type' => 'urn:problem:orders:'.$code->value,
            'title' => self::title($status),
            'status' => $status,
            'code' => $code->value,
            'detail' => $detail,
        ];
        if ($errors) {
            $body['errors'] = $errors;
        }

        return response()->json($body, $status, $headers + ['Content-Type' => 'application/problem+json']);
    }

    private static function title(int $status): string
    {
        return match ($status) {
            401 => 'Não autenticado',
            403 => 'Proibido',
            404 => 'Não encontrado',
            405 => 'Método não permitido',
            409 => 'Conflito',
            422 => 'Dados inválidos',
            429 => 'Muitas requisições',
            default => $status >= 500 ? 'Erro interno' : 'Erro',
        };
    }
}
