import type { ProblemCode } from './models';

/** Erro de API já convertido. A interface decide pelo `code`, nunca pelo texto de `detail`. */
export class ApiProblem extends Error {
  constructor(
    readonly status: number,
    readonly code: ProblemCode | 'network_error',
    readonly detail = '',
    readonly errors: Readonly<Record<string, readonly string[]>> = {},
  ) {
    super(code);
    this.name = 'ApiProblem';
  }
}
