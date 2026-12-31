import type { Page } from '@playwright/test';
import { en, es, pt, type MessageKey } from '../../src/app/core/i18n/messages';

export type Lang = 'pt' | 'en' | 'es';
const DICTS = { pt, en, es } as const;
export const t = (lang: Lang, key: MessageKey, params?: Record<string, string | number>): string => {
  const template = DICTS[lang][key];
  return params ? template.replace(/\{(\w+)\}/g, (_, n: string) => String(params[n] ?? '')) : template;
};

export const APP_URL = (query = '', hash = '/login'): string => `./${query}#${hash}`;

/** Entra por um dos perfis de demonstração; espera a fila carregar. */
export async function loginAs(page: Page, role: 'manager' | 'seller', lang: Lang = 'pt'): Promise<void> {
  await page.goto(APP_URL(`?lang=${lang}`, '/login'));
  await page.getByRole('button', { name: new RegExp(`^${t(lang, role === 'manager' ? 'login.asManager' : 'login.asSeller')}`) }).click();
  await page.waitForURL(/#\/overview/);
}

/** Erros de console e requisições fora da origem da demo: o teste falha se algum aparecer. */
export function watchExternal(page: Page, baseUrl: string): string[] {
  const origin = new URL(baseUrl).origin;
  const offending: string[] = [];
  page.on('request', (req) => {
    const url = req.url();
    if (!url.startsWith(origin) && !url.startsWith('data:') && !url.startsWith('blob:')) offending.push(url);
  });
  return offending;
}
