import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { toSignal } from '@angular/core/rxjs-interop';
import { map } from 'rxjs';
import type { Product } from '../../core/api/models';
import { errorKey } from '../../core/errors';
import { I18n } from '../../core/i18n/i18n';
import { Session } from '../../core/session';

@Component({
  selector: 'app-products',
  templateUrl: './products.html',
})
export class ProductsPage {
  readonly i18n = inject(I18n);
  readonly session = inject(Session);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly query = toSignal(this.route.queryParamMap.pipe(map((p) => p.get('q') ?? '')), { initialValue: '' });
  readonly search = computed(() => this.query().trim().slice(0, 100));
  readonly loading = signal(true);
  readonly error = signal<string | null>(null);
  readonly products = signal<Product[]>([]);
  private seq = 0;

  constructor() {
    effect(() => {
      const term = this.search();
      untracked(() => void this.load(term));
    });
  }

  async load(term: string): Promise<void> {
    const mine = ++this.seq;
    this.loading.set(true);
    this.error.set(null);
    try {
      const list = await this.session.api.products(term || undefined);
      if (mine === this.seq) this.products.set(list);
    } catch (err) {
      if (mine === this.seq) this.error.set(this.i18n.t(errorKey(err)));
    } finally {
      if (mine === this.seq) this.loading.set(false);
    }
  }

  setSearch(value: string): void {
    void this.router.navigate([], { relativeTo: this.route, queryParams: { q: value.trim() || null }, queryParamsHandling: 'merge', replaceUrl: true });
  }
}
