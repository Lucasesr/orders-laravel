import { ApiProblem } from './api/problem';
import type { MessageKey } from './i18n/messages';

/** Converte erro em texto localizado. Decide pelo `code`; o texto do servidor nunca aparece. */
export function errorKey(err: unknown): MessageKey {
  if (err instanceof ApiProblem) return `error.${err.code}` as MessageKey;
  return 'error.generic';
}

/** Status de pedido sem dados fictícios: aceita só valores do contrato. */
export function isStatusParam(value: string | null): value is import('./api/models').OrderStatus {
  return value === 'pending_approval' || value === 'approved' || value === 'processing' || value === 'shipped' || value === 'rejected';
}

/** Número de página válido ou 1: parâmetro de URL inválido nunca quebra a tela. */
export function pageParam(value: string | null): number {
  const n = Number(value);
  return Number.isInteger(n) && n >= 1 && n <= 10000 ? n : 1;
}
