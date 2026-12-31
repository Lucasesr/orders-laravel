import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { Session } from './session';

/** Sem sessão válida, manda para o login. Token guardado é conferido com o servidor antes. */
export const authGuard: CanActivateFn = async () => {
  const session = inject(Session);
  const router = inject(Router);
  return (await session.restore()) ? true : router.parseUrl('/login');
};
