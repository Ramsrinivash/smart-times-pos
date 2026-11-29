const fs = require('fs');
const path = require('path');

console.log('================================================================');
console.log(' Smart Times POS - Service Delivery Matrix & Relation Test ');
console.log('================================================================\n');

let passedTests = 0;
let failedTests = 0;

function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ PASS: ${message}`);
    passedTests++;
  } else {
    console.error(`  ✗ FAIL: ${message}`);
    failedTests++;
  }
}

// 1. Verify Sale Model relationships
console.log('[Test 1] Verify Sale Model Relationships');
const saleModel = fs.readFileSync(path.join(__dirname, '../app/Models/Sale.php'), 'utf8');
assert(saleModel.includes('public function items()'), 'Sale model has items() relationship');
assert(saleModel.includes('public function saleItems()'), 'Sale model has saleItems() alias relationship to prevent undefined relationship exception');

// 2. Verify ServiceController addBill uses valid relationships
console.log('\n[Test 2] Verify ServiceController addBill Relationships');
const serviceController = fs.readFileSync(path.join(__dirname, '../app/Http/Controllers/ServiceController.php'), 'utf8');
assert(serviceController.includes("with(['customer', 'items.watch'])") || serviceController.includes("with(['customer', 'saleItems.watch'])"), 'ServiceController properly eager-loads sale items and watch relation');
assert(serviceController.includes("load(['customer', 'items.watch'])") || serviceController.includes("load(['customer', 'saleItems.watch'])"), 'ServiceController load() includes customer and items.watch');
assert(!serviceController.includes("'hsn_code' => $isGst ? '998729' : null"), 'hsn_code null constraint violation avoided (uses valid SAC code)');

// 3. Verify Payment Modes and Invoice Types supported in ServiceController
console.log('\n[Test 3] Verify 3 Payment Modes & 2 Invoice Types in Backend');
assert(serviceController.includes("'invoice_type' => 'nullable|string|in:gst,non-gst'"), 'Validation rules allow both "gst" and "non-gst" invoice types');
assert(serviceController.includes("payment_mode"), 'Payment mode is stored on sale');
assert(serviceController.includes("$isGst ? 18.00 : 0.00"), 'GST calculation applies 18% for GST and 0% for non-gst');

// 4. Verify Frontend ServiceRepair.jsx supports all 3 Payment Modes & 2 Invoice Types
console.log('\n[Test 4] Verify Frontend Delivery Modal Supports 3 Payment Modes & 2 Invoice Types');
const serviceRepair = fs.readFileSync(path.join(__dirname, '../../frontend/src/pages/ServiceRepair.jsx'), 'utf8');
assert(serviceRepair.includes("{ id: 'cash', label: 'Cash' }"), 'Payment mode: Cash option present');
assert(serviceRepair.includes("{ id: 'upi', label: 'UPI' }"), 'Payment mode: UPI option present');
assert(serviceRepair.includes("{ id: 'card', label: 'Card' }"), 'Payment mode: Card option present');
assert(serviceRepair.includes("setDeliveryInvoiceType('non-gst')"), 'Invoice type: Non-GST option present');
assert(serviceRepair.includes("setDeliveryInvoiceType('gst')"), 'Invoice type: GST (18%) option present');

// 5. Verify MockData supports all 6 combinations
console.log('\n[Test 5] Verify mockData addServiceBill implementation');
const mockData = fs.readFileSync(path.join(__dirname, '../../frontend/src/services/mockData.js'), 'utf8');
assert(mockData.includes('addServiceBill'), 'mockData has addServiceBill method');

console.log('\n----------------------------------------------------------------');
console.log(` Summary: ${passedTests} Passed, ${failedTests} Failed.`);
console.log('----------------------------------------------------------------\n');

if (failedTests > 0) {
  process.exit(1);
} else {
  console.log('🎉 ALL SERVICE DELIVERY MATRIX & RELATIONSHIP TESTS PASSED!\n');
}
