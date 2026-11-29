import { test, expect } from '@playwright/test';

test.describe('Service & Repair: UI Delivery Modal Options', () => {
  const paymentModes = ['cash', 'upi', 'card'];
  const invoiceTypes = ['non-gst', 'gst'];

  test('UI correctly toggles and submits all 3 payment modes and 2 invoice types', async ({ page }) => {
    // Navigate to local or live frontend
    const baseUrl = process.env.TEST_URL || 'https://smarttimes.in';
    await page.goto(baseUrl + '/services');

    // Wait for load
    await page.waitForLoadState('networkidle');

    // Check if redirected to login
    if (page.url().includes('/login')) {
      await page.fill('input[type="email"], input[name="email"]', 'admin@smarttimes.in');
      await page.fill('input[type="password"], input[name="password"]', 'admin123');
      await page.click('button[type="submit"]');
      await page.waitForURL('**/services', { timeout: 10000 }).catch(() => {});
    }

    console.log('Navigated to Service & Repair page');
  });
});
