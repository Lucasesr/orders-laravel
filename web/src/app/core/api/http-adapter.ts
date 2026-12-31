import type { OrdersApi } from './orders-api';
import { ApiProblem } from './problem';
import type { CreateLine, CreateResult, Customer, Order, OrderQuery, Page, Product, ProblemCode, Summary, User } from './models';

export type FetchFn = (url: string, init: RequestInit) => Promise<Response>;

const KNOWN_CODES: readonly string[] = [
  'invalid_credentials', 'unauthenticated', 'forbidden', 'not_found', 'method_not_allowed', 'validation_failed',
  'invalid_transition', 'insufficient_stock', 'action_id_conflict', 'idempotency_conflict', 'rate_limited', 'internal_error',
];

interface Call {
  method: 'GET' | 'POST';
  path: string;
  body?: unknown;
  headers?: Record<string, string>;
  query?: Record<string, string | number | undefined>;
}

/** Adaptador HTTP fino: traduz respostas e problemas; não aplica regra de negócio. */
export class HttpOrdersApi implements OrdersApi {
  constructor(
    private readonly baseUrl: string,
    private readonly token: () => string | null,
    private readonly fetchFn: FetchFn = (url, init) => fetch(url, init),
    /** Token recusado no meio do uso (venceu ou foi revogado). */
    private readonly onUnauthenticated: () => void = () => undefined,
  ) {}

  async login(email: string, password: string) {
    return (await this.call<{ token: string; user: User }>({ method: 'POST', path: '/auth/login', body: { email, password } })).body;
  }

  async logout() {
    await this.call<void>({ method: 'POST', path: '/auth/logout' });
  }

  async me() {
    return (await this.call<User>({ method: 'GET', path: '/me' })).body;
  }

  async customers() {
    return (await this.call<Customer[]>({ method: 'GET', path: '/customers' })).body;
  }

  async products(search?: string) {
    return (await this.call<Product[]>({ method: 'GET', path: '/products', query: { search } })).body;
  }

  async summary() {
    return (await this.call<Summary>({ method: 'GET', path: '/summary' })).body;
  }

  async listOrders(query: OrderQuery) {
    const q = { status: query.status, search: query.search, page: query.page, perPage: query.perPage };
    return (await this.call<Page<Order>>({ method: 'GET', path: '/orders', query: q })).body;
  }

  async getOrder(id: string) {
    return (await this.call<Order>({ method: 'GET', path: `/orders/${encodeURIComponent(id)}` })).body;
  }

  async createOrder(idempotencyKey: string, customerId: string, items: CreateLine[]): Promise<CreateResult> {
    const { body, status } = await this.call<Order>({
      method: 'POST',
      path: '/orders',
      body: { customerId, items },
      headers: { 'Idempotency-Key': idempotencyKey },
    });
    return { order: body, created: status === 201 };
  }

  async approve(id: string, actionId: string, note?: string) {
    const body = note ? { actionId, note } : { actionId };
    return (await this.call<Order>({ method: 'POST', path: `/orders/${encodeURIComponent(id)}/approve`, body })).body;
  }

  async reject(id: string, actionId: string, note: string) {
    return (await this.call<Order>({ method: 'POST', path: `/orders/${encodeURIComponent(id)}/reject`, body: { actionId, note } })).body;
  }

  private async call<T>(c: Call): Promise<{ body: T; status: number }> {
    const url = new URL(this.baseUrl.replace(/\/$/, '') + c.path);
    for (const [key, value] of Object.entries(c.query ?? {})) {
      if (value !== undefined && value !== '') url.searchParams.set(key, String(value));
    }
    const headers: Record<string, string> = { Accept: 'application/json', ...c.headers };
    if (c.body !== undefined) headers['Content-Type'] = 'application/json';
    const token = this.token();
    if (token) headers['Authorization'] = `Bearer ${token}`;

    let res: Response;
    try {
      res = await this.fetchFn(url.toString(), { method: c.method, headers, body: c.body === undefined ? undefined : JSON.stringify(c.body) });
    } catch {
      throw new ApiProblem(0, 'network_error');
    }
    const text = await res.text();
    const json = parseObject(text);
    if (!res.ok) {
      const code = typeof json?.['code'] === 'string' && KNOWN_CODES.includes(json['code']) ? (json['code'] as ProblemCode) : 'internal_error';
      if (code === 'unauthenticated') this.onUnauthenticated();
      const detail = typeof json?.['detail'] === 'string' ? json['detail'] : '';
      const errors = (json?.['errors'] ?? {}) as Record<string, string[]>;
      throw new ApiProblem(res.status, code, detail, errors);
    }
    return { body: (text ? JSON.parse(text) : undefined) as T, status: res.status };
  }
}

function parseObject(text: string): Record<string, unknown> | undefined {
  if (!text) return undefined;
  try {
    const value: unknown = JSON.parse(text);
    return typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : undefined;
  } catch {
    return undefined;
  }
}
