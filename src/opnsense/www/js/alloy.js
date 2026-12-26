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
    let recoverable = false;
    let maintenance = false;
    let statusRead = 0;
    let availableBlocks = [];

    // Display only local guidance. Arbitrary server messages and JSON parser errors can contain draft values.
    const httpAuthHint = 'Set both the HTTP username and password, or clear both.';
    const hints = {
        'general.http_user': httpAuthHint,
        'general.port': 'Enter a listen port from 1 to 65535.',
        'general.address': 'Enter an IPv4 or IPv6 listen address.',
        'general.storage': 'Choose an absolute storage directory.',
        'general.sampling_fraction': 'Enter a sampling fraction from 0 to 1.',
        'general.stop_timeout': 'Allow more time than the component shutdown deadline.',
        'general.http_password': httpAuthHint,
        'general.probe_cert_ref': 'For mutual TLS, choose a separate client certificate signed by the selected CA.',
        'fleet.url': 'Enter an HTTPS Fleet endpoint without embedded credentials.',
        'fleet.id': 'Enter a unique collector ID.',
        'fleet.username': 'Enter the Fleet Management account ID.',
        'fleet.token': 'Set the Fleet Management token.',
        'fleet.poll': 'Use a Fleet poll interval of at least 10 seconds.',
        'fleet.attributes': 'Use string values and avoid attribute names starting with collector.',
        'fleet.acknowledgement_required': 'Review and confirm Fleet access, then validate again.',
        'metrics.sources': 'Enable host or self metrics, or add a scrape target.',
        'metrics.url': 'Enter the remote write URL without embedded credentials.',
        'metrics.username': 'Enter the remote write username.',
        'metrics.token': 'Set the remote write token.',
        'metrics.targets.address': 'Enter a scrape address as host:port and remove any __address__ label.',
        'logs.sources': 'Add a log file or disable log collection.',
        'logs.url': 'Enter the Loki write URL without embedded credentials.',
        'logs.username': 'Enter the Loki username.',
        'logs.token': 'Set the Loki token.',
        'logs.files.path': 'Enter an absolute path or glob and remove any __path__ label.',
        'arguments.stability': 'Remove the experimental option or select experimental stability.',
        'arguments.duplicate': 'Use each startup option only once.',
        'environment.duplicate': 'Give exported variables distinct names.',
        'environment.name': 'Choose a non-reserved variable name using letters, digits and underscores.',
        'customisations.order': 'Use a different order number for each addition to the same block.',
        'customisations.target': 'Choose an available block and move this addition to it.',
        'customisations.dangling': 'Restore the source or remove the addition that refers to it.',
        'fragment.braces': 'Close each open brace in the additional configuration.',
        'fragment.escape': 'Remove the closing brace that closes the surrounding block.',
        'fragment.string': 'Close the quoted string in the additional configuration.',
        'fragment.comment': 'Close the comment in the additional configuration.',
        'fragment.reserved': 'Choose a component name outside the reserved OPNsense names.',
        'fragment.tls': 'Remove insecure_skip_verify from the Fleet configuration.',
        duration: 'Enter a positive duration with a unit, such as 30s.',
        invalid_configuration: 'Alloy rejected the configuration. Check the syntax and component settings.',
        unreadable_source: 'Check that the Alloy service account can read the configured sources.',
        backend_unavailable: 'The Alloy backend is unavailable. Check configd and refresh status.',
        denied: 'Alloy settings require a full administrator with write access.',
        apply_required: 'Use Apply saved settings before starting the service or moving storage.',
        restore_required: 'Check the restored settings, then use Apply saved settings.',
        move_required: 'Use Move storage to change an existing storage directory.',
        unsafe_move: 'Check storage ownership and choose a safe, empty destination.',
        busy: 'Another operation is in progress. Refresh status before continuing.',
        maintenance: 'Wait for package maintenance to finish and refresh status.',
        recovery_required: 'Refresh status and follow the recovery instructions.',
        no_recovery: 'There is no operation to recover. Refresh status.',
        handover: 'Complete the existing collector handover before continuing.',
        stale: 'Settings changed elsewhere. Reload the saved settings before continuing.',
        stale_revision: 'Settings changed elsewhere. Reload the saved settings before continuing.',
        state_conflict: 'Validate again and review the new state decision.'
    };

    class FormError extends Error {
        constructor(message, control) {
            super(message);
            this.control = control;
        }
    }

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

    function findControl(key) {
        if (typeof key !== 'string') return $();
        const input = formFields.filter((_, item) => item.id === key);
        if (input.length) return input;
        if (key === 'arguments.stability') return field('general.stability');
        if (key === 'metrics.sources') return field('metrics.host');
        if (key === 'logs.sources') return root.find('[data-add="logs.files"]');
        const group = collections.find(name => key.startsWith(name + '.'));
        if (!group) return $();
        const parts = key.slice(group.length + 1).split('.');
        const items = rows(group).children();
        const row = parts.length > 1 ? items.filter((_, item) => item.dataset.id === parts[0]) : items;
        const name = parts.at(-1);
        if (row.length === 1) {
            const match = row.find('[data-key]').filter((_, item) => item.dataset.key === name);
            if (match.length) return match;
            return group === 'customisations' ? row.find('textarea') : row.find('[data-key]').first();
        }
        return root.find('[data-add="' + group + '"]');
    }

    function clearHint() {
        root.find('[aria-errormessage="alloy-hint"]').removeAttr('aria-invalid aria-errormessage');
        field('alloy-hint').remove();
    }

    function report(error) {
        const data = error.responseJSON || {};
        const code = data.message || data.error;
        let input = error instanceof FormError ? $(error.control) : findControl(data.field || code);
        let message = error instanceof FormError ? error.message
            : typeof code === 'string' && Object.hasOwn(hints, code) ? hints[code]
            : error.status === 422 ? 'Check the draft settings and validate again.'
            : error.status === 409 ? 'Refresh status and validate again before continuing.'
            : 'Request failed. Check access and connectivity.';
        if (error.status === 409) message = 'Conflict. Your edits remain here. ' + message;
        if (availableBlocks.includes(data.field)) {
            message += ' Check block ' + data.field + '.';
            if (!input.length) {
                updateBlocks(availableBlocks);
                input = field('advanced.target').val(data.field);
            }
        }
        if (input.is(':disabled')) {
            const clear = input.next('.alloy-clear').find('input:checked');
            input = clear.length ? clear : field('general.mode');
            if (!clear.length) message += ' Switch modes to edit the inactive settings.';
        }
        if (input.length) {
            const pane = input.closest('.tab-pane').attr('id');
            if (pane) root.find('a[href="#' + pane + '"]').tab('show');
            const section = input.closest('tbody.collapsible');
            section.show().children('tr').children('td').show();
            section.prev('thead').find('.fa-angle-right').removeClass('fa-angle-right').addClass('fa-angle-down');
            input.closest('details').prop('open', true);
            if (input.is('textarea') && Number.isSafeInteger(data.line) && data.line > 0) {
                const parts = input.val().split('\n');
                const column = Number.isSafeInteger(data.column) && data.column > 0 ? data.column : 1;
                if (data.line <= parts.length) {
                    // Alloy counts UTF-8 bytes. Textarea selections use UTF-16 code units.
                    const bytes = new TextEncoder().encode(parts[data.line - 1]);
                    const offset = parts.slice(0, data.line - 1).reduce((n, line) => n + line.length + 1, 0)
                        + new TextDecoder().decode(bytes.subarray(0, column - 1)).length;
                    input[0].setSelectionRange(offset, offset);
                    message += ' Line ' + data.line + ', column ' + column + '.';
                }
            }
            input.attr({'aria-invalid': 'true', 'aria-errormessage': 'alloy-hint'})
                .after($('<div id="alloy-hint" class="text-danger">').text(message));
        }
        feedback(message, error.status === 409 ? 'warning' : 'danger');
        if (input.length) input[0].focus();
        (input[0] || field('alloy-feedback')[0]).scrollIntoView({block: 'center'});
    }

    async function editing(action) {
        if (busy) return;
        busy = true;
        clearHint();
        field('alloy-editor').prop('disabled', true);
        controls();
        try {
            await action();
        } catch (error) {
            // Focus is ignored while an ancestor fieldset is disabled.
            field('alloy-editor').prop('disabled', !saved);
            report(error);
        } finally {
            busy = false;
            field('alloy-editor').prop('disabled', !saved);
            controls();
        }
    }

    function controls() {
        const locked = !saved || busy || !!(operation && !operation.unconfirmed);
        root.find('[data-service]').prop('disabled', locked);
        if (maintenance || recoverable) {
            root.find('[data-service]').not('[data-service="stop"]').prop('disabled', true);
        }
        root.find('[data-service="recover"]').prop('hidden', !recoverable).prop('disabled', locked || !recoverable);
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
            const title = {fleet: 'Fleet', metrics: 'Metrics', logs: 'Logs'}[group];
            const names = group === 'fleet' ? ['url', 'username', 'id'] : ['url', 'username'];
            for (const name of names) {
                const key = group + '.' + name;
                if (!field(key).val().trim()) {
                    missing.push(title + ' ' + ({url: 'URL', username: 'account', id: 'collector ID'})[name]);
                }
            }
            const token = group + '.token';
            if (!field(token).val() && (!saved.is_set[token] || root.find('[data-clear="' + token + '"]').prop('checked'))) {
                missing.push(title + ' token');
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
        clearHint();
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

    function parseMap(control) {
        const value = control.value;
        if (value.trimStart().startsWith('{')) {
            let parsed;
            try {
                parsed = JSON.parse(value);
            } catch {
                throw new FormError('Enter a valid JSON object or one name=value pair per line.', control);
            }
            if (Object.values(parsed).some(entry => typeof entry !== 'string')) {
                throw new FormError('Use string values in this JSON object.', control);
            }
            return parsed;
        }
        const map = Object.create(null);
        for (const line of value.split(/\r?\n/)) {
            if (!line.trim()) continue;
            const i = line.indexOf('=');
            const name = line.slice(0, i).trim();
            if (i < 1 || !name || Object.hasOwn(map, name)) {
                throw new FormError('Enter one unique name=value pair per line.', control);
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
                else if (this.type === 'number') data[name] = integer(this);
                else if (name === 'labels') data[name] = parseMap(this);
                else if (key === 'arguments' && name === 'value' && saved.flags[data.flag] === 'list') {
                    data[name] = lines(this.value);
                } else data[name] = this.value;
            });
            result[id] = data;
        });
        return result;
    }

    function integer(control) {
        if (!control.value.trim() || !Number.isSafeInteger(Number(control.value))) {
            throw new FormError('Enter a whole number.', control);
        }
        return Number(control.value);
    }

    function candidate() {
        const alloy = {general: {}, fleet: {}, metrics: {}, logs: {}};
        formFields.each(function () {
            const [section, name] = this.id.split('.');
            if (this.type === 'password' && !this.value) return;
            let value = this.type === 'checkbox' ? this.checked : this.value;
            if (maps.includes(this.id)) value = parseMap(this);
            if (lists.includes(this.id)) value = lines(value);
            if (name === 'port') value = integer(this);
            if (name === 'sampling_fraction') {
                if (!value.trim() || !Number.isFinite(Number(value))) {
                    throw new FormError(hints[this.id], this);
                }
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
        availableBlocks = list;
        const selector = field('advanced.target');
        const previous = selector.val();
        const keys = list.filter(key => key.startsWith(prefix)).sort();
        options(selector, keys, keys.includes(previous) ? previous : undefined);
        controls();
    }

    async function load() {
        const data = await ajaxGet(settings + 'get', {});
        if (!data.alloy || data.version !== 1) throw new FormError('Unsupported settings response.');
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
            if (!payload.state_action) throw new FormError('Choose a state action before saving.', field('alloy-decision')[0]);
        }
        if (!save || !plan) {
            feedback('Validating the draft…');
            let result;
            try {
                result = await ajaxCall(settings + 'validate', payload);
            } catch (error) {
                // Local edits can add a generated block since the catalogue was last opened.
                const {field: target, message} = error.responseJSON || {};
                if (message === 'invalid_configuration' && typeof target === 'string'
                    && !target.startsWith('customisations.') && !availableBlocks.includes(target)) {
                    try {
                        updateBlocks((await ajaxCall(settings + 'blocks', payload)).blocks);
                    } catch {
                        // Keep the original validation error when the catalogue cannot be refreshed.
                    }
                }
                throw error;
            }
            if (result.preview !== undefined) field('alloy-document').text(result.preview);
            if (result.blocks) updateBlocks(result.blocks);
            reviewState(result);
            const checked = result.validated === true
                ? 'Alloy validated the configuration. Delivery has not been checked.'
                : result.validated === false ? 'Settings checked. Alloy is disabled, so runtime validation was skipped.'
                : 'Settings checked. Runtime validation was not confirmed.';
            feedback(checked + (plan ? ' Choose how to handle stored state, then save within five minutes.' : ''),
                plan ? 'warning' : 'success');
            if (!save || plan) return;
        }
        feedback('Saving settings…');
        const result = await ajaxCall(settings + 'set', payload);
        if (result.result !== 'saved') throw new FormError('Save was not confirmed.');
        // A committed revision cannot be retried with the old form, even if refreshing fails.
        saved = null;
        root.find('input[type=password]').val('');
        dirty = false;
        await load();
        feedback('Saved. ' + (payload.alloy.general.enabled ? '' : 'Alloy is disabled. Runtime validation was skipped. ') +
            'Apply saved settings or reboot to activate the revision.', 'success');
    }

    // A dropped connection must not leave the form disabled indefinitely. Aborting a request
    // only ends the browser's wait. The original request ID is still needed to check its outcome.
    async function serviceRequest(request) {
        const timeout = setTimeout(() => request.abort(), 30000);
        try {
            return await request;
        } finally {
            clearTimeout(timeout);
        }
    }

    function showResult(action, job) {
        const results = {
            'failed-restored': 'The previous configuration was restored. Check the rejected revision before applying again.',
            'failed-stopped': 'Alloy is stopped. Check the saved settings and recovery instructions.',
            'failed-stopping': 'Alloy could not stop safely. Check the process and refresh status before continuing.',
            conflict: 'The operation conflicted with another change. Refresh status before continuing.',
            failed: 'The operation failed. Check service status and the system log.'
        };
        const ok = job.result === 'succeeded';
        const reason = Object.hasOwn(hints, job.reason) ? hints[job.reason]
            : Object.hasOwn(results, job.result) ? results[job.result] : results.failed;
        field('alloy-operation').attr('class', ok ? 'text-success' : 'text-danger')
            .text(action + ': ' + (ok ? 'succeeded' : reason));
    }

    async function refresh() {
        clearTimeout(poll);
        const read = ++statusRead;
        const current = operation;
        try {
            const state = await serviceRequest(ajaxGet(service + 'status', current ? {request_id: current.id} : {}));
            if (read !== statusRead || operation !== current) return;
            maintenance = !!state.maintenance;
            recoverable = state.recoverable === true && !maintenance;
            field('alloy-status').text([
                'Process: ' + state.process, 'Ready: ' + (state.ready ? 'yes' : 'no'),
                'Health: ' + state.health,
                'Fleet: ' + (state.fleet === 'not-applicable' ? 'not applicable' : state.fleet),
                'Delivery counters: ' + (state.delivery === 'loss-reported' ? 'loss reported' : state.delivery)
            ].join(' · '));
            field('alloy-debug-help').prop('hidden', !state.live_debugging || !state.ready);
            field('alloy-saved').text(state.saved_revision);
            field('alloy-active').text(state.active_revision || 'None');
            field('alloy-pending').text([
                state.saved_revision !== state.active_revision && 'Saved and active revisions differ.',
                saved && state.saved_revision !== saved.revision && 'Settings changed elsewhere. Reload before editing.',
                state.restore_required && !maintenance && !recoverable && 'Restore detected. Check settings and apply again.',
                state.rejected_revision && 'Rejected revision: ' + state.rejected_revision,
                state.process === 'orphaned' && 'Alloy lost its supervisor. Use Stop to clear the orphaned process before restarting.',
                state.maintenance === 'rollback-required'
                    ? 'Package rollback requires an offline restore. Wait for package management to exit and follow the package recovery guide.'
                    : state.maintenance && 'Package maintenance is in progress. Refresh status when it finishes.',
                recoverable && (state.recovery === 'committed'
                    ? 'An operation committed but cleanup was interrupted. Recover to finish cleanup.'
                    : 'An operation was interrupted. Recover to roll back using the service journal. Collection may be interrupted.'),
                state.recovery && !recoverable && !state.maintenance && 'Service changes are in progress. Refresh status to check again.'
            ].filter(Boolean).join(' '));
            if (current && state.operation?.id === current.id && state.operation.result && state.operation.result !== 'pending') {
                operation = null;
                showResult(current.action, state.operation);
                if (state.operation.result === 'succeeded' && !dirty &&
                    (current.action === 'moveStorage' || (current.action === 'recover' && state.saved_revision !== saved?.revision))) {
                    editing(load);
                }
            } else if (current && (!state.operation || (recoverable && current.action !== 'recover'))) {
                current.unconfirmed = true;
            }
        } catch {
            if (read !== statusRead || operation !== current) return;
            recoverable = false;
            field('alloy-debug-help').prop('hidden', true);
            field('alloy-status').text('Status unavailable. Settings remain accessible.');
        }
        if (operation && !operation.unconfirmed && Date.now() < operation.deadline) {
            poll = setTimeout(refresh, 2000);
        } else if (operation) {
            operation.unconfirmed = true;
            field('alloy-operation').attr('class', 'text-warning').text(operation.action +
                ' is unconfirmed. Use Refresh status to check the original request. It may still be running.');
        }
        controls();
    }

    async function operate(action) {
        if (!saved || (operation && !operation.unconfirmed) || (action === 'recover' && !recoverable)) return;
        if (dirty && action === 'moveStorage') throw new FormError('Save or reload before moving storage.');
        if (operation && !confirm('The previous operation is unconfirmed. Stop tracking it and submit a new request?')) return;
        if (action === 'apply' && dirty && !confirm('Apply the saved revision and leave your unsaved edits here?')) return;
        if (action === 'recover' && !confirm('Recover the interrupted service operation? This finishes committed cleanup or rolls back an incomplete change and may interrupt collection.')) return;
        const id = uuid();
        const payload = {expected_revision: saved.revision, request_id: id};
        if (action === 'moveStorage') {
            payload.target = field('alloy-storage').val();
            if (!payload.target.startsWith('/')) {
                throw new FormError('Enter the absolute path of an empty directory.', field('alloy-storage')[0]);
            }
            if (!confirm('Move storage and interrupt collection if the service is running?')) return;
        }
        let accepted = false;
        try {
            const result = await serviceRequest(ajaxCall(service + action, payload));
            accepted = result?.operation_id === id;
        } catch (error) {
            if (error.status >= 400 && error.status < 500) throw error;
        }
        operation = {id, action, deadline: Date.now() + 300000};
        field('alloy-operation').attr('class', 'text-info')
            .text(action + (accepted ? ': pending' : ' response lost. Checking the original request…'));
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
