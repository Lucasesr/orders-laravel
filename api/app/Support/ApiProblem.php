<?php

namespace App\Support;

use App\Enums\ProblemCode;
use RuntimeException;

/** Erro de domínio que vira application/problem+json com status e código fixos. */
final class ApiProblem extends RuntimeException
{
    /** @param array<string, array<int, string>> $errors */
    public function __construct(
        public readonly int $status,
        public readonly ProblemCode $problem,
        string $detail,
        public readonly array $errors = [],
    ) {
        parent::__construct($detail);
    }

    public static function conflict(ProblemCode $code, string $detail): self
    {
        return new self(409, $code, $detail);
    }
}
