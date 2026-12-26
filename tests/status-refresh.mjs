// SPDX-License-Identifier: BSD-2-Clause
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const repo = process.argv[2] ?? fileURLToPath(new URL('../', import.meta.url));
const view = readFileSync(join(repo, 'src/opnsense/mvc/app/views/OPNsense/Alloy/status.volt'), 'utf8');
assert.ok(/<button\b[^>]*\bdata-toggle-polling\b/.test(view), 'Expected an automatic polling control');
const source = readFileSync(join(repo, 'src/opnsense/www/js/alloy-status.js'), 'utf8');
const {watchStatus} = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));

class Element extends EventTarget {
    constructor(text = '', dataset = {}) {
        super();
        this.text = text;
        this.dataset = dataset;
    }
    writes = 0;
    disabled = false;
    className = '';
    get textContent() {
        return this.text;
    }
    set textContent(text) {
        this.text = text;
        this.writes++;
    }
    click() {
        if (!this.disabled) this.dispatchEvent(new Event('click'));
    }
}

const refresh = new Element('Refresh status');
const toggle = new Element('Pause automatic refresh', {pause: 'Pause automatic refresh', resume: 'Resume automatic refresh'});
const polling = new Element('Polling enabled', {enabled: 'Polling enabled', paused: 'Polling paused'});
const output = new Element('Loading', {updated: 'Last checked', unavailable: 'Status unavailable'});
const live = new Element('', {changed: 'Status changed', recovered: 'Status recovered'});
const processCell = new Element('—', {value: 'process'});
processCell.closest = () => ({querySelector: () => ({textContent: 'Process'})});
const elements = {
    '[data-refresh]': refresh,
    '[data-toggle-polling]': toggle,
    '[data-polling-state]': polling,
    '[data-last-check]': output,
    '[role="status"]': live
};
const root = {
    querySelector: selector => elements[selector],
    querySelectorAll: selector => {
        assert.equal(selector, '[data-value]');
        return [processCell];
    }
};

globalThis.document = new EventTarget();
function setHidden(hidden) {
    document.hidden = hidden;
    document.dispatchEvent(new Event('visibilitychange'));
}
document.hidden = false;

let now = 0;
let nextTimer = 0;
const timers = new Map();
globalThis.setTimeout = (callback, delay) => {
    timers.set(++nextTimer, {callback, due: now + delay});
    return nextTimer;
};
globalThis.clearTimeout = id => timers.delete(id);
async function advance(ms) {
    const end = now + ms;
    while (true) {
        const next = [...timers].sort((left, right) => left[1].due - right[1].due)[0];
        if (!next || next[1].due > end) break;
        const [id, timer] = next;
        now = timer.due;
        timers.delete(id);
        timer.callback();
        await Promise.resolve();
    }
    now = end;
}

const requests = [];
globalThis.ajaxGet = (route, params) => {
    assert.equal(route, '/api/alloy/service/status');
    assert.deepEqual(params, {});
    const reply = Promise.withResolvers();
    reply.promise.abort = () => reply.reject(new Error('Timed out'));
    requests.push(reply);
    return reply.promise;
};

const running = {process: 'running'};
const stopped = {process: 'stopped'};
async function respond(state) {
    requests.at(-1).resolve(state);
    await Promise.resolve();
}
function calls(expected) {
    assert.equal(requests.length, expected, 'Unexpected number of read-only status requests');
}

watchStatus(root);
calls(1);
await respond(running);
assert.equal(processCell.textContent, 'Running');
const firstAnnouncement = live.writes;
assert.equal(firstAnnouncement, 0, 'Initial automatic success should not announce a timestamp');
const firstCheck = output.writes;
await advance(29999);
calls(1);
await advance(1);
calls(2);
await respond(running);
assert.equal(live.writes, firstAnnouncement, 'An unchanged poll should stay silent');
assert.equal(output.writes, firstCheck + 1, 'An unchanged poll should still update the visible last check');
assert.match(output.textContent, /^Last checked /);

await advance(30000);
calls(3);
await respond(stopped);
assert.equal(processCell.textContent, 'Stopped');
assert.match(live.textContent, /Process.*Stopped/, 'Announce changed values');

toggle.click();
assert.equal(toggle.textContent, 'Resume automatic refresh');
assert.equal(polling.textContent, 'Polling paused');
await advance(60000);
setHidden(true);
setHidden(false);
calls(3);

const beforeManual = live.writes;
refresh.click();
refresh.click();
calls(4);
assert.equal(refresh.disabled, false, 'Refresh must remain enabled throughout the request');
await respond(stopped);
assert.equal(live.writes, beforeManual + 1, 'An unchanged manual refresh should announce completion');
await advance(60000);
calls(4);

toggle.click();
calls(5);
assert.equal(toggle.textContent, 'Pause automatic refresh');
assert.equal(polling.textContent, 'Polling enabled');
const beforeJoined = live.writes;
refresh.click();
setHidden(true);
setHidden(false);
calls(5);
await respond(stopped);
assert.equal(live.writes, beforeJoined + 1, 'Manual refresh should share and announce an in-flight read');

setHidden(true);
await advance(60000);
calls(5);
setHidden(false);
calls(6);
await advance(15000);
assert.equal(processCell.textContent, '—');
assert.equal(output.className, 'text-danger');
assert.equal(live.textContent, 'Status unavailable');

const beforeRepeatedFailure = live.writes;
await advance(30000);
calls(7);
await respond({error: true});
assert.equal(live.writes, beforeRepeatedFailure, 'An unchanged automatic failure should stay silent');
refresh.click();
calls(8);
await respond({error: true});
assert.equal(live.writes, beforeRepeatedFailure + 1, 'A failed manual refresh should announce');

await advance(30000);
calls(9);
await respond(stopped);
assert.match(live.textContent, /^Status recovered /, 'Announce recovery with the same values');
assert.equal(output.className, 'text-muted');
assert.equal(processCell.textContent, 'Stopped');

await advance(30000);
calls(10);
toggle.click();
await respond(stopped);
await advance(60000);
calls(10);
console.log('Status polling, pause/resume, manual refresh and live announcements passed');
