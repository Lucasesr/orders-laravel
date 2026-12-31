import { FIXTURE } from './fixture-data';
import type { OrdersApi } from './orders-api';
import { ApiProblem } from './problem';
import {
  ORDER_STATUSES,
  type CreateLine,
  type CreateResult,
  type Customer,
  type Order,
  type OrderEvent,
  type OrderItem,
  type OrderQuery,
  type OrderStatus,
  type Page,
  type Product,
  type Role,
  type Summary,
  type User,
} from './models';

interface FixtureData {
  users: { id: string; name: string; email: string; role: Role }[];
  customers: Customer[];
  products: Product[];
  orders: Order[];
}

const DEMO_PASSWORD = 'demo-password';
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export interface MockOptions {
  /** Atraso entre approved -> processing e processing -> shipped. Padrão: 2500 ms. */
  progressDelayMs?: number;
  now?: () => Date;
}

/**
 * Adaptador em memória. Aplica as mesmas regras do backend: ordem de erros, idempotência,
 * actionId, estoque com rollback, transições e progressão. Estado some ao recarregar a página;
 * a sessão (token) não, por isso a UI precisa tratar pedido que sumiu.
 */
export class MockOrdersApi implements OrdersApi {
  private readonly data = structuredClone(FIXTURE as FixtureData);
  private readonly idempotency = new Map<string, { hash: string; orderId: string }>();
  private readonly decisions = new Map<string, { orderId: string; action: 'approve' | 'reject' }>();
  private nextNumber: number;
  private readonly revoked = new Set<string>();
  private readonly progressDelayMs: number;
  private readonly now: () => Date;
  private readonly token: () => string | null;

  constructor(token: () => string | null, options: MockOptions = {}) {
    this.token = token;
    this.progressDelayMs = options.progressDelayMs ?? 2500;
    this.now = options.now ?? (() => new Date());
    this.nextNumber = Math.max(...this.data.orders.map((o) => Number(o.number.slice(4))));
  }

  // ---- sessão ----

  async login(email: string, password: string) {
    const errors: Record<string, string[]> = {};
    if (!email || !EMAIL.test(email)) errors['email'] = ['invalid'];
    if (!password) errors['password'] = ['required'];
    if (Object.keys(errors).length) throw new ApiProblem(422, 'validation_failed', '', errors);
    const found = this.data.users.find((u) => u.email.toLowerCase() === email.toLowerCase());
    if (!found || password !== DEMO_PASSWORD) throw new ApiProblem(401, 'invalid_credentials');
    return { token: `mock:${found.id}:${Math.random().toString(36).slice(2)}`, user: this.toUser(found) };
  }

  async logout() {
    this.auth();
    this.revoked.add(this.token()!);
  }

  async me() {
    return this.toUser(this.auth());
  }

  // ---- catálogo ----

  async customers() {
    this.auth();
    return this.data.customers.map((c) => ({ ...c }));
  }

  async products(search?: string) {
    this.auth();
    const term = search ? fold(search.trim()) : '';
    return this.data.products.filter((p) => !term || fold(p.name).includes(term) || fold(p.sku).includes(term)).map((p) => ({ ...p }));
  }

  async summary(): Promise<Summary> {
    this.auth();
    const byStatus = Object.fromEntries(ORDER_STATUSES.map((s) => [s, 0])) as Record<OrderStatus, number>;
    let pendingTotalCents = 0;
    for (const o of this.data.orders) {
      byStatus[o.status] += 1;
      if (o.status === 'pending_approval') pendingTotalCents += o.totalCents;
    }
    const lowStock = this.data.products.filter((p) => p.stock <= p.lowStockThreshold).sort((a, b) => a.stock - b.stock || a.id.localeCompare(b.id));
    return { byStatus, pendingTotalCents, lowStock: lowStock.map((p) => ({ ...p })) };
  }

  // ---- pedidos ----

