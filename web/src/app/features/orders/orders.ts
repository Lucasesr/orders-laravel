import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { toSignal } from '@angular/core/rxjs-interop';
import type { Order, OrderStatus, Page } from '../../core/api/models';
import { ORDER_STATUSES } from '../../core/api/models';
import { errorKey, isStatusParam, pageParam } from '../../core/errors';
import { I18n } from '../../core/i18n/i18n';
import { Session } from '../../core/session';
import { StatusBadge } from '../../shared/status';

const PER_PAGE = 20;

/** Lista com filtros e página na URL. Parâmetros inválidos são ignorados, nunca quebram a tela. */
@Component({
  selector: 'app-orders',
  imports: [RouterLink, StatusBadge],
  templateUrl: './orders.html',
})
export class OrdersPage {
  readonly i18n = inject(I18n);
  readonly session = inject(Session);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  readonly statuses = ORDER_STATUSES;
  statusLabel = (s: OrderStatus): string => this.i18n.t(`status.${s}`);
  readonly params = toSignal(this.route.queryParamMap, { requireSync: true });
  readonly status = computed<OrderStatus | undefined>(() => {
    const value = this.params().get('status');
    return isStatusParam(value) ? value : undefined;
  });
  readonly search = computed(() => (this.params().get('q') ?? '').trim().slice(0, 100));
  readonly page = computed(() => pageParam(this.params().get('page')));
  readonly loading = signal(true);
  readonly error = signal<string | null>(null);
  readonly result = signal<Page<Order> | null>(null);
  readonly pages = computed(() => Math.max(1, Math.ceil((this.result()?.meta.total ?? 0) / PER_PAGE)));
  readonly from = computed(() => (this.result()?.meta.total ? (this.page() - 1) * PER_PAGE + 1 : 0));
  readonly to = computed(() => Math.min(this.page() * PER_PAGE, this.result()?.meta.total ?? 0));
  readonly mock = this.session.mode === 'mock';
  private seq = 0;

  constructor() {
    effect(() => {
      const query = { status: this.status(), search: this.search(), page: this.page() };
      untracked(() => void this.load(query));
    });
  }

  async load(query: { status?: OrderStatus; search: string; page: number }): Promise<void> {
    const mine = ++this.seq;
    this.loading.set(true);
    this.error.set(null);
    try {
      const page = await this.session.api.listOrders({
        status: query.status,
        search: query.search || undefined,
        page: query.page,
        perPage: PER_PAGE,
      });
      if (mine !== this.seq) return; // resposta antiga não sobrescreve a atual
      this.result.set(page);
      // Página além do fim: volta para a última existente, sem erro.
      if (page.data.length === 0 && page.meta.total > 0 && query.page > 1) {
        await this.go(Math.ceil(page.meta.total / PER_PAGE));
      }
    } catch (err) {
      if (mine === this.seq) this.error.set(this.i18n.t(errorKey(err)));
    } finally {
      if (mine === this.seq) this.loading.set(false);
    }
  }

  setStatus(value: string): void {
    void this.navigate({ status: isStatusParam(value) ? value : null, page: null });
  }

  setSearch(value: string): void {
    void this.navigate({ q: value.trim() || null, page: null });
  }

  go(page: number): Promise<boolean> {
    return this.navigate({ page: page > 1 ? String(page) : null });
  }

  private navigate(params: Record<string, string | null>): Promise<boolean> {
    return this.router.navigate([], { relativeTo: this.route, queryParams: params, queryParamsHandling: 'merge', replaceUrl: true });
  }
}
