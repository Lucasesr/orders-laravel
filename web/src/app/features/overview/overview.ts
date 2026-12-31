import { Component, computed, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { ApiProblem } from '../../core/api/problem';
import type { Order, Product, Summary } from '../../core/api/models';
import { coverage, isCovered, type CoverageLine } from '../../core/coverage';
import { Decisions } from '../../core/decisions';
import { errorKey } from '../../core/errors';
import { I18n } from '../../core/i18n/i18n';
import { Session } from '../../core/session';

const QUEUE_LIMIT = 100;

interface QueueItem {
  order: Order;
  lines: CoverageLine[];
  covered: boolean;
}

/** Tela inicial do gerente: a fila de decisão, com o que é preciso para decidir em cada linha. */
@Component({
  selector: 'app-overview',
  imports: [RouterLink],
  templateUrl: './overview.html',
})
export class OverviewPage {
  readonly i18n = inject(I18n);
  readonly session = inject(Session);
  private readonly decisions = inject(Decisions);
  readonly loading = signal(true);
  readonly loadError = signal<string | null>(null);
  readonly queue = signal<QueueItem[]>([]);
  readonly total = signal(0);
  readonly summary = signal<Summary | null>(null);
  readonly busy = signal<string | null>(null);
  readonly rejecting = signal<string | null>(null);
  readonly drafts = signal<Record<string, string>>({});
  readonly itemError = signal<Record<string, string>>({});
  readonly notice = signal<string | null>(null);
  readonly truncated = computed(() => this.total() > this.queue().length);
  readonly pendingTotal = computed(() => this.summary()?.pendingTotalCents ?? 0);

  constructor() {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    this.loadError.set(null);
    try {
      const [page, products, summary] = await Promise.all([
        this.session.api.listOrders({ status: 'pending_approval', page: 1, perPage: QUEUE_LIMIT }),
        this.session.api.products(),
        this.session.api.summary(),
      ]);
      this.queue.set(this.toQueue(page.data, products));
      this.total.set(page.meta.total);
      this.summary.set(summary);
      this.products.set(products);
    } catch (err) {
      this.loadError.set(this.i18n.t(errorKey(err)));
    } finally {
      this.loading.set(false);
    }
  }

  readonly products = signal<Product[]>([]);

  private toQueue(orders: Order[], products: Product[]): QueueItem[] {
    return [...orders]
      .sort((a, b) => a.createdAt.localeCompare(b.createdAt) || a.id.localeCompare(b.id))
      .map((order) => {
        const lines = coverage(order, products);
        return { order, lines, covered: isCovered(lines) };
      });
  }

  draft(id: string): string {
    return this.drafts()[id] ?? '';
  }

  setDraft(id: string, value: string): void {
    this.drafts.update((d) => ({ ...d, [id]: value }));
  }

  openReject(id: string): void {
    this.rejecting.set(id);
  }

  cancelReject(id: string): void {
    if (this.rejecting() === id) this.rejecting.set(null);
  }

  canReject(id: string): boolean {
    const length = this.draft(id).trim().length;
    return length >= 3 && length <= 500;
  }

  async approve(item: QueueItem): Promise<void> {
    await this.decide(item.order.id, 'approve', () => this.session.api.approve(item.order.id, this.decisions.actionFor(item.order.id, 'approve')));
  }

  async reject(item: QueueItem): Promise<void> {
    const note = this.draft(item.order.id).trim();
    if (!this.canReject(item.order.id)) return;
    await this.decide(item.order.id, 'reject', () =>
      this.session.api.reject(item.order.id, this.decisions.actionFor(item.order.id, 'reject'), note),
    );
  }

  private async decide(id: string, kind: 'approve' | 'reject', call: () => Promise<Order>): Promise<void> {
    if (this.busy()) return;
    this.busy.set(id);
    this.clearItemError(id);
    try {
      await call();
      this.decisions.settled(id, kind);
      this.notice.set(this.i18n.t('overview.decided'));
      this.rejecting.set(null);
      await this.load();
    } catch (err) {
      const code = err instanceof ApiProblem ? err.code : null;
      // Falha de rede mantém o actionId: reenviar não duplica o efeito.
      if (code !== 'network_error' && code !== 'insufficient_stock') this.decisions.settled(id, kind);
      this.setItemError(id, this.i18n.t(errorKey(err)));
      if (code === 'insufficient_stock' || code === 'invalid_transition') await this.load();
      if (code === 'insufficient_stock') this.setItemError(id, this.i18n.t('overview.stockFailed'));
    } finally {
      this.busy.set(null);
    }
  }

  itemErrorFor(id: string): string | null {
    return this.itemError()[id] ?? null;
  }

  private setItemError(id: string, message: string): void {
    this.itemError.update((e) => ({ ...e, [id]: message }));
  }

  private clearItemError(id: string): void {
    this.itemError.update((e) => {
      const next = { ...e };
      delete next[id];
      return next;
    });
  }
}
