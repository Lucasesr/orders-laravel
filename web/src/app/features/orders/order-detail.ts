import { Component, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { RouterLink } from '@angular/router';
import { ApiProblem } from '../../core/api/problem';
import type { Order, OrderEvent, Product } from '../../core/api/models';
import { coverage, isCovered, type CoverageLine } from '../../core/coverage';
import { Decisions } from '../../core/decisions';
import { errorKey } from '../../core/errors';
import { I18n } from '../../core/i18n/i18n';
import { Session } from '../../core/session';
import { StatusBadge } from '../../shared/status';

@Component({
  selector: 'app-order-detail',
  imports: [RouterLink, StatusBadge],
  templateUrl: './order-detail.html',
})
export class OrderDetailPage {
  readonly id = input.required<string>();
  readonly i18n = inject(I18n);
  readonly session = inject(Session);
  private readonly decisions = inject(Decisions);
  readonly order = signal<Order | null>(null);
  readonly loading = signal(true);
  readonly notFound = signal(false);
  readonly error = signal<string | null>(null);
  readonly products = signal<Product[]>([]);
  readonly busy = signal<'approve' | 'reject' | null>(null);
  readonly decisionError = signal<string | null>(null);
  readonly shortLines = signal<CoverageLine[]>([]);
  readonly rejectOpen = signal(false);
  readonly reason = signal('');
  readonly flash = signal<string | null>(history.state?.['flash'] ?? null);
  readonly lines = computed(() => (this.order() ? coverage(this.order()!, this.products()) : []));
  readonly covered = computed(() => isCovered(this.lines()));
  readonly canDecide = computed(() => this.session.isManager() && this.order()?.status === 'pending_approval');
  readonly validReason = computed(() => this.reason().trim().length >= 3 && this.reason().trim().length <= 500);
  readonly timeline = computed<OrderEvent[]>(() => this.order()?.events ?? []);
  private seq = 0;

  constructor() {
    // Ao trocar de pedido, tudo que era do pedido anterior é descartado (rascunho, erro, lista de falta).
    effect(() => {
      const id = this.id();
      untracked(() => {
        this.reason.set('');
        this.rejectOpen.set(false);
        this.decisionError.set(null);
        this.shortLines.set([]);
        void this.load(id);
      });
    });
  }

  async load(id: string): Promise<void> {
    const mine = ++this.seq;
    this.loading.set(true);
    this.error.set(null);
    try {
      const [order, products] = await Promise.all([this.session.api.getOrder(id), this.session.api.products()]);
      if (mine !== this.seq) return;
      this.order.set(order);
      this.products.set(products);
      this.notFound.set(false);
    } catch (err) {
      if (mine !== this.seq) return;
      if (err instanceof ApiProblem && err.code === 'not_found') this.notFound.set(true);
      else this.error.set(this.i18n.t(errorKey(err)));
    } finally {
      if (mine === this.seq) this.loading.set(false);
    }
  }

  async approve(): Promise<void> {
    const order = this.order();
    if (!order || this.busy()) return;
    this.busy.set('approve');
    this.decisionError.set(null);
    try {
      const updated = await this.session.api.approve(order.id, this.decisions.actionFor(order.id, 'approve'));
      this.decisions.settled(order.id, 'approve');
      this.order.set(updated);
      this.shortLines.set([]);
      this.products.set(await this.session.api.products());
    } catch (err) {
      this.handleDecisionError(err, order.id, 'approve');
    } finally {
      this.busy.set(null);
    }
  }

  async reject(): Promise<void> {
    const order = this.order();
    if (!order || this.busy() || !this.validReason()) return;
    this.busy.set('reject');
    this.decisionError.set(null);
    try {
      const updated = await this.session.api.reject(order.id, this.decisions.actionFor(order.id, 'reject'), this.reason().trim());
      this.decisions.settled(order.id, 'reject');
      this.order.set(updated);
      this.rejectOpen.set(false);
      this.reason.set('');
    } catch (err) {
      this.handleDecisionError(err, order.id, 'reject');
    } finally {
      this.busy.set(null);
    }
  }

  private async handleDecisionError(err: unknown, orderId: string, kind: 'approve' | 'reject'): Promise<void> {
    const code = err instanceof ApiProblem ? err.code : null;
    // Só falta de rede mantém o actionId: insufficient_stock não consome o actionId no servidor.
    if (code !== 'network_error' && code !== 'insufficient_stock') this.decisions.settled(orderId, kind);
    if (code === 'insufficient_stock') {
      this.products.set(await this.session.api.products());
      this.shortLines.set(this.lines().filter((l) => l.short > 0));
    }
    if (code === 'invalid_transition' || code === 'action_id_conflict') {
      await this.load(orderId);
    }
    this.decisionError.set(this.i18n.t(errorKey(err)));
  }

  eventText(e: OrderEvent): string {
    const actor = e.actor ?? this.i18n.t('event.system');
    switch (e.type) {
      case 'created':
        return this.i18n.t('event.created', { actor });
      case 'approved':
        return this.i18n.t('event.approved', { actor });
      case 'rejected':
        return this.i18n.t('event.rejected', { actor });
      case 'processing':
        return this.i18n.t('event.processing');
      case 'shipped':
        return this.i18n.t('event.shipped');
    }
  }

  setReason(value: string): void {
    this.reason.set(value.slice(0, 500));
  }
}
