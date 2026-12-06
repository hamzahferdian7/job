'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const endpoint = fs.readFileSync(path.join(root, 'designer-jobs.php'), 'utf8');
const portal = fs.readFileSync(path.join(root, 'desainer', 'index.html'), 'utf8');

/** Caption sumber data: API membaca perpindahan DP Masuk terakhir dan mengirim identitas terstruktur. */
assert.match(endpoint, /handler_history\.from_status='DP_MASUK'/);
assert.match(endpoint, /handler_history\.to_status='PROSES_DESAIN'/);
assert.match(endpoint, /DesignerHandler::fromDraftRouteNote/);
assert.match(endpoint, /designer_handler_display/);

/** Kotak nama menunjuk ke kartu di desktop dan berada di kiri status di layar sempit. */
assert.match(portal, /handler-callout-irfan/);
assert.match(portal, /handler-callout-designer-bcm/);
assert.match(portal, /right:calc\(100% \+ 13px\)/);
assert.match(portal, /border-left-color:var\(--handler-box\)/);
assert.match(portal, /\$\{esc\(handler\.label\)\}/);
assert.match(portal, /class="job-card-status">\s*\$\{handlerCallout\('inline'\)\}\s*<span class="badge/);
assert.match(portal, /\.handler-callout-side\{display:none\}/);
assert.match(portal, /@media\(min-width:1180px\)\{\s*\.handler-callout-inline\{display:none\}/);
assert.doesNotMatch(portal, /job-card-handler-irfan|job-card-handler-designer-bcm|>Ditangani</);
assert.match(portal, /aria-label="\$\{attrEsc\(cardLabel\)\}"/);
assert.match(portal, /<button type="button" class="job-card/);
assert.match(portal, /\.job-card:focus-visible/);
assert.match(portal, /role="dialog" aria-modal="true"/);
assert.match(portal, /event\.key==='Escape'/);
assert.match(portal, /modalReturnFocus\?\.isConnected/);

/** Sumber tooltip hanya bidang catatan pembuat nota, dengan isi HTML ditampilkan sebagai teks. */
assert.match(endpoint, /jo\.notes,/);
assert.match(portal, /const orderNote = typeof j\.notes === 'string' \? j\.notes\.trim\(\) : ''/);
assert.match(portal, /\$\{orderNote \? `<div class="job-order-note"/);
assert.match(portal, /aria-describedby="\$\{orderNoteId\}"/);
assert.match(portal, /class="job-order-note-text">\$\{esc\(orderNote\)\}/);

console.log('designer-handler-ui: kotak nama di sisi kartu pada desktop dan di kiri status pada layar sempit');
