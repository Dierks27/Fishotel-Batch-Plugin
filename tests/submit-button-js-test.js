/**
 * The "Submit My Requests" button of a group-order page (10.42.1): off while its
 * request is on its way, on again when the answer is here, whatever the answer.
 *
 *   node tests/submit-button-js-test.js
 *
 * The page's own script is cut out of includes/class-shortcodes.php and run with a
 * stand-in button and jQuery.ajax. Exits 1 on any failure. Everything is invented.
 */
'use strict';

var fs = require('fs');
var path = require('path');

var failures = 0;
function same(label, want, got) {
    var ok = JSON.stringify(want) === JSON.stringify(got);
    if (!ok) { failures++; }
    console.log((ok ? '  ok   - ' : '  FAIL - ') + label + (ok ? '' : ' [want ' + JSON.stringify(want) + ' got ' + JSON.stringify(got) + ']'));
}

var source = fs.readFileSync(path.join(__dirname, '..', 'includes', 'class-shortcodes.php'), 'utf8');
var from = source.indexOf('const submitBtn = document.getElementById("submit-requests");');
var script = source.slice(from, source.indexOf('</script>', from))
    .replace(/<\?php echo wp_json_encode\([\s\S]*?\?>/g, '"Sample Lagoon Feb"')
    .replace(/<\?php echo \$this->get_deposit_amount\(\); \?>/g, '25')
    .replace(/<\?php[\s\S]*?\?>/g, 'x');
same('the script is found, no PHP left in it', [true, false], [from > 0, script.indexOf('<?') >= 0]);

/** A page with these fish in the cart; click() is a press, answer() what jQuery does when the request is over. */
function page(cart) {
    var p = { button: { disabled: false }, sent: [], alerts: [], reloads: 0, location: { href: '', reload: function () { p.reloads++; } } };
    p.button.addEventListener = function (name, fn) { p.press = fn; };
    cart = cart.slice();
    var doc = { getElementById: function () { return p.button; } };
    var win = { location: p.location };
    new Function('document', 'window', 'location', 'alert', 'jQuery', 'cartItems', 'cartTotal', script)(
        doc, win, p.location, function (t) { p.alerts.push(t); }, { ajax: function (o) { p.sent.push(o); } }, cart, 20);
    p.click = function () { if (!p.button.disabled) { p.press.call(p.button); } }; // a browser sends no click for a disabled button
    p.answer = function (how, data) {
        var o = p.sent[p.sent.length - 1];
        o[how](data);
        o.complete();
    };
    return p;
}
var fish = [{ batch_id: 101, qty: 1 }];

var p = page(fish);
p.click();
p.click();
same('pressed twice: one request, the button is off', [1, true], [p.sent.length, p.button.disabled]);
same('it sends what it sent before', ['fishotel_submit_requests', JSON.stringify(fish), 20, 'Sample Lagoon Feb'], [p.sent[0].data.action, p.sent[0].data.cart_items, p.sent[0].data.total, p.sent[0].data.batch_name]);
p.answer('success', { success: true, data: { message: 'Request saved and stock reserved.' } });
same('saved: on again, the message, the page reloads', [false, 1, 1], [p.button.disabled, p.alerts.length, p.reloads]);
p.click();
same('pressed once more before the page has reloaded: nothing is sent again', 1, p.sent.length);

p = page(fish);
p.click();
p.answer('success', { success: false, data: { message: 'Please try again in a moment.' } });
same('refused: on again, the reason is shown, no reload', [false, ['Please try again in a moment.'], 0], [p.button.disabled, p.alerts, p.reloads]);
p.click();
same('and it can be sent again', 2, p.sent.length);

p = page(fish);
p.click();
p.answer('success', { success: false, data: { message: 'x', needs_payment: true, deposit_due: 15 } });
same('money needed: on again, on to the wallet page', [false, 'x?suggested=15'], [p.button.disabled, p.location.href]);

p = page(fish);
p.click();
p.answer('error');
same('no answer: on again, the message', [false, ['Error submitting request. Please try again.']], [p.button.disabled, p.alerts]);

p = page([]);
p.click();
same('an empty cart: nothing is sent, the button stays on', [0, false, ['No requests to submit.']], [p.sent.length, p.button.disabled, p.alerts]);

console.log(failures ? '\n' + failures + ' failed' : '\nall passed');
process.exit(failures ? 1 : 0);
