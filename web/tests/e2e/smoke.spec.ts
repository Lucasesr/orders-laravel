import { expect, test } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { PALETTES } from '../../src/app/core/palettes';
import { APP_URL, loginAs, t, watchExternal, type Lang } from './helpers';

const BASE = process.env['ORDERS_BASE_URL'] ?? 'http://127.0.0.1:4721/demos/orders-laravel/';

test.describe('fluxos principais (português)', () => {
  test('aprovar um pedido pela fila', async ({ page }) => {
    await loginAs(page, 'manager');
    const first = page.locator('.queue > li').first();
    await expect(first).toBeVisible();
    await first.getByRole('button', { name: t('pt', 'overview.approve') }).click();
    await expect(page.getByText(t('pt', 'overview.decided'))).toBeVisible();
  });

  test('rejeitar com motivo pela fila', async ({ page }) => {
    await loginAs(page, 'manager');
    const item = page.locator('.queue > li').nth(1);
    await item.getByRole('button', { name: t('pt', 'overview.reject') }).click();
    const confirm = item.getByRole('button', { name: t('pt', 'overview.rejectConfirm') });
    await expect(confirm).toBeDisabled();
    await item.getByRole('textbox').fill('Cliente pediu outro modelo');
    await expect(confirm).toBeEnabled();
    await confirm.click();
    await expect(page.getByText(t('pt', 'overview.decided'))).toBeVisible();
  });

  test('estoque insuficiente aparece com a falta por item', async ({ page }) => {
    await loginAs(page, 'manager');
    await page.goto(APP_URL('', '/orders/ord_035'));
    await page.getByRole('button', { name: t('pt', 'detail.approve') }).click();
    await expect(page.getByText(t('pt', 'detail.insufficientTitle'))).toBeVisible();
    await expect(page.locator('.shortage li')).toContainText('SKU-1007');
  });

  test('vendedor cria pedido e vê o resultado', async ({ page }) => {
    await loginAs(page, 'seller');
    await page.goto(APP_URL('', '/orders/new'));
    await page.getByLabel(t('pt', 'create.customer')).selectOption({ index: 1 });
    await page.getByLabel(`${t('pt', 'create.product')} 1`).selectOption({ index: 1 });
    await page.getByLabel(t('pt', 'create.quantity')).first().fill('2');
    await page.getByRole('button', { name: t('pt', 'create.submit') }).click();
    await expect(page).toHaveURL(/#\/orders\/ord_/);
    await expect(page.getByText(/Pedido PED-\d+ criado\./)).toBeVisible();
  });

  test('recarregar rota interna mantém a tela', async ({ page }) => {
    await loginAs(page, 'manager');
    await page.goto(APP_URL('', '/orders/ord_036'));
    await page.reload();
    await expect(page.getByRole('heading', { name: 'PED-2036' })).toBeVisible();
    await page.goto(APP_URL('', '/products'));
    await page.reload();
    await expect(page.getByRole('heading', { name: t('pt', 'products.title') })).toBeVisible();
  });

  test('parâmetros de URL inválidos não quebram a lista', async ({ page }) => {
    await loginAs(page, 'seller');
    await page.goto(APP_URL('', '/orders?status=bogus&page=abc&q=%25'));
    await expect(page.getByRole('heading', { name: t('pt', 'orders.title') })).toBeVisible();
    // % é literal: nenhum pedido casa, então a tela diz isso em vez de quebrar.
    await expect(page.getByText(t('pt', 'orders.empty'))).toBeVisible();
    await page.goto(APP_URL('', '/orders?status=bogus&page=abc'));
    await expect(page.locator('.orders li').first()).toBeVisible();
  });

  test('pedido inexistente mostra aviso de dados reiniciados', async ({ page }) => {
    await loginAs(page, 'manager');
    await page.goto(APP_URL('', '/orders/ord_999999'));
    await expect(page.getByRole('heading', { name: t('pt', 'detail.notFound') })).toBeVisible();
  });
});

test.describe('idiomas em tempo de execução', () => {
  const cases: [Lang, string, string][] = [
    ['en', 'Sign in to the demo', 'Entrar na demonstração'],
    ['es', 'Entrar en la demostración', 'Entrar na demonstração'],
    ['pt', 'Entrar na demonstração', 'Sign in to the demo'],
  ];
  for (const [lang, expected, leaked] of cases) {
    test(`interface em ${lang} sem texto de outro idioma`, async ({ page }) => {
      await page.goto(APP_URL(`?lang=${lang}`, '/login'));
      await expect(page.getByRole('heading', { level: 1 })).toHaveText(expected);
      await expect(page.locator('html')).toHaveAttribute('lang', lang === 'pt' ? 'pt-BR' : lang);
      await expect(page.locator('body')).not.toContainText(leaked);
    });
  }

  test('troca de idioma sem recarregar e sem resto em português', async ({ page }) => {
    await loginAs(page, 'manager');
    await page.getByRole('button', { name: 'EN' }).click();
    await expect(page.getByRole('heading', { name: 'Approval queue' })).toBeVisible();
    await expect(page.locator('body')).not.toContainText(t('pt', 'nav.overview'));
    await page.getByRole('button', { name: 'ES' }).click();
    await expect(page.getByRole('heading', { name: t('es', 'overview.title') })).toBeVisible();
    await expect(page.locator('body')).not.toContainText(t('pt', 'overview.title'));
  });
});

test.describe('360 px sem rolagem horizontal', () => {
  test.use({ viewport: { width: 360, height: 740 } });
  for (const hash of ['/login', '/overview', '/orders', '/orders/ord_036', '/orders/new', '/products']) {
    test(`rota ${hash}`, async ({ page }) => {
      if (hash === '/login') {
        await page.goto(APP_URL('', '/login'));
      } else {
        await loginAs(page, 'manager');
        await page.goto(APP_URL('', hash));
      }
      await expect(page.locator('h1').first()).toBeVisible();
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect(overflow).toBeLessThanOrEqual(0);
    });
  }
});

test.describe('acessibilidade (axe) nas 9 paletas', () => {
  for (const palette of PALETTES) {
    test(`paleta ${palette.id}`, async ({ page }) => {
      await page.goto(APP_URL(`?palette=${palette.id}`, '/login'));
      let results = await new AxeBuilder({ page }).analyze();
      expect(results.violations.map((v) => `${v.id}: ${v.help}`)).toEqual([]);

      await page.getByRole('button', { name: new RegExp(`^${t('pt', 'login.asManager')}`) }).click();
      await page.waitForURL(/#\/overview/);
      await expect(page.locator('h1').first()).toBeVisible();
      results = await new AxeBuilder({ page }).analyze();
      expect(results.violations.map((v) => `${v.id}: ${v.help}`)).toEqual([]);
    });
  }
});

test('nenhuma requisição sai da origem da demonstração', async ({ page }) => {
  const external = watchExternal(page, BASE);
  await loginAs(page, 'manager');
  await page.goto(APP_URL('', '/orders'));
  await expect(page.locator('.orders li').first()).toBeVisible();
  expect(external).toEqual([]);
});

test.describe('links para o portfólio no rodapé', () => {
  const cases: [Lang, string, string][] = [
    ['pt', '/', '/#contact'],
    ['en', '/en/', '/en/#contact'],
    ['es', '/en/', '/en/#contact'],
  ];
  for (const [lang, home, contact] of cases) {
    test(`${lang}: voltar leva a ${home} e o contato a ${contact}`, async ({ page }) => {
      await page.goto(APP_URL(`?lang=${lang}`, '/login'));
      await expect(page.locator('.foot a.home').first()).toHaveAttribute('href', home);
      await expect(page.locator('.foot a.contact')).toHaveText(t(lang, 'app.wantLikeThis'));
      await expect(page.locator('.foot a.contact')).toHaveAttribute('href', contact);
    });
  }

  test('360 px: contato com alvo de 44 px e sem rolagem horizontal', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 780 });
    await page.goto(APP_URL('?lang=pt', '/login'));
    const box = await page.locator('.foot a.contact').boundingBox();
    expect(box && box.height >= 44).toBe(true);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(360);
  });
});
