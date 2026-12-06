/** Caption test UI: role admin, chooser sistem, fokus, dan proxy konsumsi dikunci bersama. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '..');
const html = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const endpoint = fs.readFileSync(path.join(root, 'japi', 'consumption.php'), 'utf8');
const databaseConfig = fs.readFileSync(path.join(root, 'db.php'), 'utf8');

assert.match(html, /id="consumptionReminderHost"[^>]*aria-live="polite"/);
assert.match(html, /getJobRole\(\) !== 'job_admin' \|\| _isViewAsMode/);
assert.match(html, /onclick="skipConsumptionReminder\(\)"[^>]*>Lewati dulu</);
assert.match(html, /onclick="openConsumptionPaymentModal\(\)"[^>]*>Bayar konsumsi</);
assert.match(html, /id="tabConsumption"/);
assert.match(html, /renderConsumptionSettings\(\)/);

/** Caption navigasi: tab tetap bisa dibuka dari Pengaturan tanpa pintasan kembar di roda gigi. */
const settingsMenu = html.match(/<div class="settings-menu" id="settingsMenu">([\s\S]*?)<\/div>/)?.[1] ?? '';
assert.match(settingsMenu, /onclick="openSettings\(\);closeSettingsMenu\(\)"/);
assert.doesNotMatch(settingsMenu, /openSettings\(['"][^'"]+['"]\)/);
assert.match(html, /id="tabBuffer"/);

/** Caption regresi tab: pemeriksaan cukup dengan membuka tab, dan rupiah bertitik tetap terkirim sebagai angka utuh. */
const settings = html.slice(html.indexOf('async function renderConsumptionSettings()'), html.indexOf('async function init()'));
assert.doesNotMatch(settings, /Periksa sekarang|consumptionSettingsCheck/);
assert.match(settings, /loadConsumptionReminder\(\{ panel: element\.querySelector\('#consumptionAccumulation'\) \}\)/);
assert.match(settings, /data-consumption-trigger="period"/);
assert.match(settings, /data-consumption-trigger="nominal"/);
assert.match(settings, /id="consumptionMonthlyDay"[^>]*title="\$\{attrEsc\(monthlyDayHelp\)\}"[^>]*aria-describedby="consumptionMonthlyDayHelp"/);
assert.match(settings, /id="consumptionMonthlyDayHelp" hidden/);
assert.match(settings, /renderConsumptionHistory\(historyPanel, paymentHistory\)/);
assert.match(endpoint, /\$url \.= '\?historyPage=' \. \$page/);
assert.match(html, /esc\(employee\.personnelName\)/);
assert.match(html, /consumptionNumber\.format\(employee\.attendanceDays\)\} hari × \$\{rate\}/);

const money = vm.createContext({});
vm.runInContext(html.match(/const consumptionNumber = [^\n]+/)?.[0] || '', money);
vm.runInContext(html.slice(html.indexOf('function parseConsumptionRupiah('), html.indexOf('function consumptionMoneyField(')), money);
assert.equal(money.parseConsumptionRupiah('RP 2.000.000'), 2_000_000);
assert.equal(money.parseConsumptionRupiah('17500'), 17_500);
assert.equal(money.formatConsumptionRupiah(17_500), 'RP 17.500');
assert.equal(money.formatConsumptionRupiah(-4_000), '-RP 4.000');
assert.ok(Number.isNaN(money.parseConsumptionRupiah('12.50')));
assert.ok(Number.isNaN(money.parseConsumptionRupiah('12,50')));

const proofInput = html.match(/<input id="consumptionProofInput"[^>]+>/)?.[0] || '';
assert.match(proofInput, /type="file"/);
assert.match(proofInput, /accept="image\/\*"/);
assert.doesNotMatch(proofInput, /application\/pdf/);
assert.doesNotMatch(proofInput, /\bcapture\s*=/);
assert.doesNotMatch(proofInput, /\bmultiple\b/);

const picker = html.match(/function openConsumptionProofPicker\(\) \{([\s\S]*?)\n\}/)?.[1] || '';
assert.match(picker, /consumptionProofInput/);
assert.match(picker, /\.click\(\)/);
assert.doesNotMatch(picker, /await|setTimeout|fetch\(/);
assert.match(html, /function trapConsumptionPaymentFocus\(event\)/);
assert.match(html, /onkeydown="trapConsumptionPaymentFocus\(event\)"/);
assert.match(html, /aria-describedby="consumptionPaymentDescription"/);

assert.match(endpoint, /consumptionRequireAdmin\(PDO \$pdo\)/);
assert.match(endpoint, /in_array\('job_admin', \$permissions, true\)/);
assert.match(endpoint, /X-API-Key: ' \. consumptionMachineKey\(\$pdo\)/);
assert.match(endpoint, /if \(strlen\(\(string\)\$body\) > 12 \* 1024 \* 1024\)/);
assert.match(databaseConfig, /127\.0\.0\.1:3009\/api\/integrations\/job\/consumption/);

console.log('consumption reminder contract: PASS');
