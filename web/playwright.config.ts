import { defineConfig, devices } from '@playwright/test';

// A interface é servida pelo compose (web, porta 4721) a partir de dist-web/. Rode ./build-web.sh antes.
const BASE = process.env['ORDERS_BASE_URL'] ?? 'http://127.0.0.1:4721/demos/orders-laravel/';

export default defineConfig({
  testDir: 'tests/e2e',
  timeout: 60_000,
  fullyParallel: true,
  workers: 4,
  reporter: [['list']],
  outputDir: 'test-results',
  use: { baseURL: BASE, trace: 'off', screenshot: 'off', video: 'off' },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
