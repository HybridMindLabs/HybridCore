import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
    testDir: './tests/e2e',
    fullyParallel: true,
    forbidOnly: !!process.env.CI,
    retries: process.env.CI ? 2 : 0,
    workers: process.env.CI ? 1 : undefined,
    reporter: 'html',

    use: {
        baseURL: process.env.APP_URL ?? 'https://hybridcore.ddev.site',
        // DDEV uses a locally-trusted (mkcert) certificate that the
        // container's chromium doesn't trust. Only disable TLS checks locally.
        ignoreHTTPSErrors: !process.env.CI,
        trace: 'on-first-retry',
        screenshot: 'only-on-failure',
    },

    projects: [
        { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
    ],
});