  async listOrders(query: OrderQuery): Promise<Page<Order>> {
    this.auth();
    const errors: Record<string, string[]> = {};
    if (query.status !== undefined && !ORDER_STATUSES.includes(query.status)) errors['status'] = ['invalid'];
    if (query.page !== undefined && (!Number.isInteger(query.page) || query.page < 1)) errors['page'] = ['invalid'];
    if (query.perPage !== undefined && (!Number.isInteger(query.perPage) || query.perPage < 1 || query.perPage > 100)) errors['perPage'] = ['invalid'];
    if (Object.keys(errors).length) throw new ApiProblem(422, 'validation_failed', '', errors);

    const term = query.search ? fold(query.search.trim()) : '';
    const all = this.sortedOrders().filter(
      (o) => (!query.status || o.status === query.status) && (!term || fold(o.number).includes(term) || fold(o.customer.name).includes(term)),
    );
    const page = query.page ?? 1;
    const perPage = query.perPage ?? 20;
    return {
      data: all.slice((page - 1) * perPage, page * perPage).map(clone),
      meta: { page, perPage, total: all.length },
    };
  }

  async getOrder(id: string) {
    this.auth();
    return clone(this.find(id));
  }

  async createOrder(idempotencyKey: string, customerId: string, items: CreateLine[]): Promise<CreateResult> {
    const user = this.auth();
    const errors: Record<string, string[]> = {};
    if (idempotencyKey.length < 8 || idempotencyKey.length > 255) errors['Idempotency-Key'] = ['length'];
    if (!customerId) errors['customerId'] = ['required'];
    if (!items.length) errors['items'] = ['min'];
    items.forEach((line, i) => {
      if (!line.productId) errors[`items.${i}.productId`] = ['required'];
      if (!Number.isInteger(line.quantity) || line.quantity < 1 || line.quantity > 100000) errors[`items.${i}.quantity`] = ['invalid'];
    });
    if (Object.keys(errors).length) throw new ApiProblem(422, 'validation_failed', '', errors);

    const hash = requestHash(customerId, items);
    const key = `${user.id}\u0000${idempotencyKey}`;
    const known = this.idempotency.get(key);
    if (known) {
      if (known.hash !== hash) throw new ApiProblem(409, 'idempotency_conflict');
      return { order: clone(this.find(known.orderId)), created: false };
    }

    const customer = this.data.customers.find((c) => c.id === customerId);
    if (!customer) throw new ApiProblem(422, 'validation_failed', '', { customerId: ['not_found'] });
    const quantities = new Map<string, number>();
    for (const line of items) quantities.set(line.productId, (quantities.get(line.productId) ?? 0) + line.quantity);
    const lines: OrderItem[] = [];
    const unknown: string[] = [];
    for (const [productId, quantity] of quantities) {
      const product = this.data.products.find((p) => p.id === productId);
      if (!product) unknown.push(productId);
      else lines.push({ productId, sku: product.sku, name: product.name, quantity, unitPriceCents: product.priceCents });
    }
    if (unknown.length) throw new ApiProblem(422, 'validation_failed', '', { items: [`not_found:${unknown.join(',')}`] });

    this.nextNumber += 1;
    const at = this.nowIso();
    const order: Order = {
      id: `ord_${String(this.nextNumber).padStart(3, '0')}`,
      number: `PED-${this.nextNumber}`,
      status: 'pending_approval',
      customer: { ...customer },
      items: lines,
      totalCents: lines.reduce((sum, l) => sum + l.quantity * l.unitPriceCents, 0),
      createdAt: at,
      events: [{ type: 'created', at, actor: user.name, note: null }],
    };
    this.data.orders.push(order);
    this.idempotency.set(key, { hash, orderId: order.id });
    return { order: clone(order), created: true };
  }

  async approve(id: string, actionId: string, note?: string): Promise<Order> {
    const user = this.requireManager();
    const order = this.find(id);
    if (note !== undefined && note.length > 500) throw new ApiProblem(422, 'validation_failed', '', { note: ['max'] });
    this.checkActionId(actionId);
    const replay = this.decisions.get(actionId);
    if (replay) {
      if (replay.orderId === id && replay.action === 'approve') return clone(order);
      throw new ApiProblem(409, 'action_id_conflict');
    }
    if (!canMove(order.status, 'approved')) throw new ApiProblem(409, 'invalid_transition');

    const need = new Map<string, number>();
    for (const line of order.items) need.set(line.productId, (need.get(line.productId) ?? 0) + line.quantity);
    const short = [...need].filter(([pid, q]) => (this.data.products.find((p) => p.id === pid)?.stock ?? 0) < q);
    if (short.length) throw new ApiProblem(409, 'insufficient_stock');

    for (const [pid, q] of need) {
      const product = this.data.products.find((p) => p.id === pid);
      if (product) product.stock -= q;
    }
    order.status = 'approved';
    order.events.push(this.event('approved', user.name, note));
    this.decisions.set(actionId, { orderId: id, action: 'approve' });
    this.scheduleProgress(order.id);
    return clone(order);
  }

