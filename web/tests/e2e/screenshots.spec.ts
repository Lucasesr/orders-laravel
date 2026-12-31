import { test } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { APP_URL, loginAs } from './helpers';

// Capturas para revisão: escuro (navy-gold) e claro (ice-gold), desktop 1280 e 360 px.
const OUT = process.env['ORDERS_SHOTS_DIR'] ?? '../screenshots';
const PALETTE_IDS = ['navy-gold', 'ice-gold'] as const;
const VIEWPORTS = [
  { name: 'desktop', width: 1280, height: 900 },
  { name: 'mobile', width: 360, height: 780 },
] as const;
const VIEWS: [string, string][] = [
  ['login', '/login'],
  ['overview', '/overview'],
  ['orders', '/orders'],
  ['order-detail', '/orders/ord_036'],
  ['create', '/orders/new'],
  ['products', '/products'],
];

test.describe.configure({ mode: 'serial' });
for (const palette of PALETTE_IDS) {
  for (const vp of VIEWPORTS) {
    test(`capturas ${palette} ${vp.name}`, async ({ page }) => {
      mkdirSync(OUT, { recursive: true });
      await page.setViewportSize({ width: vp.width, height: vp.height });
      for (const [name, hash] of VIEWS) {
        if (name === 'login') {
          await page.goto(APP_URL(`?palette=${palette}`, '/login'));
        } else {
          if (name === 'overview') await loginAs(page, 'manager');
          await page.goto(APP_URL('', hash));
        }
        await page.waitForLoadState('networkidle');
        await page.screenshot({ path: `${OUT}/${palette}-${vp.name}-${name}.png`, fullPage: true });
      }
    });
  }
}
