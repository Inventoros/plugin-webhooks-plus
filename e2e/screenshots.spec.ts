import { expect, test, type Page } from '@playwright/test';
import { execSync } from 'child_process';
import { fileURLToPath } from 'url';
import path from 'path';

/**
 * README screenshots. Only runs with SCREENSHOTS=1 (see playwright.config.ts).
 */
test.skip(!process.env.SCREENSHOTS, 'set SCREENSHOTS=1 to refresh the README screenshots');

const out = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'docs', 'screenshots');
let ids: Record<string, number>;

test.beforeAll(() => {
    const php = process.env.PHP_BINARY || 'php';
    const output = execSync(`"${php}" plugins/webhooks-plus/e2e/seed.php`, { cwd: process.cwd(), encoding: 'utf8' });
    ids = JSON.parse(output.slice(output.indexOf('{')));
});

async function signIn(page: Page) {
    await page.goto('/login', { waitUntil: 'networkidle' });
    await page.locator('#email').fill('e2e-test@inventoros.test');
    await page.locator('#password').fill('E2ETestPassword123!');
    await page.keyboard.press('Enter');
    await page.waitForURL('**/dashboard');
}

// Grow the viewport to the page height instead of a full-page capture, so
// the app's fixed sidebar and header are drawn once, not mid-page.
async function shot(page: Page, name: string, project: string) {
    const size = page.viewportSize() ?? { width: 1360, height: 900 };
    const height = await page.evaluate(() => document.documentElement.scrollHeight);
    await page.setViewportSize({ width: size.width, height: Math.max(size.height, height) });
    await page.waitForTimeout(200);
    await page.screenshot({ path: path.join(out, `${name}${project === 'handheld' ? '-mobile' : ''}.png`) });
    await page.setViewportSize(size);
}

test('webhooks-plus screenshots', async ({ page }, info) => {
    const project = info.project.name;
    await signIn(page);

    await page.goto('/p/webhooks-plus?window=168', { waitUntil: 'networkidle' });
    await expect(page.getByText('ERP order sync')).toBeVisible();
    await shot(page, 'dashboard', project);

    if (project === 'handheld') {
        await page.goto(`/p/webhooks-plus/endpoints/${ids.relay}`, { waitUntil: 'networkidle' });
        await shot(page, 'endpoint', project);
        return;
    }

    await page.goto(`/p/webhooks-plus/endpoints/${ids.relay}?window=168`, { waitUntil: 'networkidle' });
    await shot(page, 'endpoint', project);

    await page.goto(`/p/webhooks-plus/endpoints/${ids.legacy}?window=168`, { waitUntil: 'networkidle' });
    await shot(page, 'endpoint-paused', project);

    await page.goto(`/p/webhooks-plus/endpoints/${ids.erp}/configure`, { waitUntil: 'networkidle' });
    await page.getByRole('button', { name: 'Preview' }).last().click();
    await expect(page.getByText('Would be sent').or(page.getByText('Would be skipped by the filters'))).toBeVisible();
    await shot(page, 'configure', project);

    await page.goto(`/p/webhooks-plus/deliveries/${ids.delivery}`, { waitUntil: 'networkidle' });
    await shot(page, 'delivery', project);

    await page.goto('/p/webhooks-plus/settings', { waitUntil: 'networkidle' });
    await shot(page, 'settings', project);
});
