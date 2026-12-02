/**
 * Local pickups (10.39) → "Print paperwork for today's pickups": the browser
 * half (assists/ship-day/paperwork.js makeFiles()) under node with the
 * vendored pdf-lib, fed a plan like FisHotel_Ship_Day_Paperwork::pickup_plan()
 * returns.
 *
 *   node tests/pickup-paperwork-js-test.js
 *
 * Each pickup: its invoice, then one acclimation sheet; one Brother file; no
 * label printer file and no "nothing to print on the RX106HD" warning; the
 * order ids whose invoice made it into the file are reported (the rows'
 * "printed" tick) and a failed invoice is not. Exits 1 on any failure.
 */
'use strict';

var path = require('path');
var L = require(path.join(__dirname, '..', 'assists', 'vendor', 'pdf-lib', 'pdf-lib.min.js'));
var paper = require(path.join(__dirname, '..', 'assists', 'ship-day', 'paperwork.js'));

var passes = 0;
var failures = 0;
function check(label, cond, detail) {
    if (cond) {
        passes++;
        console.log('  ok   - ' + label);
    } else {
        failures++;
        console.log('  FAIL - ' + label + (detail ? ' [' + detail + ']' : ''));
    }
}

var SIZE = { inv3: [500, 700], inv4: [501, 700], acc: [610, 790] };
function nameOf(page) {
    var s = page.getSize();
    for (var k in SIZE) {
        if (SIZE[k][0] === Math.round(s.width) && SIZE[k][1] === Math.round(s.height)) {
            return k;
        }
    }
    return Math.round(s.width) + 'x' + Math.round(s.height);
}
async function pdf(size) {
    var d = await L.PDFDocument.create();
    d.addPage(size);
    return d.save();
}

(async function () {
    var files = {
        'https://shop.test/inv/2003': await pdf(SIZE.inv3),
        'https://shop.test/inv/2004': await pdf(SIZE.inv4),
        'https://shop.test/acc.pdf': await pdf(SIZE.acc)
    };
    var io = {
        fetchBytes: function (url) {
            if (!files[url]) {
                return Promise.reject(new Error('HTTP 500'));
            }
            return Promise.resolve(files[url]);
        },
        loadImage: function () { return Promise.resolve(null); }
    };
    var plan = {
        kind: 'pickups',
        files: { brother: 'BROTHER_pickups_2026-12-01_2003-2004-2005.pdf', rx: '' },
        label_copies: 1,
        acclimation: { id: 77, url: 'https://shop.test/acc.pdf', title: 'Acclimation sheet' },
        labels: null,
        boxes: [
            { label: 'Order #2003 — local pickup', invoices: [{ order_id: 2003, number: '2003', url: 'https://shop.test/inv/2003' }], sheets: [] },
            { label: 'Order #2004 — local pickup', invoices: [{ order_id: 2004, number: '2004', url: 'https://shop.test/inv/2004' }], sheets: [] },
            { label: 'Order #2005 — local pickup', invoices: [{ order_id: 2005, number: '2005', url: 'https://shop.test/inv/broken' }], sheets: [] }
        ],
        sheets: {},
        pages: null,
        orders: [2003, 2004, 2005],
        warnings: []
    };
    var out = await paper.makeFiles(plan, io, L, function () {});
    var doc = await L.PDFDocument.load(out.brother);
    var names = doc.getPages().map(nameOf);
    check('each pickup: its invoice, then one acclimation sheet, oldest first', JSON.stringify(names) === JSON.stringify(['inv3', 'acc', 'inv4', 'acc', 'acc']), JSON.stringify(names));
    check('no label printer file', out.rx === null && out.rxPages === 0);
    check('no "nothing to print on the RX106HD" warning for pickups', !out.warnings.some(function (w) { return /RX106HD/.test(w); }), JSON.stringify(out.warnings));
    check('the invoice that failed is a warning', out.warnings.some(function (w) { return /#2005/.test(w); }));
    check('only the orders whose invoice is in the file are reported (the "printed" tick)', JSON.stringify(out.included) === JSON.stringify([2003, 2004]), JSON.stringify(out.included));

    // The day's paperwork for shipped boxes still warns when there is nothing for the RX106HD.
    var shipped = JSON.parse(JSON.stringify(plan));
    delete shipped.kind;
    var out2 = await paper.makeFiles(shipped, io, L, function () {});
    check('a Ship Day plan still says "Nothing to print on the RX106HD"', out2.warnings.some(function (w) { return /RX106HD/.test(w); }));
    check('bindPickups is exported', typeof paper.bindPickups === 'function');

    // Review (owner and customer eyes), finding 12: the pickups' Print Watcher box said "the two files".
    var pw = require(path.join(__dirname, '..', 'assists', 'ship-day', 'print-watcher.js'));
    var one = pw.words({ single: true });
    check('the pickups\' Print Watcher box speaks of one file, for the Brother', /the file/.test(one.intro) && /Brother/.test(one.intro) && !/two files/.test(one.intro + one.waiting), JSON.stringify(one));
    check('Ship Day\'s own box still speaks of the two files', /two files/.test(pw.words().intro) && /two files/.test(pw.words().waiting));
    var src = require('fs').readFileSync(path.join(__dirname, '..', 'assists', 'ship-day', 'paperwork.js'), 'utf8');
    check('the pickups panel mounts its box with { single: true }; Ship Day\'s mount is unchanged', /mount\(win, sendEl, \{ single: true \}\)/.test(src) && /mount\(win, sendEl\);/.test(src));

    console.log('\n' + passes + ' passed, ' + failures + ' failed.');
    process.exit(failures ? 1 : 0);
}()).catch(function (e) {
    console.log('  FAIL - ' + (e && e.stack ? e.stack : e));
    process.exit(1);
});
