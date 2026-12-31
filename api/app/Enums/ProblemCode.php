<?php

namespace App\Enums;

/**
 * Códigos de problema da API. invalid_transition e insufficient_stock vêm do contrato;
 * os demais são escolhas deste projeto e estão listados no README.
 */
enum ProblemCode: string
{
    case InvalidCredentials = 'invalid_credentials';
    case Unauthenticated = 'unauthenticated';
    case Forbidden = 'forbidden';
    case NotFound = 'not_found';
    case MethodNotAllowed = 'method_not_allowed';
    case ValidationFailed = 'validation_failed';
    case InvalidTransition = 'invalid_transition';
    case InsufficientStock = 'insufficient_stock';
    case ActionIdConflict = 'action_id_conflict';
    case IdempotencyConflict = 'idempotency_conflict';
    case RateLimited = 'rate_limited';
    case InternalError = 'internal_error';
}
