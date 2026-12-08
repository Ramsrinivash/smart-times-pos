import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: './tests',
  timeout: 45000,
  use: {
    headless: true,
    viewport: { width: 1366, height: 900 },
  },
});
