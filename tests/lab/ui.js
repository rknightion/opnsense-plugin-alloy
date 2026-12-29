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
    const linkedId = '55555555-5555-4555-8555-555555555555';
    saved.authorities = {fixture: 'Example <CA>'};
    saved.alloy.fleet.attributes = {'site=zone': 'west'};
    saved.alloy.metrics.labels = {job: 'first\nother=second'};
    let job;
    let nextJob;
    let lostReply = false;
    let status = {};
    let holdStatus;
    let invalid;
    let failure;
    const accessibility = [];
    function expectAccessible(condition, message) {
        if (!condition) accessibility.push(message);
    }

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
        if (route === 'settings/get') {
            // A completed storage move reloads settings and starts a new status read.
            if (job?.result === 'succeeded') job = null;
            return copy({...saved, blocks: fixture[saved.alloy.general.mode]});
        }
        if (route === 'service/status') {
            if (job) check(body.request_id === job.id, 'Wrong operation ID after ' + requests.at(-2)?.route);
            return {
                saved_revision: saved.revision, active_revision: null, process: 'stopped', ready: false,
                health: 'unknown', fleet: 'unknown', delivery: 'unknown', restore_required: false,
                rejected_revision: null, maintenance: null, recovery: null, recoverable: false,
                operation: job || null, ...status
            };
        }
        check(body.expected_revision === saved.revision, 'Stale revision submitted');
        if (route.startsWith('service/')) {
            check(/^service\/(apply|start|stop|restart|moveStorage|recover)$/.test(route), 'Unknown service action');
            check(/^[a-f0-9-]{36}$/.test(body.request_id) && body.request_id !== job?.id, 'Request ID missing or reused');
            check(Object.keys(body).sort().join() === (route === 'service/moveStorage'
                ? 'expected_revision,request_id,target' : 'expected_revision,request_id'), 'Unexpected service payload');
            job = {id: body.request_id, result: 'succeeded', ...nextJob};
            nextJob = null;
            if (lostReply) {
                lostReply = false;
                return Promise.reject({status: 0});
            }
            return {result: 'pending', operation_id: job.id};
        }
        const {general, fleet} = body.alloy;
        check(Array.isArray(body.clear) && typeof general.enabled === 'boolean' && typeof general.port === 'number'
            && typeof general.sampling_fraction === 'number' && !('trust' in fleet), 'Wrong draft types');
        const blocks = fixture[general.mode];
        check(route === 'settings/set' || !('plan_if_required' in body), 'Save option leaked into a read request');
        if (route === 'settings/blocks') return {result: 'ok', blocks, exposed: saved.exposed};
        if (route === 'settings/preview') return {result: 'ok', preview: '<b>example</b>'};
        check(['settings/validate', 'settings/set'].includes(route), 'Unexpected settings action');
        if (general.enabled && general.mode === 'fleet') {
            check(body.acknowledge_fleet === true, 'Fleet confirmation missing');
        }
        if (invalid) return Promise.reject({status: 422, responseJSON: invalid});
        const ordinary = general.mode === 'fleet' && saved.revision.startsWith('1111');
        if (route === 'settings/validate') {
            if (ordinary) return {result: 'ok', validated: general.enabled, blocks};
            return {result: 'ok', validated: general.enabled, state_plan: 'synthetic', state_actions: ['fresh'], blocks};
        }
        if (ordinary) {
            check(!('state_plan' in body) && !('state_action' in body) && !('token' in fleet),
                'Ordinary edit included a state decision or secret');
            saved = {...saved, revision: '66666666-6666-4666-8666-666666666666', alloy: copy(body.alloy)};
            return {result: 'saved', revision: saved.revision};
        }
        if (body.plan_if_required === true) {
            check(!('state_plan' in body) && !('state_action' in body), 'Combined planning with a decision');
            return {result: 'state_required', revision: saved.revision, validated: general.enabled,
                state_plan: 'synthetic', state_actions: ['fresh']};
        }
        check(!('plan_if_required' in body), 'State confirmation requested another plan');
        if (route === 'settings/set' && !general.enabled) {
            check(general.mode === 'local' && body.state_plan === 'synthetic'
                && body.state_action === 'fresh', 'Disabled save bypassed the state decision');
            saved = {...saved, revision: '22222222-2222-4222-8222-222222222222', alloy: copy(body.alloy)};
            // The API permits sparse rows. Loading them must leave inherited settings intact.
            saved.alloy.metrics.targets[targetId] = {address: 'localhost:9100'};
            saved.alloy.customisations[blockId] = {target: 'local.additional', text: '// synthetic'};
            saved.alloy.customisations[linkedId] = {target: 'metrics.targets.' + targetId + '.scrape', text: '// linked'};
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
            const response = respond(request);
            if (holdStatus && request.url.endsWith('/service/status')) return holdStatus.then(() => response);
            return Promise.resolve(response);
        } catch (error) {
            fail(error);
            return Promise.reject(error);
        }
    };

    const last = () => requests.at(-1);
    const tick = () => new Promise(resolve => setTimeout(resolve, 10));
    async function wait(test, message, attempts = 100) {
        for (let i = 0; i < attempts; i++) {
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

    async function operations() {
        const apply = query('[data-service="apply"]');
        const refresh = element('alloy-refresh');
        const message = () => element('alloy-operation').textContent;
        const applies = () => requests.filter(r => r.route === 'service/apply').length;
        const before = applies();
        const statusCalls = () => requests.filter(r => r.route === 'service/status').length;
        const initialStatus = statusCalls();
        const pending = element('alloy-pending');
        expectAccessible(pending.getAttribute('role') === 'status' && pending.textContent, 'Pending warning is not polite');
        const changes = [];
        const observer = new MutationObserver(records => changes.push(...records));
        observer.observe(pending, {childList: true, characterData: true, subtree: true});
        let release;
        holdStatus = new Promise(resolve => { release = resolve; });
        refresh.focus();
        refresh.click();
        refresh.click();
        await tick();
        expectAccessible(document.activeElement === refresh && !refresh.disabled, 'Refresh lost keyboard access during request');
        holdStatus = null;
        release();
        await tick();
        check(statusCalls() === initialStatus + 1 && !refresh.disabled, 'Concurrent status refreshes were not coalesced');
        expectAccessible(document.activeElement === refresh, 'Refresh lost focus');
        expectAccessible(!changes.length, 'Unchanged warning repeated');
        status = {rejected_revision: 'test-revision'};
        refresh.click();
        const link = query('#alloy a');
        link.focus();
        await tick();
        observer.disconnect();
        check(document.activeElement === link, 'Refresh took focus back');
        check(changes.length && pending.textContent.includes('test-revision'), 'New warning missing');
        status = {};
        nextJob = {result: 'pending'};
        lostReply = true;
        apply.focus();
        apply.click();
        link.focus();
        await idle();
        check(document.activeElement === link, 'Service submission took focus back');
        check(last().route === 'service/status' && last().body.request_id === job.id && apply.disabled,
            'Lost submission did not check the original request');
        const now = Date.now;
        Date.now = () => now() + 301000;
        try {
            await click(refresh);
            check(!apply.disabled && /unconfirmed/i.test(message()), 'Unconfirmed job locked service controls');
        } finally {
            Date.now = now;
        }
        job.result = 'failed-restored';
        await click(refresh);
        check(/restored/i.test(message()) && applies() === before + 1, 'Late result lost or Apply replayed');
        job = null;
        const recover = query('[data-service="recover"]');
        status = {maintenance: 'rollback-required', recoverable: true};
        await click(refresh);
        check(recover.hidden && apply.disabled && /offline/i.test(element('alloy-pending').textContent),
            'Unsafe package recovery offered');
        status = {process: 'orphaned'};
        await click(refresh);
        check(recover.hidden && /stop/i.test(element('alloy-pending').textContent), 'Missing orphan recovery guidance');
        status = {recovery: 'stopping', recoverable: true};
        nextJob = {result: 'pending'};
        await click(apply);
        const interrupted = job;
        check(!recover.hidden && !recover.disabled && apply.disabled, 'Interrupted operation cannot be recovered safely');
        window.confirm = () => false;
        await click(recover);
        check(job === interrupted, 'Cancelled recovery submitted');
        window.confirm = () => true;
        nextJob = {result: 'pending'};
        recover.focus();
        await click(recover);
        check(requests.at(-2).route === 'service/recover' && recover.disabled, 'Duplicate recovery permitted');
        status = {};
        job.result = 'succeeded';
        await click(refresh);
        check(recover.hidden, 'Recovery did not refresh availability');
        expectAccessible(document.activeElement === element('alloy-operation'), 'Hidden Recover lost focus');
        nextJob = {result: 'conflict', reason: 'apply_required'};
        await click(query('[data-service="start"]'));
        check(/apply saved settings/i.test(message()) && !message().includes('apply_required'), 'Missing conflict guidance');
        nextJob = {result: 'conflict', phase: 'checking_space', reason: 'insufficient_space'};
        await click(query('[data-service="moveStorage"]'));
        check(/free space/i.test(message()) && /reserve/i.test(message()) && !message().includes('insufficient_space'),
            'Missing pre-stop capacity guidance');
        nextJob = {result: 'failed-restored', phase: 'copying', reason: 'copy_failed'};
        await click(query('[data-service="moveStorage"]'));
        check(/copy/i.test(message()) && /restored/i.test(message()) && /offline/i.test(message()),
            'Lost copy failure or rollback outcome');
        nextJob = {result: 'failed', phase: 'private-phase', reason: 'private-diagnostic'};
        await click(apply);
        check(!message().includes('private') && /failed/i.test(message()), 'Non-public diagnostic shown');
        job = null;
    }

    async function onboarding() {
        const key = value => document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {
            key: value, bubbles: true, cancelable: true
        }));
        const service = query('[role=tab][aria-controls=alloy-general]');
        check(service && element('alloy-setup')?.open, 'First-run setup or keyboard tabs missing');
        const count = requests.length;
        service.focus();
        key('ArrowLeft');
        const preview = document.activeElement;
        check(preview.getAttribute('aria-controls') === 'alloy-preview' && preview.tabIndex === 0 && requests.length === count,
            'Moving tab focus should not load the preview');
        key('Enter');
        await tick();
        await idle();
        check(preview.getAttribute('aria-selected') === 'true' && preview.tabIndex === 0 && service.tabIndex === -1
            && element('alloy-preview').getAttribute('aria-labelledby') === preview.id && last().route === 'settings/preview',
            'Keyboard activation did not synchronise the preview tab');
        await click(element('alloy-render'));
        check(document.activeElement === element('alloy-document') && element('alloy-document').tabIndex === 0,
            'Keyboard cannot read and scroll the refreshed preview');
        preview.focus();
        key('Home');
        key(' ');
        check(document.activeElement === service && service.getAttribute('aria-selected') === 'true', 'Service tab unreachable');
        await click(query('[data-required="fleet.id"]'));
        check(document.activeElement === element('fleet.id') && element('alloy-fleet').classList.contains('active'),
            'Missing collector ID link did not reveal the input');
        edit(element('fleet.id'), 'preserved');
        await click(query('[data-setup="local"]'));
        check(document.activeElement === element('metrics.enabled') && element('fleet.id').matches(':disabled'),
            'Local setup did not select its mode');
        const incomplete = element('alloy-incomplete');
        expectAccessible(!incomplete.hidden && !incomplete.textContent && incomplete.getAttribute('role') === 'status',
            'Missing fields have no pre-existing polite status');
        await click(element('logs.enabled'));
        check(!incomplete.hidden && incomplete.querySelector('[data-required="logs.sources"]'), 'Missing fields not exposed');
        const missingUser = () => incomplete.querySelector('[data-required="logs.username"]');
        const missingToken = () => incomplete.querySelector('[data-required="logs.token"]');
        check(!missingUser() && !missingToken(), 'A local destination with no credentials should not ask for Basic Auth');
        edit(element('logs.username'), 'example');
        check(!missingUser() && missingToken(), 'Username alone should require a write token');
        edit(element('logs.token'), 'SYNTHETIC');
        check(!missingUser() && !missingToken(), 'A complete pair should not ask for credentials');
        edit(element('logs.username'), '');
        check(missingUser() && !missingToken(), 'Token alone should require a username');
        edit(element('logs.token'), '');
        await click(query('[data-required="logs.sources"]'));
        check(document.activeElement === query('[data-add="logs.files"]'), 'Missing source link failed');
        await click(element('logs.enabled'));
        await click(query('[data-setup="fleet"]'));
        check(document.activeElement === element('fleet.url') && element('fleet.id').value === 'preserved'
            && !requests.some(r => r.route === 'settings/set'), 'Mode guidance lost inactive settings or saved changes');
    }

    async function expiry() {
        const now = Date.now;
        const calls = requests.length;
        edit(element('alloy-decision'), 'fresh');
        try {
            Date.now = () => now() + 250000;
            document.dispatchEvent(new Event('visibilitychange'));
            check(/minute/i.test(element('alloy-expiry').textContent), 'No state expiry warning');
            Date.now = () => now() + 301000;
            await click(element('alloy-save'));
            check(element('alloy-save').disabled && !element('alloy-decision').value && requests.length === calls
                && /validate again/i.test(element('alloy-expiry').textContent), 'Expired state decision submitted');
        } finally {
            Date.now = now;
        }
        await click(element('alloy-validate'));
        check(last().route === 'settings/validate' && !element('alloy-save').disabled && !element('alloy-decision').value
            && document.activeElement === element('alloy-decision'), 'Revalidation reused an expired decision');
    }

    async function undo() {
        const row = query('[data-rows="logs.files"] [data-id]');
        const path = row.querySelector('[data-key=path]');
        check(document.activeElement === path && element(row.getAttribute('aria-labelledby')).textContent === 'Log file 1'
            && !row.textContent.includes(row.dataset.id), 'New log row missing its label or focus');
        edit(path, '/var/log/example.log');
        await click(row.querySelector('[data-remove]'));
        check(!row.isConnected && document.activeElement === element('alloy-undo')
            && /log file 1/i.test(element('alloy-undo').textContent), 'Removed row lacks an accessible undo');
        await click(element('alloy-undo'));
        check(document.activeElement === path && path.value === '/var/log/example.log' && element('alloy-undo').hidden,
            'Undo lost unsaved content or focus');
    }

    async function linkedRemoval() {
        const target = query('[data-id="' + targetId + '"]');
        const remove = target.querySelector('[data-remove]');
        const linked = query('[data-id="' + linkedId + '"]');
        check(!linked.textContent.includes(targetId) && linked.textContent.includes('Scrape target 1'),
            'Linked block did not identify its source');
        window.confirm = () => false;
        await click(remove);
        check(target.isConnected && linked.isConnected, 'Cancellation discarded a source');
        window.confirm = () => true;
        await click(remove);
        await click(element('alloy-render'));
        const draft = last().body.alloy;
        check(draft.metrics.targets[targetId] === null && draft.customisations[linkedId] === null
            && draft.customisations[blockId]?.text === '// synthetic', 'Source removal left a dangling block or removed unrelated data');
        await click(element('alloy-undo'));
        check(target.isConnected && linked.isConnected && document.activeElement === target.querySelector('[data-key=address]'),
            'Undo failed to restore a linked addition');
    }

    const warnsOnLeave = () => !window.dispatchEvent(new Event('beforeunload', {cancelable: true}));

    function checkHint(control) {
        const hint = element('alloy-hint');
        const descriptions = (control.getAttribute('aria-describedby') || '').split(/\s+/);
        expectAccessible(document.activeElement === control && hint && !hint.closest('label')
            && descriptions.includes('alloy-hint'), 'Detached or mislabelled hint for ' + control.id);
    }

    async function exercise() {
        await idle();
        const moveDisabled = () => {
            const button = query('[data-service="moveStorage"]');
            const help = element('alloy-move-disabled');
            check(button.disabled && help && !help.hidden && /enable alloy.*save.*apply/i.test(help.textContent)
                && button.getAttribute('aria-describedby') === help.id, 'Disabled move needs enable, save and apply guidance');
            const count = requests.length;
            button.click();
            check(requests.length === count, 'Disabled move sent a service request');
        };
        moveDisabled();
        const settingsRequests = () => requests.filter(request => request.route.startsWith('settings/'));
        check(settingsRequests().length === 1 && settingsRequests()[0].route === 'settings/get',
            'Editor made a second settings request before unlocking');
        const blockOptions = () => Array.from(element('advanced.target').options, option => option.value);
        check(fixture.fleet.length && fixture.fleet.every(key => blockOptions().includes(key)),
            'Saved Fleet block choices missing on load');
        // Explicit requests still submit the draft, including typed fields and maps.
        await click(query('[data-blocks=""]'));
        check(last().route === 'settings/blocks' && last().body.expected_revision === '0'
            && !('token' in last().body.alloy.fleet) && !element('general.enabled').checked
            && element('general.mode').value === 'fleet' && element('general.port').value === '12345'
            && element('general.stability').value === 'generally-available', 'Fresh defaults or blank secret');
        check(last().body.alloy.fleet.attributes['site=zone'] === 'west'
            && last().body.alloy.metrics.labels.job === 'first\nother=second', 'Map round trip changed an API value');
        check(element('metrics.enabled').matches(':disabled') && element('alloy-status').textContent.includes('Process: Stopped'),
            'Fleet isolation or stopped-service editing');
        expectAccessible(!warnsOnLeave(), 'Clean form warns on leave');
        await onboarding();
        await click(element('general.enabled'));
        edit(element('fleet.id'), 'fixture');
        edit(element('fleet.username'), 'example');
        edit(element('fleet.url'), 'https://fleet.example.invalid');
        edit(element('fleet.token'), 'SYNTHETIC');
        await click(element('alloy-validate'));
        const exposure = element('alloy-exposure').textContent;
        check(!element('alloy-trust').hidden && exposure.includes('GCLOUD_FM_TOKEN')
            && !exposure.includes('SYNTHETIC') && !requests.some(r => r.route === 'settings/validate'), 'Trust bypass');
        const summary = element('alloy-exposure');
        summary.focus();
        expectAccessible(document.activeElement === summary && summary.tabIndex === 0
            && summary.getAttribute('role') === 'region' && summary.getAttribute('aria-label')
            && query('#alloy-trust h2'), 'Fleet access summary lacks keyboard access, name or heading');
        expectAccessible(exposure.includes('System trust store'), 'Default Fleet authority missing');
        await click(element('alloy-ack'));
        edit(element('fleet.ca_ref'), 'fixture');
        expectAccessible(!element('alloy-ack').checked, 'Changed authority kept acknowledgement');
        await click(element('alloy-validate'));
        expectAccessible(summary.textContent.includes('Example <CA>') && !summary.children.length,
            'Selected authority missing or rendered as markup');
        await click(element('alloy-ack'));
        edit(element('fleet.id'), 'changed');
        check(!element('alloy-ack').checked, 'Stale acknowledgement');
        await click(element('alloy-validate'));
        await click(element('alloy-ack'));
        await click(element('alloy-validate'));
        check(last().route === 'settings/validate' && !element('alloy-plan').hidden && !element('alloy-decision').value,
            'Explicit validation did not request a state decision');
        expectAccessible(warnsOnLeave(), 'Validation discarded the unsaved changes warning');
        await expiry();
        edit(element('alloy-decision'), 'fresh');
        await click(element('alloy-save'));
        check(settingsRequests().at(-1).route === 'settings/get', 'Fleet reload sent the draft again');
        await click(query('[data-blocks=""]'));
        check(element('fleet.token').type === 'password' && element('fleet.token').value === ''
            && !('token' in last().body.alloy.fleet) && !job, 'Save applied the service or retained the typed token');

        expectAccessible(!warnsOnLeave(), 'Confirmed save still warns on leave');
        edit(element('general.log_level'), 'debug');
        await click(element('alloy-save'));
        check(!element('alloy-trust').hidden && !element('alloy-ack').checked, 'Save bypassed Fleet review');
        await click(element('alloy-ack'));
        invalid = {message: 'fleet.acknowledgement_required'};
        await click(element('alloy-validate'));
        const ack = element('alloy-ack');
        checkHint(ack);
        expectAccessible(ack.getAttribute('aria-describedby').split(/\s+/).includes('alloy-exposure'),
            'Fleet hint replaced access summary');
        invalid = null;
        if (!ack.checked) await click(ack);
        const start = requests.length;
        await click(element('alloy-save'));
        const submits = requests.slice(start).filter(r => ['settings/validate', 'settings/set'].includes(r.route));
        check(submits.map(r => r.route).join() === 'settings/set' && submits[0].body.plan_if_required === true
            && saved.revision.startsWith('6666') && element('general.log_level').value === 'debug',
            'Expected one opted-in set for an ordinary save, got ' + submits.map(r => r.route).join());

        expectAccessible(ack.getAttribute('aria-describedby') === 'alloy-exposure', 'Stale Fleet hint');
        window.confirm = () => true;
        await click(element('alloy-tab-general'));
        const storage = element('alloy-storage');
        storage.closest('details').open = true;
        const move = query('[data-service="moveStorage"]');
        check(!move.disabled && element('alloy-move-disabled').hidden && !move.hasAttribute('aria-describedby'),
            'Move remained blocked with an enabled saved configuration');
        edit(storage, 'relative');
        move.focus();
        await click(move);
        check(document.activeElement === storage, 'Service focus overrode the storage validation error');
        checkHint(storage);
        edit(storage, '/var/db/fixture');
        for (const action of ['apply', 'stop', 'start', 'restart', 'moveStorage']) {
            const control = query('[data-service="' + action + '"]');
            control.focus();
            check(document.activeElement === control, 'Cannot focus ' + action);
            nextJob = {result: 'pending'};
            await click(control);
            const result = element('alloy-operation');
            expectAccessible(control.disabled && document.activeElement === result, action + ' lost focus while pending');
            job.result = 'succeeded';
            if (action === 'stop') element('alloy-refresh').focus();
            else element('alloy-refresh').click();
            await wait(() => result.textContent === control.textContent.trim() + ': succeeded', 'Status polling failed', 300);
            await idle();
            expectAccessible(document.activeElement === (action === 'stop' ? element('alloy-refresh') : result),
                action + ' lost focus after polling');
        }
        check(requests.some(r => r.route === 'service/moveStorage' && r.body.target === '/var/db/fixture'), 'Storage target');
        // The last job completed. Subsequent page loads request service status without a job ID.
        job = null;
        await operations();
        await click(query('[data-clear="fleet.token"]'));
        edit(element('general.mode'), 'local');
        check(element('fleet.id').matches(':disabled') && !element('metrics.enabled').matches(':disabled'), 'Local isolation');
        for (const prefix of ['metrics.', 'logs.']) {
            await click(element('alloy-tab-local'));
            const customise = query('[data-blocks="' + prefix + '"]');
            customise.focus();
            await click(customise);
            expectAccessible(document.activeElement === element('advanced.target') && element('alloy-advanced').classList.contains('active'),
                prefix + ' Customise lost focus');
        }
        await click(element('alloy-tab-local'));
        const logs = query('[data-blocks="logs."]');
        logs.focus();
        logs.click();
        const link = query('#alloy a');
        link.focus();
        await idle();
        check(document.activeElement === link, 'Customise took focus back');
        await click(query('[data-blocks=""]'));
        check(Array.from(element('advanced.target').options).some(item => item.value === 'local.additional'), 'Local catalogue');
        await click(query('[data-add="arguments"]'));
        edit(query('[data-rows="arguments"] select'), 'cluster.enabled');
        await click(query('[data-rows="arguments"] input'));
        await click(query('[data-add="logs.files"]'));
        await undo();
        await click(query('[data-add="logs.files"]'));
        const source = query('[data-rows="logs.files"] [data-id]:last-child');
        const sourcePath = source.querySelector('[data-key="path"]');
        edit(sourcePath, '/var/log/second.log');
        for (const [message, advice] of [['unmatched_source', /no files/i], ['unreadable_source', /service account/i]]) {
            invalid = {message, field: 'logs.files.' + source.dataset.id + '.path'};
            await click(element('alloy-validate'));
            check(document.activeElement === sourcePath && sourcePath.getAttribute('aria-invalid') === 'true'
                && advice.test(element('alloy-hint').textContent), 'Log source error did not identify the second row');
        }
        invalid = null;
        await click(element('alloy-render'));
        const draft = last().body;
        check(draft.clear.join() === 'fleet.token' && Object.values(draft.alloy.arguments)[0].value === true
            && Object.keys(draft.alloy.logs.files)[0].length === 36, 'Secret clear or typed UUID row');
        check(element('alloy-document').textContent === '<b>example</b>' && !query('#alloy-document b'), 'Unsafe preview');
        await click(element('general.enabled'));
        for (const [message, advice] of [
            ['general.cert_ref', /server certificate/i], ['general.ca_ref', /client.*CA/i],
            ['general.probe_cert_ref', /client certificate/i], ['certificate', /certificate/i],
            ['general.tracing_outputs', /otelcol/i], ['metrics.collectors', /lowercase/i],
            ['metrics.textfile_dir', /absolute/i], ['arguments.graphql', /GraphQL/i],
            ['arguments.flag_or_value', /option/i], ['environment.scope', /shared/i]
        ]) {
            invalid = {message};
            await click(element('alloy-validate'));
            expectAccessible(advice.test(element('alloy-feedback').textContent)
                && (!element(message) || document.activeElement === element(message)), 'Missing advice for ' + message);
        }
        invalid = {message: 'general.port'};
        await click(element('alloy-validate'));
        check(document.activeElement === element('general.port') && element('alloy-general').classList.contains('active')
            && element('alloy-feedback').textContent.includes('65535'), 'Validation did not reveal the faulty port');
        invalid = {message: 'duration', field: 'general.shutdown'};
        await click(element('alloy-validate'));
        check(document.activeElement === element('general.shutdown')
            && element('general.shutdown').getAttribute('aria-invalid') === 'true'
            && /30s/.test(element('alloy-hint').textContent), 'Duration error did not focus and explain the matching field');
        invalid = null;
        const prior = saved.revision;
        await click(element('alloy-save'));
        check(!element('alloy-plan').hidden && !element('alloy-decision').value && last().route === 'settings/set'
            && last().body.plan_if_required === true && !last().body.alloy.general.enabled
            && saved.revision === prior, 'Disabled mode switch did not request a state decision');
        check(/disabled/i.test(element('alloy-feedback').textContent)
            && !/configuration validated/i.test(element('alloy-feedback').textContent), 'Disabled draft implied Alloy validation');
        const decisions = requests.length;
        await click(element('alloy-save'));
        const decision = element('alloy-decision');
        const descriptions = decision.getAttribute('aria-describedby').split(/\s+/);
        checkHint(decision);
        expectAccessible(descriptions.includes('alloy-state-help') && descriptions.includes('alloy-expiry'),
            'State decision hint replaced instructions');
        check(requests.length === decisions && saved.revision === prior, 'Submitted an unconfirmed state choice');
        edit(element('alloy-decision'), 'fresh');
        await click(element('alloy-save'));
        check(!element('general.enabled').checked && element('alloy-saved').textContent === saved.revision
            && saved.revision.startsWith('2222'), 'Disabled settings not saved');
        moveDisabled();
        check(settingsRequests().at(-1).route === 'settings/get' && blockOptions().includes('local.additional'),
            'Saved local block choices needed another request after save');
        await click(query('[data-blocks=""]'));
        const after = last().body.alloy;
        check(last().route === 'settings/blocks' && !('interval' in after.metrics.targets[targetId])
            && after.customisations[blockId].order === 0, 'Missing API row defaults');
        edit(query('[data-id="' + targetId + '"] [data-key=interval]'), '15s');
        await click(element('alloy-render'));
        check(last().body.alloy.metrics.targets[targetId].interval === '15s', 'Target override lost');
        expectAccessible(query('#alloy-local h2') && query('[data-rows="metrics.targets"] h3')
            && !query('#alloy h4'), 'Skipped settings heading level');
        await linkedRemoval();
        await click(element('general.enabled'));
        invalid = {message: 'invalid_configuration', field: 'base.logging'};
        await click(element('alloy-save'));
        check(document.activeElement === element('advanced.target') && element('advanced.target').value === 'base.logging',
            'Save diagnostic did not select its generated block');
        const text = query('[data-id="' + blockId + '"] [data-key=text]');
        edit(text, '// ☃\n😀x!');
        invalid = {message: 'invalid_configuration', field: 'customisations.' + blockId + '.text', line: 2, column: 6};
        await click(element('alloy-validate'));
        check(element('alloy-advanced').classList.contains('active') && document.activeElement === text
            && text.getAttribute('aria-invalid') === 'true' && text.selectionStart === text.value.indexOf('!')
            && /line 2, column 6/i.test(element('alloy-feedback').textContent), 'Block location missing');
        // Reorder the location in a synthetic translation. Keep punctuation and markup literal.
        const labels = element('alloy-messages')?.dataset;
        check(labels?.syntaxPosition, 'Missing translated editor messages');
        const original = labels.syntaxPosition;
        labels.syntaxPosition = 'Spalte %{3} <b>"%{2}"</b> & %{1}';
        await click(element('alloy-validate'));
        const hint = element('alloy-hint');
        check(hint.textContent.startsWith('Spalte 6 <b>"2"</b> & ') && !hint.children.length
            && element('alloy-feedback').textContent === hint.textContent && !element('alloy-feedback').children.length
            && text.selectionStart === text.value.indexOf('!'), 'Translated location changed text or field selection');
        labels.syntaxPosition = original;
        edit(text, '// edited');
        check(!text.hasAttribute('aria-invalid'), 'Stale validation error');
        invalid = {message: 'SYNTHETIC', field: 'metrics.targets.' + targetId + '.address'};
        await click(element('alloy-validate'));
        check(element('alloy-local').classList.contains('active')
            && document.activeElement === query('[data-id="' + targetId + '"] [data-key=address]')
            && !element('alloy-feedback').textContent.includes('SYNTHETIC'), 'Row diagnostic missing or raw error shown');
        invalid = null;
        edit(element('logs.labels'), '{SYNTHETIC');
        await click(element('alloy-validate'));
        check(document.activeElement === element('logs.labels')
            && !element('alloy-feedback').textContent.includes('SYNTHETIC'), 'Local map error echoed draft text');
        if (failure) throw failure;
        check(!accessibility.length, accessibility.join(', '));
        proof.dataset.result = 'passed';
        proof.textContent = 'Passed onboarding, keyboard tabs, single-request save, state expiry, trust, service recovery, linked row undo, typed rows, preview, disabled drafts and validation hints';
    }

    $(function () { exercise().catch(fail); });
})();
