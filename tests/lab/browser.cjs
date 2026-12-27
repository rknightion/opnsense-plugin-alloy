// SPDX-License-Identifier: BSD-2-Clause
// node tests/lab/browser.cjs /absolute/chrome /path/to/native-ui.html /absolute/guest-transport
// Transport receives one argument. Pass it to browser.php inside the guest and return its JSON stdout.
'use strict';

const {execFileSync, spawn} = require('node:child_process');
const {randomUUID} = require('node:crypto');
const {mkdtempSync, readFileSync, rmSync} = require('node:fs');
const {createServer} = require('node:http');
const {tmpdir} = require('node:os');
const {join, isAbsolute} = require('node:path');
const assert = require('node:assert/strict');

const [chrome, file, transport] = process.argv.slice(2);
assert(isAbsolute(chrome) && isAbsolute(transport), 'Supply absolute paths to Chrome and the guest transport');
const nonce = randomUUID();

function exercise(id) {
    $.ajaxSetup({headers: {'X-Alloy-Test': id}});
    const submissions = [];
    $(document).on('ajaxSend', (_event, _xhr, request) => {
        const action = request.url.match(/^\/api\/alloy\/settings\/(validate|set)$/);
        if (action) submissions.push(action[1]);
    });
    const field = key => document.getElementById(key);
    const finish = result => fetch('/' + result, {method: 'POST', headers: {'X-Alloy-Test': id}});
    const wait = async () => {
        // The editor can unlock before the status promise renders its result.
        while (field('alloy-editor').disabled || $.active || field('alloy-refresh').getAttribute('aria-disabled') === 'true') {
            if (field('alloy-feedback').classList.contains('alert-danger')) throw Error();
            await new Promise(resolve => setTimeout(resolve, 30));
        }
    };
    $(async () => {
        try {
            await wait();
            const revision = field('alloy-saved').textContent;
            if (!revision || !field('general.enabled').checked || field('general.mode').value !== 'local'
                || field('general.stability').value !== 'generally-available' || field('general.live_debugging').checked
                || !field('alloy-status').textContent.includes('Process: Stopped')) throw Error();
            $(field('general.stability')).val('public-preview').trigger('change');
            field('general.live_debugging').click();
            field('alloy-validate').click();
            await wait();
            if (submissions.join() !== 'validate' || revision !== field('alloy-saved').textContent
                || !field('alloy-feedback').classList.contains('alert-success')) throw Error();
            field('alloy-save').click();
            await wait();
            if (submissions.join() !== 'validate,set' || revision === field('alloy-saved').textContent
                || field('general.stability').value !== 'public-preview'
                || !field('general.live_debugging').checked || field('metrics.token').value || field('logs.token').value
                || !field('alloy-feedback').classList.contains('alert-success')) throw Error();
            await finish('passed');
        } catch {
            await finish('failed');
        }
    });
}

const input = readFileSync(file, 'utf8');
const offline = readFileSync(join(__dirname, 'ui.js')).toString('base64');
assert(input.includes('Native Volt and core forms') && input.includes(offline), 'Regenerate the native page with ui.php');
const script = Buffer.from('(' + exercise.toString() + ')(' + JSON.stringify(nonce) + ')').toString('base64');
const html = input.replace(offline, script).replace("connect-src 'none'", "connect-src 'self'")
    .replace('Network disabled', 'Loopback test relay');

function guest(argument) {
    const response = execFileSync(transport, [argument], {encoding: 'utf8', timeout: 150000, stdio: ['ignore', 'pipe', 'inherit']});
    return JSON.parse(response);
}

let chromeProcess, origin, profile, loaded = false, validated = false, saved = false, reloaded = false;
let page;
function finish(success) {
    if (!server.listening) return;
    clearTimeout(deadline);
    server.close();
    server.closeAllConnections();
    if (chromeProcess) chromeProcess.kill();
    process.exitCode = success ? 0 : 1;
    console.log(success ? 'Browser saved public-preview and live debugging through guest HTTPS. Readback and cleanup passed.'
        : 'Browser check failed. Check the guest fixture and regenerate the native page.');
}

const server = createServer(async (req, res) => {
    if (req.headers.host !== origin || (req.headers.origin && req.headers.origin !== 'http://' + origin)) {
        return res.writeHead(403).end();
    }
    if (req.url === '/' + nonce && req.method === 'GET' && !loaded) {
        loaded = true;
        return res.writeHead(200, {'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store'}).end(html);
    }
    if (!loaded || req.headers['x-alloy-test'] !== nonce) return res.writeHead(403).end();
    try {
        if (req.method === 'POST' && ['/passed', '/failed'].includes(req.url)) {
            res.writeHead(204).end();
            return finish(req.url === '/passed' && reloaded);
        }
        const route = req.url;
        let result;
        if (req.method === 'GET' && route === '/api/alloy/settings/get') {
            if (!page) page = guest('get');
            else {
                assert(saved);
                reloaded = true;
            }
            assert(Array.isArray(page.get.blocks));
            assert.deepEqual(page.get.blocks, page.blocks.blocks);
            result = page.get;
        } else if (req.method === 'GET' && route === '/api/alloy/service/status') {
            result = page.status;
        } else {
            assert(req.method === 'POST' && req.headers['content-type'] === 'application/json');
            assert(Number(req.headers['content-length']) <= 16384);
            let raw = '';
            for await (const chunk of req) raw += chunk;
            const body = JSON.parse(raw);
            assert.equal(body.expected_revision, page.get.revision);
            // A saved load must not post the whole draft to request its block list.
            const action = validated ? 'set' : 'validate';
            assert(!saved && route === '/api/alloy/settings/' + action);
            if (action === 'set') assert.equal(body.plan_if_required, true);
            else assert(!Object.hasOwn(body, 'plan_if_required'));
            const reply = guest(Buffer.from(JSON.stringify({action, body})).toString('base64'));
            result = reply[action];
            if (action === 'validate') validated = true;
            else {
                assert.equal(reply.get.revision, result.revision);
                page = reply;
                saved = true;
            }
        }
        assert(result);
        res.writeHead(200, {'Content-Type': 'application/json', 'Cache-Control': 'no-store'}).end(JSON.stringify(result));
    } catch {
        res.writeHead(500).end();
        finish(false);
    }
});
const deadline = setTimeout(() => finish(false), 300000);
server.listen(0, '127.0.0.1', () => {
    origin = '127.0.0.1:' + server.address().port;
    profile = mkdtempSync(join(tmpdir(), 'alloy-browser-'));
    chromeProcess = spawn(chrome, ['--headless', '--disable-background-networking', '--no-first-run',
        '--user-data-dir=' + profile, 'http://' + origin + '/' + nonce], {stdio: 'ignore'});
    chromeProcess.once('error', () => finish(false));
    chromeProcess.once('close', () => {
        finish(false);
        rmSync(profile, {recursive: true, force: true, maxRetries: 2});
    });
});
