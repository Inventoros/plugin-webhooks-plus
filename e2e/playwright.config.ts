import { defineConfig, devices } from '@playwright/test';
import { fileURLToPath } from 'url';
import path from 'path';

/**
 * README screenshots of the Webhooks+ pages. Run from the Inventoros root,
 * with the plugin installed at plugins/webhooks-plus and activated, the E2E
 * seeder run and the app served:
 *
 *     php artisan db:seed --class=E2ETestSeeder --force
 *     php artisan plugin:activate webhooks-plus
 *     php artisan serve --port=8000 &
 *     SCREENSHOTS=1 APP_URL=http://127.0.0.1:8000 npx playwright test -c plugins/webhooks-plus/e2e/playwright.config.ts
 *
 * The spec reseeds its own data (e2e/seed.php). Nothing is sent to any
 * webhook: the seed writes made-up delivery history.
 */
const here = path.dirname(fileURLToPath(import.meta.url));

export default defineConfig({
    testDir: here,
    testMatch: /.*\.spec\.ts/,
    fullyParallel: false,
    workers: 1,
    reporter: [['list']],
    timeout: 90000,
    expect: { timeout: 10000 },
    outputDir: path.join(here, 'test-results'),
    use: {
        baseURL: process.env.APP_URL || 'http://127.0.0.1:8000',
        trace: 'retain-on-failure',
    },
    projects: [
        {
            name: 'desktop',
            use: { ...devices['Desktop Chrome'], viewport: { width: 1360, height: 900 } },
        },
        {
            name: 'handheld',
            use: { ...devices['Desktop Chrome'], viewport: { width: 375, height: 812 }, hasTouch: true, isMobile: true },
        },
    ],
});
