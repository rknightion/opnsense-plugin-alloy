// SPDX-License-Identifier: BSD-2-Clause
// The native AJAX helpers attach the OPNsense session's CSRF token.
$(function () {
    'use strict';

    const root = $('#alloy');
    const field = id => $(document.getElementById(id));
    const settings = '/api/alloy/settings/';
    const service = '/api/alloy/service/';
    const collections = ['metrics.targets', 'logs.files', 'environment', 'arguments', 'customisations'];
    const maps = ['fleet.attributes', 'logs.labels', 'metrics.labels'];
    const lists = ['general.tracing_outputs', 'metrics.collectors'];
    const formFields = root.find('form :input[id]').filter(function () {
        return /^(general|fleet|metrics|logs)\./.test(this.id);
    });
    const rows = key => root.find('[data-rows="' + key + '"]');
    const mode = () => field('general.mode').val();
    let saved, plan, operation, poll;
    let dirty = false;
    let busy = false;

    function uuid() {
        // OPNsense can serve the UI over HTTP, where randomUUID is unavailable.
        if (crypto.randomUUID) return crypto.randomUUID();
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        return Array.from(bytes, (byte, i) => ([4, 6, 8, 10].includes(i) ? '-' : '')
            + byte.toString(16).padStart(2, '0')).join('');
    }

    function feedback(message, style = 'info') {
        field('alloy-feedback').attr('class', 'alert alert-' + style).text(message);
    }

    function report(error) {
        const reason = error.responseJSON?.message || error.responseJSON?.error;
        if (error.status === 409) {
            feedback('Conflict. Your edits remain here. Check the saved revision or validate a new state plan. ' +
                (reason || ''), 'warning');
        } else {
            feedback(reason || (error instanceof Error ? error.message : 'Request failed. Check access and connectivity.'), 'danger');
        }
        field('alloy-feedback')[0].scrollIntoView({block: 'nearest'});
    }

    async function editing(action) {
        if (busy) return;
        busy = true;
        field('alloy-editor').prop('disabled', true);
        controls();
        try {
            await action();
        } catch (error) {
            report(error);
        } finally {
            busy = false;
            field('alloy-editor').prop('disabled', !saved);
            controls();
        }
    }

    function controls() {
        root.find('[data-service]').prop('disabled', !saved || busy || !!operation);
        field('alloy-reload').prop('disabled', busy);
        root.find('[data-mode]').each(function () {
            this.disabled = this.dataset.mode !== mode();
        });
        root.find('[data-inactive]').each(function () {
            $(this).toggle(this.dataset.inactive !== mode());
        });
        field('general.tracing_outputs').prop('disabled', mode() === 'fleet');
        rows('customisations').children().each(function () {
            const key = this.dataset.target;
            const inactive = mode() === 'fleet' ? /^(local|metrics|logs)\./.test(key) : key.startsWith('fleet.');
            $(this).find('textarea, input').prop('disabled', inactive);
            $(this).find('small').text(inactive ? 'Inactive in this mode' : '');
        });
        root.find('[data-add="customisations"]').prop('disabled', !field('advanced.target').val());
        if (saved) showIncomplete();
    }

    function showIncomplete() {
        const missing = [];
        for (const group of mode() === 'fleet' ? ['fleet'] : ['metrics', 'logs']) {
            if (group !== 'fleet' && !field(group + '.enabled').prop('checked')) continue;
            const names = group === 'fleet' ? ['url', 'username', 'id'] : ['url', 'username'];
            for (const name of names) {
                const key = group + '.' + name;
                if (!field(key).val().trim()) missing.push(key);
            }
            const token = group + '.token';
            if (!field(token).val() && (!saved.is_set[token] || root.find('[data-clear="' + token + '"]').prop('checked'))) {
                missing.push(token);
            }
            if (group === 'metrics' && !field('metrics.host').prop('checked') && !field('metrics.self').prop('checked')
                && !rows('metrics.targets').children().length) missing.push('metric source');
            if (group === 'logs' && !rows('logs.files').children().length) missing.push('log file');
        }
        field('alloy-incomplete').text(missing.length ? 'Required to enable collection: ' + missing.join(', ') : '');
    }

    function resetReview() {
        plan = null;
        field('alloy-plan').prop('hidden', true);
        field('alloy-trust').prop('hidden', true);
        field('alloy-ack').prop('checked', false);
        field('alloy-document').empty();
    }

    function changed() {
        dirty = true;
        resetReview();
        feedback('Unsaved edits. Validate or save before applying changes.', 'warning');
        controls();
    }

    function options(select, choices, value) {
        select.empty();
        const entries = Array.isArray(choices) ? choices.map(item => [item, item]) : Object.entries(choices);
        for (const [key, label] of entries) select.append(new Option(label, key));
        if (value !== undefined && value !== null) {
            if (value && !entries.some(([key]) => key === value)) {
                select.append(new Option(value + ' (unavailable)', value));
            }
            select.val(value);
        }
        return select;
    }

    function secret(input, key) {
        const present = saved.is_set[key] === true;
        input.val('').attr('placeholder', present ? 'Stored — type to replace' : 'Not set');
        const clear = $('<input type="checkbox">').attr('data-clear', key).prop('disabled', !present);
        clear.on('change', () => input.prop('disabled', clear.prop('checked')).val(''));
        input.after($('<label class="alloy-clear">').append(clear, ' Clear stored value'));
    }

    function lines(value) {
        return value.split(/\r?\n/).map(line => line.trim()).filter(Boolean);
    }

    function formatMap(map) {
        const entries = Object.entries(map || {});
        if (entries.some(([key, value]) => key.trim() !== key || /[=\r\n]/.test(key)
            || key.startsWith('{') || /[\r\n]/.test(value))) {
            return JSON.stringify(map, null, 2);
        }
        return entries.map(([k, v]) => k + '=' + v).join('\n');
    }

    function parseMap(value, label) {
        if (value.trimStart().startsWith('{')) {
            const parsed = JSON.parse(value);
            if (Object.values(parsed).some(entry => typeof entry !== 'string')) {
                throw new Error(label + ' needs string values.');
            }
            return parsed;
        }
        const map = Object.create(null);
        for (const line of value.split(/\r?\n/)) {
            if (!line.trim()) continue;
            const i = line.indexOf('=');
            const name = line.slice(0, i).trim();
            if (i < 1 || !name || Object.hasOwn(map, name)) {
                throw new Error(label + ' needs one unique name=value pair per line.');
            }
            map[name] = line.slice(i + 1);
        }
        return map;
    }

    function inputFor(kind, value) {
        if (kind === 'bool') {
            return $('<input type="checkbox">').prop('checked', value === true);
        }
        if (Array.isArray(kind)) {
            return options($('<select class="form-control">'), kind, value);
        }
        const multi = ['map', 'body', 'list'].includes(kind);
        const input = multi ? $('<textarea class="form-control">').attr('rows', kind === 'body' ? 6 : 2)
            : $('<input class="form-control">').attr('type', kind === 'int' ? 'number' : kind === 'password' ? 'password' : 'text');
        if (kind === 'password') input.attr('autocomplete', 'new-password');
        if (kind === 'list') input.attr('placeholder', 'One value per line');
        return input.val(kind === 'map' ? formatMap(value) : kind === 'list' ? (value || []).join('\n') : value ?? '');
    }

    function addRow(key, id, data) {
        const row = $('<div class="panel panel-default">').attr('data-id', id).appendTo(rows(key));
        const body = $('<div class="panel-body">').appendTo(row);
        const remove = $('<button type="button" class="btn btn-default pull-right">Remove</button>');
        remove.on('click', () => {
            row.remove();
            changed();
        });
        body.append(remove);
        function add(name, label, kind = 'text') {
            const control = inputFor(kind, data[name]).attr('data-key', name);
            const container = $('<div class="form-group">').appendTo(body);
            const controlId = 'row-' + id + '-' + name;
            container.append($('<label>').attr('for', controlId).text(label), control.attr('id', controlId));
            if (kind === 'password') secret(control, key + '.' + id + '.' + name);
            return control;
        }
        if (key === 'metrics.targets' || key === 'logs.files') {
            body.append($('<code>').text(key + '.' + id));
            if (key === 'metrics.targets') {
                add('address', 'Scrape address (host:port)');
                const interval = add('interval', 'Scrape interval');
                if (data.interval === undefined) interval.attr('placeholder', 'Use metrics interval');
            } else {
                add('path', 'Absolute file path or glob');
            }
            add('labels', 'Labels (one name=value per line)', 'map');
        } else if (key === 'environment') {
            add('name', 'Variable name');
            add('scope', 'Export to', ['local', 'fleet', 'shared']);
            add('value', 'Value', 'password');
        } else if (key === 'arguments') {
            const flag = add('flag', 'Option', Object.keys(saved.flags));
            function valueEditor() {
                body.find('[data-key=value]').closest('.form-group').remove();
                const kind = saved.flags[flag.val()];
                add('value', 'Value (' + kind + ')', kind);
            }
            flag.on('change', () => {
                data = {};
                valueEditor();
            });
            valueEditor();
        } else {
            row.attr('data-target', data.target);
            body.append($('<code>').text(data.target), ' ', $('<small class="text-muted">'));
            add('order', 'Order', 'int').val(data.order ?? 0);
            add('text', 'Additional configuration', 'body').attr('spellcheck', 'false');
        }
    }

    function rowValues(key) {
        const previous = key.split('.').reduce((obj, k) => obj[k], saved.alloy);
        const result = Object.fromEntries(Object.keys(previous).map(id => [id, null]));
        rows(key).children().each(function () {
            const data = {};
            const id = this.dataset.id;
            if (key === 'customisations') data.target = this.dataset.target;
            $(this).find('[data-key]').each(function () {
                const name = this.dataset.key;
                if (this.type === 'password' && !this.value) return;
                if (key === 'metrics.targets' && name === 'interval' && !this.value
                    && previous[id]?.interval === undefined) return;
                if (this.type === 'checkbox') data[name] = this.checked;
                else if (this.type === 'number') data[name] = integer(this.value, name);
                else if (name === 'labels') data[name] = parseMap(this.value, key);
                else if (key === 'arguments' && name === 'value' && saved.flags[data.flag] === 'list') {
                    data[name] = lines(this.value);
                } else data[name] = this.value;
            });
            result[id] = data;
        });
        return result;
    }

    function integer(value, label) {
        if (!value.trim() || !Number.isSafeInteger(Number(value))) throw new Error(label + ' needs an integer.');
        return Number(value);
    }

    function candidate() {
        const alloy = {general: {}, fleet: {}, metrics: {}, logs: {}};
        formFields.each(function () {
            const [section, name] = this.id.split('.');
            if (this.type === 'password' && !this.value) return;
            let value = this.type === 'checkbox' ? this.checked : this.value;
            if (maps.includes(this.id)) value = parseMap(value, this.id);
            if (lists.includes(this.id)) value = lines(value);
            if (name === 'port') value = integer(value, 'Listen port');
            if (name === 'sampling_fraction') {
                if (!value.trim() || !Number.isFinite(Number(value))) throw new Error('Enter a sampling fraction.');
                value = Number(value);
            }
            alloy[section][name] = value;
        });
        for (const key of collections) {
            const [group, nested] = key.split('.');
            if (nested) alloy[group][nested] = rowValues(key);
            else alloy[group] = rowValues(key);
        }
        const clear = root.find('[data-clear]:checked').map((_, input) => input.dataset.clear).get();
        return {expected_revision: saved.revision, alloy, clear};
    }

    function updateBlocks(list, prefix = '') {
        const selector = field('advanced.target');
        const previous = selector.val();
        const keys = list.filter(key => key.startsWith(prefix)).sort();
        options(selector, keys, keys.includes(previous) ? previous : undefined);
        controls();
    }

    async function load() {
        const data = await ajaxGet(settings + 'get', {});
        if (!data.alloy || data.version !== 1) throw new Error('Unsupported settings response.');
        saved = data;
        resetReview();
        root.find('.alloy-clear').remove();
        const choices = {
            'general.mode': {fleet: 'Fleet', local: 'Local'},
            'general.stability': ['generally-available', 'public-preview', 'experimental'],
            'general.user': ['alloy', 'root'],
            'general.log_level': ['error', 'warn', 'info', 'debug'],
            'general.log_format': ['logfmt', 'json'],
            'general.cert_ref': {'': 'No TLS', ...data.certificates},
            'general.probe_cert_ref': {'': 'No client certificate', ...data.certificates},
            'general.ca_ref': {'': 'No client authentication', ...data.authorities},
            'fleet.ca_ref': {'': 'System trust store', ...data.authorities}
        };
        formFields.each(function () {
            const [section, name] = this.id.split('.');
            const value = data.alloy[section][name];
            this.disabled = false;
            if (choices[this.id]) options($(this), choices[this.id], value);
            else if (this.type === 'checkbox') this.checked = value;
            else if (this.type === 'password') secret($(this), this.id);
            else if (maps.includes(this.id)) this.value = formatMap(value);
            else if (lists.includes(this.id)) this.value = value.join('\n');
            else this.value = value;
        });
        for (const key of collections) {
            rows(key).empty();
            const values = key.split('.').reduce((obj, k) => obj[k], data.alloy);
            for (const [id, value] of Object.entries(values)) addRow(key, id, value);
        }
        field('alloy-trusted').text((data.trusted ? 'Saved trust confirmed. ' : 'Saved trust unconfirmed. ') +
            'Saved variable names: ' + data.exposed.join(', '));
        field('alloy-saved').text(saved.revision);
        dirty = false;
        feedback('Loaded saved settings.');
        updateBlocks([]);
        refresh();
        const result = await ajaxCall(settings + 'blocks', candidate());
        updateBlocks(result.blocks);
    }

    function reviewState(result) {
        plan = result.state_plan || null;
        field('alloy-plan').prop('hidden', !plan);
        if (plan) {
            const choices = {'': 'Choose an action', fresh: 'Start with empty state'};
            if (result.state_actions.includes('retain')) choices.retain = 'Keep state — destinations are unchanged';
            options(field('alloy-decision'), choices);
            feedback('Choose how to handle stored state, then save within five minutes.', 'warning');
            field('alloy-plan')[0].scrollIntoView({block: 'nearest'});
        }
    }

    async function reviewFleet(payload) {
        const {general, fleet} = payload.alloy;
        if (general.mode !== 'fleet' || !general.enabled) return true;
        const result = await ajaxCall(settings + 'blocks', payload);
        const summary = [
            'Endpoint: ' + fleet.url, 'Account: ' + fleet.username, 'Collector ID: ' + fleet.id,
            'Operating system user: ' + general.user, 'Exposed variable names: ' + result.exposed.join(', '),
            'Matching publishers may transmit any data this user can read, including exported secrets.',
            general.user === 'root' ? 'Root includes privileged firewall files and devices.' : ''
        ].join('\n');
        const view = field('alloy-exposure');
        if (field('alloy-ack').prop('checked') && view.text() === summary) {
            payload.acknowledge_fleet = true;
            return true;
        }
        field('alloy-ack').prop('checked', false);
        view.text(summary);
        field('alloy-trust').prop('hidden', false);
        feedback('Review and acknowledge Fleet access before continuing.', 'warning');
        field('alloy-trust')[0].scrollIntoView({block: 'nearest'});
        return false;
    }

    async function submit(save) {
        const payload = candidate();
        if (!await reviewFleet(payload)) return;
        if (save && plan) {
            payload.state_plan = plan;
            payload.state_action = field('alloy-decision').val();
            if (!payload.state_action) throw new Error('Choose a state action before saving.');
        }
        if (!save || !plan) {
            feedback('Validating the draft…');
            const result = await ajaxCall(settings + 'validate', payload);
            if (result.preview !== undefined) field('alloy-document').text(result.preview);
            if (result.blocks) updateBlocks(result.blocks);
            feedback('Configuration validated. Delivery has not been checked.', 'success');
            reviewState(result);
            if (!save || plan) return;
        }
        feedback('Saving settings…');
        const result = await ajaxCall(settings + 'set', payload);
        if (result.result !== 'saved') throw new Error('Save was not confirmed.');
        // A committed revision cannot be retried with the old form, even if refreshing fails.
        saved = null;
        root.find('input[type=password]').val('');
        dirty = false;
        await load();
        feedback('Saved. Apply saved settings or reboot to activate the revision.', 'success');
    }

    async function refresh() {
        clearTimeout(poll);
        const current = operation;
        try {
            const state = await ajaxGet(service + 'status', current ? {request_id: current.id} : {});
            if (operation !== current) return;
            field('alloy-status').text([
                'Process: ' + state.process, 'Ready: ' + (state.ready ? 'yes' : 'no'),
                'Health: ' + state.health, 'Fleet: ' + state.fleet, 'Delivery: ' + state.delivery
            ].join(' · '));
            field('alloy-saved').text(state.saved_revision);
            field('alloy-active').text(state.active_revision || 'None');
            field('alloy-pending').text([
                state.saved_revision !== state.active_revision && 'Saved and active revisions differ.',
                saved && state.saved_revision !== saved.revision && 'Settings changed elsewhere. Reload before editing.',
                state.restore_required && 'Restore detected. Check settings and apply again.',
                state.rejected_revision && 'Rejected revision: ' + state.rejected_revision,
                state.maintenance && 'Maintenance: ' + state.maintenance,
                state.recovery && 'Recovery: ' + state.recovery
            ].filter(Boolean).join(' '));
            if (current && state.operation?.id === current.id && state.operation.result !== 'pending') {
                operation = null;
                const ok = state.operation.result === 'succeeded';
                field('alloy-operation').attr('class', ok ? 'text-success' : 'text-danger')
                    .text(current.action + ': ' + state.operation.result);
                controls();
                if (ok && current.action === 'moveStorage' && !dirty) editing(load);
            }
        } catch {
            field('alloy-status').text('Status unavailable. Settings remain accessible.');
        }
        if (operation && Date.now() < operation.deadline) {
            poll = setTimeout(refresh, 2000);
        } else if (operation) {
            field('alloy-operation').text('Still awaiting confirmation. Refresh status to check again.');
        }
    }

    async function operate(action) {
        if (operation || !saved) return;
        if (dirty && action === 'moveStorage') throw new Error('Save or reload before moving storage.');
        if (action === 'apply' && dirty && !confirm('Apply the saved revision and leave your unsaved edits here?')) return;
        const id = uuid();
        const payload = {expected_revision: saved.revision, request_id: id};
        if (action === 'moveStorage') {
            payload.target = field('alloy-storage').val();
            if (!payload.target.startsWith('/')) throw new Error('Enter the absolute path of an empty directory.');
            if (!confirm('Move storage and interrupt collection if the service is running?')) return;
        }
        const result = await ajaxCall(service + action, payload);
        operation = {id: result.operation_id, action, deadline: Date.now() + 300000};
        field('alloy-operation').attr('class', 'text-info').text(action + ': ' + result.result);
        refresh();
    }

    root.on('submit', 'form', event => event.preventDefault());
    root.on('input change', 'input, textarea, select', function () {
        if (['alloy-storage', 'alloy-ack', 'alloy-decision', 'advanced.target'].includes(this.id)) return;
        if (this.id === 'general.mode') updateBlocks([]);
        changed();
    });
    root.on('click', '[data-add]', function () {
        const key = this.dataset.add;
        const target = field('advanced.target').val();
        const siblings = rows(key).children().filter(function () { return this.dataset.target === target; });
        const orders = siblings.find('[data-key=order]').map((_, input) => Number(input.value)).get();
        const initial = {
            'metrics.targets': {interval: field('metrics.interval').val()},
            environment: {scope: mode()},
            customisations: {target, order: Math.max(0, ...orders) + 1}
        };
        addRow(key, uuid(), initial[key] || {});
        changed();
        rows(key).children().last().find('[data-key]').first().trigger('focus');
    });
    root.on('click', '[data-blocks]', function () {
        editing(async () => {
            const result = await ajaxCall(settings + 'blocks', candidate());
            updateBlocks(result.blocks, this.dataset.blocks);
            root.find('a[href="#alloy-advanced"]').tab('show');
            feedback(field('advanced.target').val() ? 'Choose a block to customise.' : 'Enable a source or destination first.');
        });
    });
    root.on('click', '[data-service]', function () {
        editing(() => operate(this.dataset.service));
    });
    field('alloy-refresh').on('click', refresh);
    function preview() {
        if (!saved) return;
        editing(async () => {
            const result = await ajaxCall(settings + 'preview', candidate());
            field('alloy-document').text(result.preview);
        });
    }
    field('alloy-render').on('click', preview);
    root.find('a[href="#alloy-preview"]').on('shown.bs.tab', preview);
    root.find('a[href="#alloy-advanced"]').on('shown.bs.tab', () => {
        if (!saved || field('advanced.target').val()) return;
        editing(async () => updateBlocks((await ajaxCall(settings + 'blocks', candidate())).blocks));
    });
    field('alloy-save').on('click', () => editing(() => submit(true)));
    field('alloy-validate').on('click', () => editing(() => submit(false)));
    field('alloy-reload').on('click', () => {
        if (!dirty || confirm('Discard unsaved settings and load the saved revision?')) editing(load);
    });
    editing(load);
});
