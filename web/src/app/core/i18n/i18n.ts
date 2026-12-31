import { Injectable, computed, signal } from '@angular/core';
import { en, es, pt, type MessageKey, type Messages } from './messages';

export type Lang = 'pt' | 'en' | 'es';
export const LANGS: readonly Lang[] = ['pt', 'en', 'es'];
const DICTS: Record<Lang, Messages> = { pt, en, es };
const LOCALES: Record<Lang, string> = { pt: 'pt-BR', en: 'en', es: 'es' };
const STORAGE_KEY = 'portfolio:lang';
const PORTFOLIO_HOME: Record<Lang, string> = { pt: '/', en: '/en/', es: '/en/' };
const PORTFOLIO_CONTACT: Record<Lang, string> = { pt: '/#contact', en: '/en/#contact', es: '/en/#contact' };

/** Idioma em tempo de execução. Textos, datas, números e moeda seguem a mesma escolha. */
@Injectable({ providedIn: 'root' })
export class I18n {
  readonly lang = signal<Lang>(readInitialLang());
  readonly locale = computed(() => LOCALES[this.lang()]);
  readonly portfolioHome = computed(() => PORTFOLIO_HOME[this.lang()]);
  readonly portfolioContact = computed(() => PORTFOLIO_CONTACT[this.lang()]);

  constructor() {
    this.apply(this.lang());
  }

  setLang(lang: Lang): void {
    this.lang.set(lang);
    try {
      localStorage.setItem(STORAGE_KEY, lang);
    } catch {
      // modo privado sem armazenamento: a escolha vale só nesta página
    }
    this.apply(lang);
  }

  t = (key: MessageKey, params?: Record<string, string | number>): string => {
    const template = DICTS[this.lang()][key];
    return params ? template.replace(/\{(\w+)\}/g, (_, name: string) => String(params[name] ?? '')) : template;
  };

  money(cents: number): string {
    return new Intl.NumberFormat(this.locale(), { style: 'currency', currency: 'BRL' }).format(cents / 100);
  }

  number(value: number): string {
    return new Intl.NumberFormat(this.locale()).format(value);
  }

  dateTime(iso: string): string {
    return new Intl.DateTimeFormat(this.locale(), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso));
  }

  date(iso: string): string {
    return new Intl.DateTimeFormat(this.locale(), { dateStyle: 'medium' }).format(new Date(iso));
  }

  private apply(lang: Lang): void {
    document.documentElement.lang = LOCALES[lang];
    document.title = `${DICTS[lang]['app.name']} · ${DICTS[lang]['app.notice'].split(' · ')[0]}`;
  }
}

function readInitialLang(): Lang {
  const fromHtml = document.documentElement.lang;
  const candidate = (() => {
    try {
      return localStorage.getItem(STORAGE_KEY);
    } catch {
      return null;
    }
  })();
  if (isLang(candidate)) return candidate;
  if (fromHtml.startsWith('en')) return 'en';
  if (fromHtml.startsWith('es')) return 'es';
  return 'pt';
}

function isLang(value: unknown): value is Lang {
  return value === 'pt' || value === 'en' || value === 'es';
}
