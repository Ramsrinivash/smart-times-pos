import { test, expect } from '@playwright/test';
import http from 'http';
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const distDir = path.resolve(__dirname, '../dist');

const mimeTypes = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'application/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.json': 'application/json',
};

let server;
let baseUrl;

test.beforeAll(async () => {
  server = http.createServer((req, res) => {
    const reqPath = (req.url || '/').split('?')[0];
    let filePath = path.join(distDir, reqPath === '/' ? 'index.html' : reqPath);
    if (!fs.existsSync(filePath) || fs.statSync(filePath).isDirectory()) {
      filePath = path.join(distDir, 'index.html');
    }
    const ext = path.extname(filePath);
    res.writeHead(200, { 'Content-Type': mimeTypes[ext] || 'application/octet-stream' });
    fs.createReadStream(filePath).pipe(res);
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  const addr = server.address();
  baseUrl = `http://127.0.0.1:${addr.port}`;
});

test.afterAll(async () => {
  if (server) {
    await new Promise((resolve) => server.close(resolve));
  }
});

test.describe('Service & Repair: Multi-Watch Single Job Card Flow', () => {
  test('creates 1 shared Job Card for 2 watches, prints both, tracks together with independent ready/delivery actions, and separates next visit', async ({ page }) => {
    // Stateful mock API simulating exact Laravel backend behavior for ServiceController + Customers + Settings
    const customers = [
      { id: 1, name: 'Suresh Ram', phone: '7502325000', points_balance: 0, outstanding_dues: 0 }
    ];
    const serviceJobs = [];
    const sales = [];
    let jcCounter = 0;
    let invoiceCounter = 0;

    await page.addInitScript(() => {
      localStorage.setItem('watch_auth_token', 'playwright-test-token');
      localStorage.setItem('watch_auth_user', JSON.stringify({
        id: 1,
        name: 'Admin Tester',
        email: 'admin@smarttimes.in',
        role: 'admin'
      }));
    });

    await page.route('**/api/**', async (route) => {
      const url = route.request().url();
      const method = route.request().method();

      if (url.includes('/api/health')) {
        return route.fulfill({ json: { status: 'ok' } });
      }
      if (url.includes('/api/settings')) {
        return route.fulfill({
          json: {
            store_name: 'Smart Times',
            address: '108, Pennagaram Main Road, DHARMAPURI - 636 701.',
            phone: '97512 85945, 86672 88021',
            gst_invoice_prefix: 'ST-GST',
            nongst_invoice_prefix: 'ST-RETL',
            job_card_prefix: 'JC',
            loyalty_earn_rate: 1
          }
        });
      }
      if (url.includes('/api/customers/') && url.includes('/history')) {
        return route.fulfill({ json: [] });
      }
      if (url.includes('/api/customers') && method === 'GET') {
        return route.fulfill({ json: customers });
      }
      if (url.includes('/api/customers') && method === 'POST') {
        const body = route.request().postDataJSON();
        const existing = customers.find(c => c.phone === body.phone);
        if (existing) return route.fulfill({ json: { customer: existing } });
        const created = { id: customers.length + 1, ...body, points_balance: 0, outstanding_dues: 0 };
        customers.push(created);
        return route.fulfill({ status: 201, json: { customer: created } });
      }
      if (url.includes('/api/inventory')) {
        return route.fulfill({ json: [] });
      }
      if (url.includes('/api/services/bill') && method === 'POST') {
        const body = route.request().postDataJSON();
        const job = serviceJobs.find(j => j.id === body.job_id);
        invoiceCounter += 1;
        const prefix = body.invoice_type === 'gst' ? 'ST-GST' : 'ST-RETL';
        const invoiceId = `${prefix}-${String(invoiceCounter).padStart(4, '0')}`;
        job.status = 'delivered';
        job.actual_cost = Number(body.actual_cost);
        job.billing_invoice_id = invoiceId;
        const sale = {
          id: invoiceId,
          customer_id: job.customer_id,
          customer: job.customer,
          invoice_type: body.invoice_type || 'non-gst',
          invoice_date: '2026-12-08',
          subtotal: Number(body.actual_cost),
          net_amount: Number(body.actual_cost),
          gst_amount: body.invoice_type === 'gst' ? Math.round((body.actual_cost - body.actual_cost / 1.18) * 100) / 100 : 0,
          payment_mode: body.payment_mode || 'cash',
          items: [{
            watch_id: `SVC-${job.id}`,
            watch: {
              brand: job.watch_details?.brand || 'Watch',
              model: job.watch_details?.model || '',
              hsn_code: '998729'
            },
            price_sold: Number(body.actual_cost),
            gst_rate: body.invoice_type === 'gst' ? 18 : 0
          }]
        };
        sales.push(sale);
        return route.fulfill({
          json: {
            message: 'Service billed and delivered successfully',
            id: invoiceId,
            sale,
            job
          }
        });
      }
      if (url.match(/\/api\/services\/[^/]+\/status/) && (method === 'PUT' || method === 'PATCH')) {
        const parts = url.split('/');
        const jobId = decodeURIComponent(parts[parts.length - 2]);
        const body = route.request().postDataJSON();
        const job = serviceJobs.find(j => j.id === jobId);
        if (job) job.status = body.status;
        return route.fulfill({ json: { message: 'Job status updated', job } });
      }
      if (url.includes('/api/services') && method === 'GET') {
        const sorted = [...serviceJobs].sort((a, b) => b.job_card_number.localeCompare(a.job_card_number) || a.id.localeCompare(b.id));
        return route.fulfill({ json: sorted });
      }
      if (url.includes('/api/services') && method === 'POST') {
        const body = route.request().postDataJSON();
        jcCounter += 1;
        const jcNo = `JC-${String(jcCounter).padStart(4, '0')}`;
        const cust = customers.find(c => c.id === Number(body.customer_id)) || customers[0];
        const watches = Array.isArray(body.watches) && body.watches.length > 0 ? body.watches : [body];
        const created = watches.map((w, idx) => {
          const itemId = watches.length > 1 ? `${jcNo}-${idx + 1}` : jcNo;
          const row = {
            id: itemId,
            job_card_number: jcNo,
            customer_id: cust.id,
            customer: cust,
            watch_id: w.watch_id || null,
            watch: null,
            watch_details: w.watch_details || null,
            issue_reported: w.issue_reported,
            drop_off_condition: w.drop_off_condition || '',
            estimated_cost: w.estimated_cost ? Number(w.estimated_cost) : null,
            expected_delivery_date: w.expected_delivery_date || null,
            status: 'received',
            billing_invoice_id: null,
            created_at: '2026-12-08T10:00:00Z'
          };
          serviceJobs.push(row);
          return row;
        });
        return route.fulfill({
          status: 201,
          json: {
            message: 'Job Card registered successfully',
            job_card_number: jcNo,
            job: created[0],
            jobs: created
          }
        });
      }
      if (url.includes('/api/sales/') && method === 'GET') {
        const saleId = url.split('/api/sales/')[1].split('?')[0];
        const found = sales.find(s => s.id === saleId);
        return route.fulfill({ json: found || {} });
      }

      return route.fulfill({ json: [] });
    });

    await page.goto(`${baseUrl}/services`);
    await expect(page.getByRole('heading', { name: /Service & Repair/i })).toBeVisible();

    // --- 1. Intake 2 Watches for Suresh Ram ---
    await page.getByPlaceholder('e.g. 9876543210').fill('7502325000');
    await expect(page.getByPlaceholder('Customer Name', { exact: true })).toHaveValue('Suresh Ram');

    // Watch #1 (External Watch)
    const externalCheckboxes = page.getByLabel('External Watch (Not purchased from showroom)');
    await externalCheckboxes.nth(0).check();
    await page.getByPlaceholder('e.g. Tissot').nth(0).fill('Titan');
    await page.getByPlaceholder('e.g. Le Locle').nth(0).fill('luki');
    await page.getByPlaceholder('Describe the complaint...').nth(0).fill('Battery');
    await page.getByPlaceholder('Estimate').nth(0).fill('100');

    // Add Watch #2
    await page.getByRole('button', { name: '+ Add Another Watch to Service' }).click();
    await externalCheckboxes.nth(1).check();
    await page.getByPlaceholder('e.g. Tissot').nth(1).fill('police');
    await page.getByPlaceholder('e.g. Le Locle').nth(1).fill('watchman');
    await page.getByPlaceholder('Describe the complaint...').nth(1).fill('war');
    await page.getByPlaceholder('Estimate').nth(1).fill('120');

    // Preview & Confirm
    await page.getByRole('button', { name: 'Preview Service Job(s)' }).click();
    await expect(page.getByText('Watches in Service Cart (2)')).toBeVisible();
    await page.getByRole('button', { name: 'Confirm & Create Job Card' }).click();

    // Dismiss SweetAlert success dialog and wait for container removal
    const dismissSwalIfOpen = async () => {
      const swalOk = page.locator('.swal2-confirm');
      await swalOk.waitFor({ state: 'visible', timeout: 5000 });
      await swalOk.click();
      await expect(page.locator('.swal2-container')).toHaveCount(0);
    };
    await dismissSwalIfOpen();

    // --- 2. Verify Single Printable Job Card Shows BOTH Watches under JC-0001 ---
    const jcModal = page.locator('.job-card-print-container');
    await expect(jcModal).toBeVisible();
    await expect(jcModal).toContainText('JC #: JC-0001');
    await expect(jcModal).toContainText('Total Items: 2 Watch(es)');
    await expect(jcModal).toContainText('Titan luki');
    await expect(jcModal).toContainText('police watchman');
    await expect(jcModal.getByRole('button', { name: /Print Job Card \(2 Watches\)/i })).toBeVisible();

    await jcModal.getByRole('button', { name: 'Close' }).click();
    await expect(jcModal).toBeHidden();

    // --- 3. Verify Service Tracker Shows ONE Grouped Card for JC-0001 with Individual Ready Buttons ---
    const trackerCard = page.getByTestId('service-card-JC-0001');
    await expect(trackerCard).toBeVisible();
    await expect(trackerCard).toContainText('2 Watches');
    await expect(trackerCard).toContainText('Titan luki');
    await expect(trackerCard).toContainText('police watchman');

    // Verify there is NO separate JC-0002 card yet
    await expect(page.getByText('JC: JC-0002')).toHaveCount(0);

    // Mark Watch #2 (police watchman) Ready while Watch #1 (Titan luki) remains Received
    const watch1Row = page.getByTestId('service-item-JC-0001-1');
    const watch2Row = page.getByTestId('service-item-JC-0001-2');
    await expect(watch1Row.getByRole('button', { name: 'Mark Ready' })).toBeVisible();
    await expect(watch2Row.getByRole('button', { name: 'Mark Ready' })).toBeVisible();
    await watch2Row.getByRole('button', { name: 'Mark Ready' }).click();

    await dismissSwalIfOpen();

    // Now JC-0001 card has 1 Mark Ready (Watch #1) and 1 Deliver & Cash-In (Watch #2) + "1/2 Ready"
    await expect(trackerCard).toContainText('1/2 Ready');
    await expect(watch1Row.getByRole('button', { name: 'Mark Ready' })).toBeVisible();
    await expect(watch2Row.getByRole('button', { name: 'Deliver & Cash-In' })).toBeVisible();

    // Click Job Card button in Service Tracker -> still prints ALL 2 watches together under JC-0001
    await trackerCard.getByRole('button', { name: /Job Card \(2\)/i }).click();
    await expect(jcModal).toContainText('JC #: JC-0001');
    await expect(jcModal).toContainText('Total Items: 2 Watch(es)');
    await expect(jcModal).toContainText('Titan luki');
    await expect(jcModal).toContainText('police watchman');
    await jcModal.getByRole('button', { name: 'Close' }).click();

    // Deliver Watch #2 (police watchman) via Cash + Non-GST
    await watch2Row.getByRole('button', { name: 'Deliver & Cash-In' }).click();
    const deliverModal = page.locator('.modal-content', { hasText: 'Deliver & Bill Service' });
    await expect(deliverModal).toBeVisible();
    await expect(deliverModal).toContainText('police watchman');
    await deliverModal.getByRole('button', { name: 'Confirm & Bill' }).click();

    // Invoice preview opens; close it
    const closeInvoiceBtn = page.getByRole('button', { name: 'Close', exact: true });
    await expect(closeInvoiceBtn).toBeVisible({ timeout: 5000 });
    await closeInvoiceBtn.click();

    // JC-0001 remains visible in tracker because Watch #1 (Titan luki) is still Received!
    await expect(trackerCard).toBeVisible();
    await expect(watch2Row).toContainText('Bill: ST-RETL-0001');
    await expect(watch1Row.getByRole('button', { name: 'Mark Ready' })).toBeVisible();

    // --- 4. Second Separate Intake for Same Customer Creates NEW JC-0002 (No Merging!) ---
    await page.getByPlaceholder('e.g. 9876543210').fill('7502325000');
    await externalCheckboxes.nth(0).check();
    await page.getByPlaceholder('e.g. Tissot').nth(0).fill('Casio');
    await page.getByPlaceholder('e.g. Le Locle').nth(0).fill('G-Shock');
    await page.getByPlaceholder('Describe the complaint...').nth(0).fill('Strap broken');
    await page.getByRole('button', { name: 'Preview Service Job(s)' }).click();
    await page.getByRole('button', { name: 'Confirm & Create Job Card' }).click();

    await dismissSwalIfOpen();

    await expect(jcModal).toBeVisible();
    await expect(jcModal).toContainText('JC #: JC-0002');
    await expect(jcModal).toContainText('Total Items: 1 Watch(es)');
    await expect(jcModal).toContainText('Casio G-Shock');
  });
});
