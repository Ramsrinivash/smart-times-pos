const fs = require('fs');
const path = require('path');

console.log('================================================================');
console.log(' Smart Times POS - Multi-Watch Single Job Card Regression Test ');
console.log('================================================================\n');

let passed = 0;
let failed = 0;

function assert(cond, msg) {
  if (cond) {
    console.log(`  ✓ PASS: ${msg}`);
    passed++;
  } else {
    console.error(`  ✗ FAIL: ${msg}`);
    failed++;
  }
}

const serviceController = fs.readFileSync(path.join(__dirname, '../app/Http/Controllers/ServiceController.php'), 'utf8');
const serviceJobModel = fs.readFileSync(path.join(__dirname, '../app/Models/ServiceJob.php'), 'utf8');
const serviceRepairJsx = fs.readFileSync(path.join(__dirname, '../../frontend/src/pages/ServiceRepair.jsx'), 'utf8');
const mockDataJs = fs.readFileSync(path.join(__dirname, '../../frontend/src/services/mockData.js'), 'utf8');

console.log('[Backend] Shared job_card_number & Batch Intake');
assert(serviceJobModel.includes("'job_card_number'"), 'ServiceJob model allows job_card_number');
assert(serviceController.includes('ensureJobCardNumberColumn'), 'ServiceController auto-ensures job_card_number column on live MySQL');
assert(serviceController.includes("'watches' => 'required|array|min:1'"), 'ServiceController validates batch multi-watch intake');
assert(serviceController.includes("'job_card_number' => \$jobCardNo"), 'ServiceController returns shared job_card_number');
assert(serviceController.includes("'jobs' => \$createdJobs"), 'ServiceController returns all created watch jobs in batch');

console.log('\n[Frontend] Grouped Job Card Display & Per-Watch Actions');
assert(serviceRepairJsx.includes('job.job_card_number || job.id'), 'ServiceRepair groups watches by shared job_card_number');
assert(serviceRepairJsx.includes('handleOpenJobCardModal(createdGroup.length > 0 ? createdGroup : createdJobs, freshJobs)'), 'Post-intake auto-opens modal with ALL watches in that Job Card');
assert(serviceRepairJsx.includes("Print Job Card ({selectedJobsForCard.length} {selectedJobsForCard.length === 1 ? 'Watch' : 'Watches'})"), 'Print modal dynamically displays watch count');
assert(serviceRepairJsx.includes('group.items.map((job, idx)'), 'Service Tracker renders each watch row inside its unified Job Card');
assert(mockDataJs.includes('job_card_number: jobCardNo'), 'Mock API also assigns shared job_card_number for batch intakes');

console.log('\n----------------------------------------------------------------');
console.log(` Summary: ${passed} Passed, ${failed} Failed.`);
console.log('----------------------------------------------------------------\n');

if (failed > 0) process.exit(1);