  async reject(id: string, actionId: string, note: string): Promise<Order> {
    const user = this.requireManager();
    const order = this.find(id);
    const errors: Record<string, string[]> = {};
    if (note.length < 3 || note.length > 500) errors['note'] = ['length'];
    if (Object.keys(errors).length) throw new ApiProblem(422, 'validation_failed', '', errors);
    this.checkActionId(actionId);
    const replay = this.decisions.get(actionId);
    if (replay) {
      if (replay.orderId === id && replay.action === 'reject') return clone(order);
      throw new ApiProblem(409, 'action_id_conflict');
    }
    if (!canMove(order.status, 'rejected')) throw new ApiProblem(409, 'invalid_transition');
    order.status = 'rejected';
    order.events.push(this.event('rejected', user.name, note));
    this.decisions.set(actionId, { orderId: id, action: 'reject' });
    return clone(order);
  }

  // ---- internos ----

  private auth(): FixtureData['users'][number] {
    const match = this.token()?.match(/^mock:(usr_\d+):[a-z0-9]+$/);
    const user = match ? this.data.users.find((u) => u.id === match[1]) : undefined;
    if (!user || this.revoked.has(this.token()!)) throw new ApiProblem(401, 'unauthenticated');
    return user;
  }

  private requireManager(): FixtureData['users'][number] {
    const user = this.auth();
    if (user.role !== 'manager') throw new ApiProblem(403, 'forbidden');
    return user;
  }

  private find(id: string): Order {
    const order = this.data.orders.find((o) => o.id === id);
    if (!order) throw new ApiProblem(404, 'not_found');
    return order;
  }

  private checkActionId(actionId: string): void {
    if (!UUID.test(actionId)) throw new ApiProblem(422, 'validation_failed', '', { actionId: ['uuid'] });
  }

  private event(type: OrderEvent['type'], actor: string | null, note?: string | null): OrderEvent {
    return { type, at: this.nowIso(), actor, note: note ?? null };
  }

  private scheduleProgress(orderId: string): void {
    const step = (from: OrderStatus, to: OrderStatus, eventType: OrderEvent['type']) => {
      const order = this.data.orders.find((o) => o.id === orderId);
      if (!order || order.status !== from) return; // idempotente: não avança estado que já mudou
      order.status = to;
      order.events.push(this.event(eventType, null, null));
    };
    setTimeout(() => {
      step('approved', 'processing', 'processing');
      setTimeout(() => step('processing', 'shipped', 'shipped'), this.progressDelayMs);
    }, this.progressDelayMs);
  }

  private sortedOrders(): Order[] {
    return [...this.data.orders].sort((a, b) => b.createdAt.localeCompare(a.createdAt) || numericId(b.id) - numericId(a.id));
  }

  private toUser(u: FixtureData['users'][number]): User {
    return { id: u.id, name: u.name, email: u.email, role: u.role };
  }

  private nowIso(): string {
    return this.now().toISOString().replace(/\.\d{3}Z$/, 'Z');
  }
}

function canMove(from: OrderStatus, to: OrderStatus): boolean {
  if (from === 'pending_approval') return to === 'approved' || to === 'rejected';
  if (from === 'approved') return to === 'processing';
  if (from === 'processing') return to === 'shipped';
  return false;
}

function requestHash(customerId: string, items: CreateLine[]): string {
  const lines = items.map((i) => [i.productId, i.quantity] as const).sort((a, b) => (a[0] === b[0] ? a[1] - b[1] : a[0] < b[0] ? -1 : 1));
  return JSON.stringify({ customerId, items: lines });
}

/** Mesmo efeito da collation ai/ci do MySQL: ignora caixa e acentos. */
export function fold(text: string): string {
  return text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();
}

function numericId(id: string): number {
  return Number(id.replace(/\D/g, ''));
}

function clone<T>(value: T): T {
  return structuredClone(value);
}
