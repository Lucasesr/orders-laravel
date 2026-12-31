import { Component, computed, effect, inject } from '@angular/core';
import { NavigationEnd, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { filter } from 'rxjs';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { I18n, LANGS, type Lang } from './core/i18n/i18n';
import { Session } from './core/session';
import { DEFAULT_PALETTE, PALETTES } from './core/palettes';

@Component({
  selector: 'app-root',
  imports: [RouterOutlet, RouterLink, RouterLinkActive],
  templateUrl: './app.html',
})
export class App {
  readonly i18n = inject(I18n);
  readonly session = inject(Session);
  readonly langs = LANGS;
  readonly palettes = PALETTES;
  readonly palette = document.documentElement.dataset['palette'] ?? DEFAULT_PALETTE;
  readonly paletteLabel = computed(() => this.i18n.t('app.palette'));
  readonly showNav = computed(() => this.session.user() !== null);
  private readonly router = inject(Router);

  constructor() {
    // Sessão que termina no meio do uso (token vencido ou saída) volta para o login.
    let signedIn = false;
    effect(() => {
      const now = this.session.user() !== null;
      if (signedIn && !now) void this.router.navigateByUrl('/login');
      signedIn = now;
    });
    // Ao trocar de rota, o foco vai para o conteúdo: leitor de tela anuncia a tela nova.
    this.router.events
      .pipe(filter((e) => e instanceof NavigationEnd), takeUntilDestroyed())
      .subscribe(() => document.getElementById('main')?.focus({ preventScroll: true }));
  }

  setLang(lang: Lang): void {
    this.i18n.setLang(lang);
  }

  setPalette(id: string): void {
    document.documentElement.dataset['palette'] = id;
    try {
      localStorage.setItem('portfolio:palette', id);
    } catch {
      // sem armazenamento: vale até recarregar
    }
  }

  logout(): void {
    void this.session.logout();
  }
}
