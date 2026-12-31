import { Component, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import type { Customer, Product } from '../../core/api/models';
import { errorKey } from '../../core/errors';
import { I18n } from '../../core/i18n/i18n';
import { Session } from '../../core/session';

interface Line {
  key: number;
  productId: string;
  quantity: number;
}

/**
 * Criação (fluxo do vendedor). A Idempotency-Key é gerada uma vez e só troca quando o conteúdo do
 * formulário muda, então reenviar após falha de rede não cria um segundo pedido.
 */
@Component({
  selector: 'app-order-create',
  templateUrl: './order-create.html',
})
export class OrderCreatePage {
  readonly i18n = inject(I18n);
  readonly session = inject(Session);
  private readonly router = inject(Router);
  readonly customers = signal<Customer[]>([]);
  readonly products = signal<Product[]>([]);
  readonly loading = signal(true);
  readonly loadError = signal<string | null>(null);
  readonly customerId = signal('');
  readonly lines = signal<Line[]>([{ key: 1, productId: '', quantity: 1 }]);
  readonly errors = signal<string[]>([]);
  readonly submitError = signal<string | null>(null);
  readonly busy = signal(false);
  private nextKey = 2;
  private idempotencyKey = crypto.randomUUID();
  private lastSignature = '';
  readonly estimate = computed(() => {
    const byId = new Map(this.products().map((p) => [p.id, p]));
    return this.lines().reduce((sum, l) => {
      const p = byId.get(l.productId);
      return p && Number.isInteger(l.quantity) && l.quantity > 0 ? sum + p.priceCents * l.quantity : sum;
    }, 0);
  });

  constructor() {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    this.loadError.set(null);
    try {
      const [customers, products] = await Promise.all([this.session.api.customers(), this.session.api.products()]);
      this.customers.set(customers);
      this.products.set(products);
    } catch (err) {
      this.loadError.set(this.i18n.t(errorKey(err)));
    } finally {
      this.loading.set(false);
    }
  }

  addLine(): void {
    this.lines.update((ls) => [...ls, { key: this.nextKey++, productId: '', quantity: 1 }]);
  }

  removeLine(key: number): void {
    this.lines.update((ls) => (ls.length > 1 ? ls.filter((l) => l.key !== key) : ls));
  }

  patchLine(key: number, patch: Partial<Omit<Line, 'key'>>): void {
    this.lines.update((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)));
  }

  lineTotal(line: Line): number {
    const p = this.products().find((x) => x.id === line.productId);
    return p && Number.isInteger(line.quantity) && line.quantity > 0 ? p.priceCents * line.quantity : 0;
  }

  onSubmit(event: Event): void {
    event.preventDefault();
    void this.submit();
  }

  async submit(): Promise<void> {
    if (this.busy()) return;
    const errors: string[] = [];
    if (!this.customerId()) errors.push(this.i18n.t('create.requiredCustomer'));
    const ls = this.lines();
    if (ls.some((l) => !l.productId)) errors.push(this.i18n.t('create.requiredProduct'));
    if (ls.some((l) => !Number.isInteger(l.quantity) || l.quantity < 1 || l.quantity > 100000)) errors.push(this.i18n.t('create.invalidQuantity'));
    this.errors.set(errors);
    this.submitError.set(null);
    if (errors.length) return;

    const items = ls.map((l) => ({ productId: l.productId, quantity: l.quantity }));
    const signature = JSON.stringify([this.customerId(), items]);
    if (signature !== this.lastSignature) {
      this.idempotencyKey = crypto.randomUUID();
      this.lastSignature = signature;
    }

    this.busy.set(true);
    try {
      const result = await this.session.api.createOrder(this.idempotencyKey, this.customerId(), items);
      const flash = result.created ? 'created' : 'duplicate';
      await this.router.navigate(['/orders', result.order.id], { state: { flash } });
    } catch (err) {
      this.submitError.set(this.i18n.t(errorKey(err)));
    } finally {
      this.busy.set(false);
    }
  }
}
