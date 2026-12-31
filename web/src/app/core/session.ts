import { Injectable, computed, signal } from '@angular/core';
import { API_BASE, API_MODE } from './build-config';
import { HttpOrdersApi } from './api/http-adapter';
import { MockOrdersApi } from './api/mock-adapter';
import type { OrdersApi } from './api/orders-api';
import { ApiProblem } from './api/problem';
import type { User } from './api/models';

const TOKEN_KEY = 'portfolio:orders:token';

/** Sessão e a instância única do adaptador. O token persiste; o estado do mock não. */
@Injectable({ providedIn: 'root' })
export class Session {
  readonly user = signal<User | null>(null);
  readonly isManager = computed(() => this.user()?.role === 'manager');
  readonly mode = API_MODE;
  private readonly token = signal<string | null>(readToken());
  readonly api: OrdersApi =
    API_MODE === 'mock' ? new MockOrdersApi(() => this.token()) : new HttpOrdersApi(API_BASE, () => this.token(), undefined, () => this.clear());

  /** Confirma o token guardado com o servidor (ou mock). Sem sessão válida, devolve false. */
  async restore(): Promise<boolean> {
    if (this.user()) return true;
    if (!this.token()) return false;
    try {
      this.user.set(await this.api.me());
      return true;
    } catch (err) {
      if (err instanceof ApiProblem && err.code === 'unauthenticated') this.clear();
      return false;
    }
  }

  async login(email: string, password: string): Promise<void> {
    const { token, user } = await this.api.login(email, password);
    this.token.set(token);
    writeToken(token);
    this.user.set(user);
  }

  /** Sai também no servidor: apagar só aqui deixaria o token válido até vencer. Sem rede, sai do mesmo jeito. */
  async logout(): Promise<void> {
    await this.api.logout().catch(() => undefined);
    this.clear();
  }

  clear(): void {
    this.token.set(null);
    this.user.set(null);
    writeToken(null);
  }
}

function readToken(): string | null {
  try {
    return localStorage.getItem(TOKEN_KEY);
  } catch {
    return null;
  }
}

function writeToken(token: string | null): void {
  try {
    if (token) localStorage.setItem(TOKEN_KEY, token);
    else localStorage.removeItem(TOKEN_KEY);
  } catch {
    // sem armazenamento: a sessão vale até recarregar
  }
}
