// SPDX-License-Identifier: BSD-2-Clause
// Runs only inside the offline page built by ui.php. Intercept at the transport boundary
// so the real OPNsense helpers still choose the method and serialise every request.
(() => {
    'use strict';

    const proof = document.getElementById('proof');
    const element = id => document.getElementById(id);
    const query = selector => document.querySelector(selector);
    const copy = value => JSON.parse(JSON.stringify(value));
    const requests = [];
    let saved = fixture.get;
    const targetId = '33333333-3333-4333-8333-333333333333';
    const blockId = '44444444-4444-4444-8444-444444444444';
    saved.alloy.fleet.attributes = {'site=zone': 'west'};
    saved.alloy.metrics.labels = {job: 'first\nother=second'};
    let job;
    let failure;

    function check(condition, message) {
        if (!condition) throw new Error(message);
    }

    function fail(reason) {
        failure = reason;
        proof.dataset.result = 'failed';
        proof.textContent = String(reason);
    }
    window.addEventListener('error', event => fail(event.message));
    window.addEventListener('unhandledrejection', event => fail(event.reason));

    function respond({url, type, contentType, data}) {
        check(url.startsWith('/api/alloy/'), 'Unexpected destination');
        const route = url.slice('/api/alloy/'.length);
        const get = ['settings/get', 'service/status'].includes(route);
        check(type === (get ? 'GET' : 'POST') && contentType === 'application/json', 'Wrong transport for ' + route);
        const body = get ? data : JSON.parse(data);
        requests.push({route, body});
        if (route === 'settings/get') return copy(saved);
        if (route === 'service/status') {
            if (job) check(body.request_id === job.id, 'Wrong operation ID');
            return {
                saved_revision: saved.revision, active_revision: null, process: 'stopped', ready: false,
                health: 'unknown', fleet: 'unknown', delivery: 'unknown', restore_required: false,
                rejected_revision: null, maintenance: null, recovery: null, operation: job || null
            };
        }
        check(body.expected_revision === saved.revision, 'Stale revision submitted');
        if (route.startsWith('service/')) {
            check(/^service\/(apply|start|stop|restart|moveStorage)$/.test(route), 'Unknown service action');
            check(/^[a-f0-9-]{36}$/.test(body.request_id) && body.request_id !== job?.id, 'Request ID missing or reused');
            check(Object.keys(body).sort().join() === (route === 'service/moveStorage'
                ? 'expected_revision,request_id,target' : 'expected_revision,request_id'), 'Unexpected service payload');
            job = {id: body.request_id, result: 'succeeded'};
            return {result: 'pending', operation_id: job.id};
        }
        const {general, fleet} = body.alloy;
        check(Array.isArray(body.clear) && typeof general.enabled === 'boolean' && typeof general.port === 'number'
            && typeof general.sampling_fraction === 'number' && !('trust' in fleet), 'Wrong draft types');
        const blocks = fixture[general.mode];
        if (route === 'settings/blocks') return {result: 'ok', blocks, exposed: saved.exposed};
        if (route === 'settings/preview') return {result: 'ok', preview: '<b>example</b>'};
        if (route === 'settings/validate') {
            if (general.enabled && general.mode === 'fleet') {
                check(body.acknowledge_fleet === true, 'Fleet confirmation missing');
            }
            return {result: 'ok', state_plan: 'synthetic', state_actions: ['fresh'], blocks};
        }
        if (route === 'settings/set' && !general.enabled) {
            check(general.mode === 'local' && body.state_plan === 'synthetic'
                && body.state_action === 'fresh', 'Disabled save bypassed the state decision');
            saved = {...saved, revision: '22222222-2222-4222-8222-222222222222', alloy: copy(body.alloy)};
            // The API permits sparse rows. Loading them must leave inherited settings intact.
            saved.alloy.metrics.targets[targetId] = {address: 'localhost:9100'};
            saved.alloy.customisations[blockId] = {target: 'local.additional', text: '// synthetic'};
            return {result: 'saved', revision: saved.revision};
        }
        check(route === 'settings/set' && body.state_plan === 'synthetic' && body.state_action === 'fresh'
            && body.acknowledge_fleet === true && fleet.token === 'SYNTHETIC', 'State decision or secret omitted');
        saved = {...saved, revision: '11111111-1111-4111-8111-111111111111', alloy: copy(body.alloy),
            trusted: true, is_set: {...saved.is_set, 'fleet.token': true}};
        delete saved.alloy.fleet.token;
        return {result: 'saved', revision: saved.revision};
    }

    $.ajax = request => {
        try {
            return Promise.resolve(respond(request));
        } catch (error) {
            fail(error);
            return Promise.reject(error);
        }
    };

    const last = () => requests.at(-1);
    const tick = () => new Promise(resolve => setTimeout(resolve, 10));
    async function wait(test, message) {
        for (let i = 0; i < 100; i++) {
            if (failure) throw failure;
            if (test()) return;
            await tick();
        }
        throw new Error(message);
    }
    const idle = () => wait(() => !element('alloy-editor').disabled, 'Editor did not become ready');
    async function click(control) {
        check(control && !control.matches(':disabled'), 'Missing or disabled control');
        control.click();
        await tick();
        await idle();
    }
    function edit(control, value) {
        check(control && !control.matches(':disabled'), 'Missing or disabled input');
        $(control).val(value).trigger('change');
    }

    async function exercise() {
        await idle();
        check(last().route === 'settings/blocks' && last().body.expected_revision === '0'
            && !('token' in last().body.alloy.fleet) && !element('general.enabled').checked
            && element('general.mode').value === 'fleet' && element('general.port').value === '12345'
            && element('general.stability').value === 'generally-available', 'Fresh defaults or blank secret');
        check(last().body.alloy.fleet.attributes['site=zone'] === 'west'
            && last().body.alloy.metrics.labels.job === 'first\nother=second', 'Map round trip changed an API value');
        check(element('metrics.enabled').matches(':disabled') && element('alloy-status').textContent.includes('stopped'),
            'Fleet isolation or stopped-service editing');
        await click(element('general.enabled'));
        edit(element('fleet.id'), 'fixture');
        edit(element('fleet.username'), 'example');
        edit(element('fleet.url'), 'https://fleet.example.invalid');
        edit(element('fleet.token'), 'SYNTHETIC');
        await click(element('alloy-validate'));
        const exposure = element('alloy-exposure').textContent;
        check(!element('alloy-trust').hidden && exposure.includes('GCLOUD_FM_TOKEN')
            && !exposure.includes('SYNTHETIC') && !requests.some(r => r.route === 'settings/validate'), 'Trust bypass');
        await click(element('alloy-ack'));
        edit(element('fleet.id'), 'changed');
        check(!element('alloy-ack').checked, 'Stale acknowledgement');
        await click(element('alloy-validate'));
        await click(element('alloy-ack'));
        await click(element('alloy-validate'));
        check(!element('alloy-plan').hidden && !element('alloy-decision').value, 'State decision preselected');
        edit(element('alloy-decision'), 'fresh');
        await click(element('alloy-save'));
        check(element('fleet.token').type === 'password' && element('fleet.token').value === ''
            && !('token' in last().body.alloy.fleet) && !job, 'Save applied the service or retained the typed token');

        window.confirm = () => true;
        edit(element('alloy-storage'), '/var/db/fixture');
        for (const action of ['apply', 'stop', 'start', 'restart', 'moveStorage']) {
            await click(query('[data-service="' + action + '"]'));
            await wait(() => element('alloy-operation').textContent === action + ': succeeded', 'Status polling failed');
        }
        check(requests.some(r => r.route === 'service/moveStorage' && r.body.target === '/var/db/fixture'), 'Storage target');
        // The last job completed. Subsequent page loads request service status without a job ID.
        job = null;
        await click(query('[data-clear="fleet.token"]'));
        edit(element('general.mode'), 'local');
        check(element('fleet.id').matches(':disabled') && !element('metrics.enabled').matches(':disabled'), 'Local isolation');
        await click(query('[data-blocks=""]'));
        check(Array.from(element('advanced.target').options).some(item => item.value === 'local.additional'), 'Local catalogue');
        await click(query('[data-add="arguments"]'));
        edit(query('[data-rows="arguments"] select'), 'cluster.enabled');
        await click(query('[data-rows="arguments"] input'));
        await click(query('[data-add="logs.files"]'));
        await click(element('alloy-render'));
        const draft = last().body;
        check(draft.clear.join() === 'fleet.token' && Object.values(draft.alloy.arguments)[0].value === true
            && Object.keys(draft.alloy.logs.files)[0].length === 36, 'Secret clear or typed UUID row');
        check(element('alloy-document').textContent === '<b>example</b>' && !query('#alloy-document b'), 'Unsafe preview');
        await click(element('general.enabled'));
        await click(element('alloy-save'));
        check(!element('alloy-plan').hidden && last().route === 'settings/validate'
            && !last().body.alloy.general.enabled, 'Disabled mode switch did not request a state decision');
        edit(element('alloy-decision'), 'fresh');
        await click(element('alloy-save'));
        check(!element('general.enabled').checked && element('alloy-saved').textContent === saved.revision
            && saved.revision.startsWith('2222'), 'Disabled settings not saved');
        const after = last().body.alloy;
        check(last().route === 'settings/blocks' && !('interval' in after.metrics.targets[targetId])
            && after.customisations[blockId].order === 0, 'Missing API row defaults');
        edit(query('[data-id="' + targetId + '"] [data-key=interval]'), '15s');
        await click(element('alloy-render'));
        check(last().body.alloy.metrics.targets[targetId].interval === '15s', 'Target override lost');
        if (failure) throw failure;
        proof.dataset.result = 'passed';
        proof.textContent = 'Passed: fresh settings, trust, state, secrets, saved actions, local blocks, typed rows, preview and disabled changes';
    }

    $(function () { exercise().catch(fail); });
})();
