import { defineConfig, devices } from '@playwright/test';

const baseURL = 'http://127.0.0.1:9420';

export default defineConfig( {
	testDir: './tests/e2e',
	forbidOnly: !! process.env.CI,
	workers: 1,
	timeout: 75_000,
	expect: { timeout: 10_000 },
	reporter: [ [ 'list' ], [ 'html', { open: 'never' } ] ],
	use: {
		...devices[ 'Desktop Chrome' ],
		baseURL,
		actionTimeout: 15_000,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	webServer: {
		command: 'npm run test:e2e:serve',
		wait: { stdout: /Ready! WordPress is running/ },
		timeout: 180_000,
	},
} );
