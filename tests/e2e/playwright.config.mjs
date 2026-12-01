// Rendered checks on Twenty Twenty-Five in wp-env. The CI job starts wp-env,
// runs tests/e2e/seed.php and passes its output in SWI_E2E_FIXTURE.
import { defineConfig, devices } from '@playwright/test';

export default defineConfig( {
	testDir: '.',
	testMatch: '*.spec.mjs',
	forbidOnly: !! process.env.CI,
	retries: 0,
	reporter: [ [ 'list' ], [ 'html', { open: 'never', outputFolder: 'playwright-report' } ] ],
	outputDir: 'test-results',
	use: {
		baseURL: process.env.WP_BASE_URL || 'http://localhost:8888',
		trace: 'retain-on-failure',
	},
	projects: [ { name: 'chromium', use: { ...devices[ 'Desktop Chrome' ] } } ],
} );
