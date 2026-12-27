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
    const tabs = root.find('#maintabs [role=tab]');
    const removed = [];
    let planDeadline, planTimer, focusAfter;
    let saved, plan, operation, poll;
    let dirty = false;
    let busy = false;
    let recoverable = false;
    let maintenance = false;
    let statusRequest;
    let refreshPending = false;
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
        'general.cert_ref': 'Choose a server certificate with its private key before enabling client authentication.',
        'general.ca_ref': 'Choose the client CA that signed the readiness probe certificate.',
        'general.tracing_outputs': 'Enter one component input per line, such as otelcol.exporter.otlp.example.input.',
        'general.probe_cert_ref': 'For mutual TLS, choose a separate client certificate signed by the selected CA.',
        'fleet.url': 'Enter an HTTPS Fleet endpoint without embedded credentials.',
        'fleet.id': 'Enter a unique collector ID.',
        'fleet.username': 'Enter the Fleet Management account ID.',
        'fleet.token': 'Set the Fleet Management token.',
        'fleet.poll': 'Use a Fleet poll interval of at least 10 seconds.',
        'fleet.attributes': 'Use string values and avoid attribute names starting with collector.',
        'fleet.acknowledgement_required': 'Review and confirm Fleet access, then validate again.',
        'metrics.collectors': 'Enter one collector per line using lowercase letters, digits and underscores.',
        'metrics.textfile_dir': 'Enter an absolute directory without wildcards or .. segments, or leave it blank.',
        'metrics.labels.instance': 'Use a string for the instance label.',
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
        'arguments.graphql': 'Enable the GraphQL server or disable its playground.',
        'arguments.flag_or_value': 'Choose a supported startup option and enter a value of the indicated type.',
        'environment.scope': 'Export the variable to local, fleet or shared.',
        'arguments.stability': 'Remove the experimental option or select experimental stability.',
        'arguments.duplicate': 'Use each startup option only once.',
        'environment.duplicate': 'Give exported variables distinct names.',
        'environment.name': 'Choose a non-reserved variable name using letters, digits and underscores.',
        'customisations.order': 'Use a different order number for each addition to the same block.',
        'customisations.target': 'Choose an available block and move this addition to it.',
        'customisations.dangling': 'Restore the source or remove the addition that refers to it.',
        'fragment.braces': 'Close each open brace in the additional configuration.',
        'fragment.escape': 'Remove the closing brace that closes the surrounding block.',
        'fragment.newline': 'Use LF or CRLF line endings in the additional configuration.',
        'fragment.string': 'Close the string. Keep double-quoted strings on one line or use backticks for multiline text.',
        'fragment.comment': 'Close the comment in the additional configuration.',
        'fragment.reserved': 'Choose a component name outside the reserved OPNsense names.',
        'fragment.tls': 'Remove insecure_skip_verify from the Fleet configuration.',
        certificate: 'Check that the selected certificates and authorities are still available in the trust store.',
        labels: 'Use string values and label names starting with a letter or underscore, followed by letters, digits or underscores.',
        'request.size': 'Reduce the submitted settings to at most 2 MiB.',
        'model.size': 'Reduce the saved configuration to at most 1 MiB.',
        'customisations.text': 'Limit each configuration addition to 64 KiB.',
        request: 'Check the request format and reload the saved settings after preserving your edits.',
        duration: 'Enter a positive duration with a unit, such as 30s.',
        invalid_configuration: 'Alloy rejected the configuration. Check the syntax and component settings.',
        unmatched_source: 'No files matched this path. Check the file name or glob and try again.',
        unreadable_source: 'Check that the service account can traverse each parent directory and read every matching file.',
        backend_unavailable: 'The Alloy backend is unavailable. Check configd and refresh status.',
        denied: 'Alloy settings require a full administrator with write access.',
        apply_required: 'Use Apply saved settings before starting the service or moving storage.',
        restore_required: 'Check the restored settings, then use Apply saved settings.',
        move_required: 'Use Move storage to change an existing storage directory.',
        unsafe_move: 'Check storage ownership and choose a safe, empty destination.',
        insufficient_space: 'The target needs enough free space for the queue and a reserve of 5% or 16 MiB, whichever is larger.',
        space_unavailable: 'Could not check free space. Verify the target filesystem is mounted and accessible.',
        copy_failed: 'The storage copy failed. Keep any partial copy offline and use a fresh, empty target.',
        storage_failed: 'Check storage ownership, permissions and the service account.',
        move_failed: 'Check the saved storage path and keep the unused copy offline.',
        preflight_failed: 'Check the active configuration and the plugin state directory.',
        validation_failed: 'Validate the saved settings and check the configured sources.',
        activation_failed: 'Check the active revision and whether recovery is required.',
        commit_failed: 'Check the saved and active revisions and any recovery message.',
        stop_failed: 'Check the supervisor and collector before retrying.',
        start_failed: 'Check the listener, service account and readiness.',
        recovery_failed: 'Preserve the journal and follow the recovery instructions.',
        interrupted: 'An interrupted operation was recovered. Check the active revision.',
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
        const region = field('alloy-feedback').attr('class', 'alert alert-' + style);
        if (region.text() !== message) region.text(message);
    }

    // Activation is manual because Preview and Advanced can issue requests.
    tabs.on('keydown', function (event) {
        if (event.altKey || event.ctrlKey || event.metaKey) return;
        const here = tabs.index(this);
        const destination = {
            ArrowRight: (here + 1) % tabs.length, ArrowLeft: (here + tabs.length - 1) % tabs.length,
            Home: 0, End: tabs.length - 1
        };
        if (Object.hasOwn(destination, event.key)) {
            event.preventDefault();
            tabs.attr('tabindex', '-1').eq(destination[event.key]).attr('tabindex', '0').trigger('focus');
        } else if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            $(this).tab('show');
        }
    }).on('shown.bs.tab', function () {
        tabs.attr({'aria-selected': 'false', tabindex: '-1'});
        $(this).attr({'aria-selected': 'true', tabindex: '0'});
    }).on('focusout', event => {
        if (!tabs.is(event.relatedTarget)) {
            tabs.attr('tabindex', '-1').filter('[aria-selected=true]').attr('tabindex', '0');
        }
    });

    function reveal(input) {
        const pane = input.closest('.tab-pane').attr('id');
        if (pane) root.find('a[href="#' + pane + '"]').tab('show');
        const section = input.closest('tbody.collapsible');
        section.show().children('tr').children('td').show();
        section.prev('thead').find('.fa-angle-right').removeClass('fa-angle-right').addClass('fa-angle-down');
        section.prev('thead').find('[role=button]').attr('aria-expanded', 'true');
        input.closest('details').prop('open', true);
    }

    // Native form headers collapse by mouse. Use the same sections and icons for keyboard access.
    root.find('tbody.collapsible').each(function (index) {
        const section = $(this);
        const header = section.prev('thead');
        if (!header.length) return;
        const id = 'alloy-section-' + index;
        section.attr('id', id);
        const toggle = header.find('th > div').first().attr({
            role: 'button', tabindex: '0', 'aria-controls': id, 'aria-expanded': section.css('display') !== 'none'
        });
        header.on('click', () => toggle.attr('aria-expanded', toggle.attr('aria-expanded') !== 'true'));
        toggle.on('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                header.trigger('click');
            }
        });
    });

    function focusControl(input) {
        if (!input.length) return;
        reveal(input);
        if (busy) focusAfter = input[0];
        else input[0].focus();
    }

    function findControl(key) {
        if (typeof key !== 'string') return $();
        const input = formFields.filter((_, item) => item.id === key);
        if (input.length) return input;
        if (key === 'fleet.acknowledgement_required') return field('alloy-ack');
        if (key === 'metrics.labels.instance') return field('metrics.labels');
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
        root.find('[aria-errormessage="alloy-hint"]').each(function () {
            const ids = (this.getAttribute('aria-describedby') || '').split(/\s+/).filter(id => id && id !== 'alloy-hint');
            $(this).removeAttr('aria-invalid aria-errormessage').attr('aria-describedby', ids.join(' ') || null);
        });
        field('alloy-hint').remove();
    }

    function report(error) {
        const data = error.responseJSON || {};
        const code = data.message || data.error;
        if (code === 'state_conflict' && plan) expirePlan();
        let input = error instanceof FormError ? $(error.control) : findControl(data.field || code);
        let message = error instanceof FormError ? error.message
            : typeof code === 'string' && Object.hasOwn(hints, code) ? hints[code]
            : error.status === 422 ? 'Check the draft settings and validate again.'
            : error.status === 409 ? 'Refresh status and validate again before continuing.'
            : 'Request failed. Check access and connectivity.';
        if (error.status === 409) message = 'Conflict. Your edits remain here. ' + message;
        if (availableBlocks.includes(data.field)) {
            message += ' Check block ' + blockName(data.field) + '.';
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
            reveal(input);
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
            if (input.is('#alloy-ack')) input.prop('checked', false);
            const described = input.attr('aria-describedby') || '';
            input.attr({'aria-invalid': 'true', 'aria-errormessage': 'alloy-hint',
                'aria-describedby': (described + ' alloy-hint').trim()});
            const label = input.closest('label');
            (label.length ? label : input).after($('<div id="alloy-hint" class="text-danger">').text(message));
        }
        feedback(message, error.status === 409 ? 'warning' : 'danger');
        if (input.length) input[0].focus();
        (input[0] || field('alloy-feedback')[0]).scrollIntoView({block: 'center'});
    }

    async function editing(action) {
        if (busy) return;
        const previous = document.activeElement;
        focusAfter = null;
        busy = true;
        clearHint();
        field('alloy-editor').attr('aria-busy', 'true').prop('disabled', true);
        controls();
        try {
            await action();
        } catch (error) {
            // Focus is ignored while an ancestor fieldset is disabled.
            focusAfter = null;
            field('alloy-editor').prop('disabled', !saved);
            report(error);
        } finally {
            busy = false;
            field('alloy-editor').attr('aria-busy', 'false').prop('disabled', !saved);
            controls();
            if (focusAfter) focusAfter.focus();
            else if (previous.matches('[data-service]:disabled') &&
                (document.activeElement === document.body || document.activeElement === previous)) {
                // The trigger may stay disabled or disappear. Polls update this same node in place.
                field('alloy-operation')[0].focus();
            } else if (document.activeElement === document.body && root[0].contains(previous)) previous.focus();
        }
    }

    function controls() {
        const locked = !saved || busy || !!(operation && !operation.unconfirmed);
        root.find('[data-service]').prop('disabled', locked);
        if (maintenance || recoverable) {
            root.find('[data-service]').not('[data-service="stop"]').prop('disabled', true);
        }
        const moveDisabled = saved?.alloy.general.enabled === false;
        field('alloy-move-disabled').prop('hidden', !moveDisabled);
        const move = root.find('[data-service="moveStorage"]');
        if (moveDisabled) move.prop('disabled', true).attr('aria-describedby', 'alloy-move-disabled');
        else move.removeAttr('aria-describedby');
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
        const fleet = mode() === 'fleet';
        const note = fleet ? 'Draft mode is Fleet. Fleet owns all pipelines. Local settings are retained and inactive.'
            : 'Draft mode is Local. Pipelines are built here. Fleet settings are retained and inactive.';
        if (field('alloy-mode').text() !== note) field('alloy-mode').text(note);
        for (const group of fleet ? ['fleet'] : ['metrics', 'logs']) {
            if (group !== 'fleet' && !field(group + '.enabled').prop('checked')) continue;
            const names = {
                fleet: {url: 'Fleet HTTPS endpoint', username: 'Fleet account ID', id: 'Collector ID'},
                metrics: {url: 'Prometheus remote write URL', username: 'Metrics username'},
                logs: {url: 'Loki push URL', username: 'Logs username'}
            };
            for (const [name, label] of Object.entries(names[group])) {
                const key = group + '.' + name;
                if (!field(key).val().trim()) missing.push([key, label]);
            }
            const token = group + '.token';
            if (!field(token).val() && (!saved.is_set[token] || root.find('[data-clear="' + token + '"]').prop('checked'))) {
                missing.push([token, {fleet: 'Enrolment token', metrics: 'Metrics write token', logs: 'Logs write token'}[group]]);
            }
            if (group === 'metrics' && !field('metrics.host').prop('checked') && !field('metrics.self').prop('checked')
                && !rows('metrics.targets').children().length) missing.push(['metrics.sources', 'Choose a metric source']);
            if (group === 'logs' && !rows('logs.files').children().length) missing.push(['logs.sources', 'Add a log file']);
            if (group !== 'fleet') {
                const key = group === 'metrics' ? 'metrics.targets' : 'logs.files';
                const name = group === 'metrics' ? 'address' : 'path';
                rows(key).children().each(function (index) {
                    if (!$(this).find('[data-key="' + name + '"]').val().trim()) {
                        missing.push([key + '.' + this.dataset.id + '.' + name, rowTitle(key, index) + ' ' + name]);
                    }
                });
            }
        }
        const region = field('alloy-incomplete');
        const signature = JSON.stringify(missing);
        if (region.data('signature') === signature) return;
        region.data('signature', signature).empty();
        if (missing.length) {
            region.append($('<strong>').text('Required for collection'));
            for (const [key, label] of missing) {
                region.append($('<button type="button" class="btn btn-link">').text(label).attr('data-required', key));
            }
        }
    }

    root.on('click', '[data-required]', function () {
        const input = findControl(this.dataset.required);
        focusControl(input.is(':disabled') ? input.next('.alloy-clear').find('input') : input);
    });
    root.on('click', '[data-setup]', function () {
        const choice = this.dataset.setup;
        if (choice !== mode()) field('general.mode').val(choice).trigger('change');
        focusControl(field(choice === 'fleet' ? 'fleet.url' : 'metrics.enabled'));
    });

    function resetReview() {
        reviewState({});
        field('alloy-trust').prop('hidden', true);
        field('alloy-ack').prop('checked', false);
        field('alloy-document').empty();
        field('alloy-preview-status').empty();
    }

    function changed() {
        clearHint();
        dirty = true;
        resetReview();
        feedback('Unsaved edits. Save before applying these changes.', 'warning');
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
        const name = input.attr('aria-label');
        if (name) clear.attr('aria-label', 'Clear stored value for ' + name);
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

    function rowTitle(key, index) {
        const names = {
            'metrics.targets': 'Scrape target', 'logs.files': 'Log file', environment: 'Environment variable',
            arguments: 'Startup option', customisations: 'Configuration addition'
        };
        return names[key] + ' ' + (index + 1);
    }

    function blockName(target) {
        return target.replace(/^(metrics\.targets|logs\.files)\.([^.]+)\./, (_, key, id) => {
            const index = rows(key).children().filter((_, row) => row.dataset.id === id).index();
            return (index < 0 ? 'Missing source' : rowTitle(key, index)) + ' · ';
        });
    }

    function labelRows() {
        for (const key of collections) {
            rows(key).children().each(function (index) {
                const name = rowTitle(key, index);
                const row = $(this);
                row.find('.panel-title').text(name);
                row.find('[data-remove]').attr('aria-label', 'Remove ' + name);
                row.find('[data-clear]').attr('aria-label', 'Clear stored value for ' + name);
                if (key === 'customisations') row.find('code').text(blockName(this.dataset.target));
            });
        }
        const last = removed.at(-1);
        field('alloy-undo').prop('hidden', !last).text(last ? 'Undo removal of ' + last.title : '');
    }

    function removeRow(key, row) {
        const title = rowTitle(key, row.index());
        const prefix = key + '.' + row[0].dataset.id + '.';
        const linked = rows('customisations').children().filter((_, item) => item.dataset.target.startsWith(prefix));
        if (linked.length && !confirm('Remove ' + title + ' and its linked configuration additions (' + linked.length + ')?')) return;
        // Detach until Save or Reload so Undo also restores unsaved fields and stored-secret choices.
        const entries = [row, ...linked.toArray().map(item => $(item))]
            .map(item => ({item, parent: item.parent(), index: item.index()}));
        clearHint(); // Clear references while the row and its hint are still attached.
        removed.push({title, entries});
        entries.forEach(entry => entry.item.detach());
        if (key.includes('.')) updateBlocks([]);
        labelRows();
        changed();
        feedback(title + ' removed. Undo is available until you save or reload.', 'warning');
        field('alloy-undo').trigger('focus');
    }

    field('alloy-undo').on('click', () => {
        const last = removed.pop();
        if (!last) return;
        for (const {item, parent, index} of last.entries) {
            const next = parent.children().eq(index);
            if (next.length) next.before(item);
            else parent.append(item);
        }
        const row = last.entries[0].item;
        if (row.parent()[0].dataset.rows.includes('.')) updateBlocks([]);
        labelRows();
        changed();
        feedback(last.title + ' restored to the draft.');
        const input = row.find('[data-key]:enabled').first();
        focusControl(input.length ? input : field('general.mode'));
    });

    function addRow(key, id, data) {
        const prefix = 'row-' + key.replace('.', '-') + '-' + id;
        const row = $('<div class="panel panel-default" role="group">')
            .attr({'data-id': id, 'aria-labelledby': prefix}).appendTo(rows(key));
        const heading = $('<div class="panel-heading clearfix">').appendTo(row);
        const body = $('<div class="panel-body">').appendTo(row);
        const remove = $('<button type="button" class="btn btn-default pull-right" data-remove>Remove</button>');
        remove.on('click', () => removeRow(key, row));
        heading.append(remove, $('<h3 class="panel-title">').attr('id', prefix));
        function add(name, label, kind = 'text') {
            const control = inputFor(kind, data[name]).attr('data-key', name);
            const container = $('<div class="form-group">').appendTo(body);
            const controlId = prefix + '-' + name;
            container.append($('<label>').attr('for', controlId).text(label), control.attr('id', controlId));
            if (kind === 'password') secret(control, key + '.' + id + '.' + name);
            return control;
        }
        if (key === 'metrics.targets' || key === 'logs.files') {
            if (key === 'metrics.targets') {
                add('address', 'Scrape address (host:port)');
                add('interval', 'Scrape interval (e.g. 30s, blank to use the metrics interval)')
                    .attr('placeholder', 'Use metrics interval');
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
            body.append($('<code>'), ' ', $('<small class="text-muted">'));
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
        options(selector, Object.fromEntries(keys.map(key => [key, blockName(key)])), keys.includes(previous) ? previous : undefined);
        controls();
    }

    async function load() {
        const data = await ajaxGet(settings + 'get', {});
        if (!data.alloy || data.version !== 1 || !Array.isArray(data.blocks)) throw new FormError('Unsupported settings response.');
        if (!saved) field('alloy-setup').prop('open', data.revision === '0');
        saved = data;
        removed.length = 0;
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
        labelRows();
        field('alloy-trusted').text((data.trusted ? 'Saved trust confirmed. ' : 'Saved trust unconfirmed. ') +
            'Saved variable names: ' + data.exposed.join(', '));
        field('alloy-saved').text(saved.revision);
        dirty = false;
        feedback('Loaded saved settings.');
        updateBlocks(data.blocks);
        refresh();
    }

    function expirePlan() {
        clearTimeout(planTimer);
        plan = null;
        const moveFocus = ['alloy-save', 'alloy-decision'].includes(document.activeElement?.id);
        field('alloy-decision').val('').prop('disabled', true);
        field('alloy-save').prop('disabled', true);
        field('alloy-expiry').text('State decision expired or changed. Validate again and choose a new action before saving.');
        if (moveFocus) focusControl(field('alloy-validate'));
    }

    function checkPlan() {
        if (!plan) return;
        clearTimeout(planTimer);
        const remaining = planDeadline - Date.now();
        if (remaining <= 0) return expirePlan();
        field('alloy-expiry').text(remaining <= 60000
            ? 'Less than a minute remains. Save now or validate again to refresh the state decision.'
            : 'Choose an action and save by ' + new Date(planDeadline).toLocaleTimeString() + '.');
        planTimer = setTimeout(checkPlan, remaining > 60000 ? remaining - 60000 : remaining);
    }

    function reviewState(result) {
        clearTimeout(planTimer);
        plan = result.state_plan || null;
        field('alloy-plan').prop('hidden', !plan);
        field('alloy-save').prop('disabled', false);
        field('alloy-decision').prop('disabled', false);
        if (plan) {
            planDeadline = Date.now() + 300000;
            checkPlan();
            const choices = {'': 'Choose an action', fresh: 'Start with empty state'};
            if (result.state_actions.includes('retain')) choices.retain = 'Keep state — destinations are unchanged';
            options(field('alloy-decision'), choices);
            focusAfter = field('alloy-decision')[0];
            field('alloy-plan')[0].scrollIntoView({block: 'nearest'});
        }
    }

    async function reviewFleet(payload) {
        const {general, fleet} = payload.alloy;
        if (general.mode !== 'fleet' || !general.enabled) return true;
        const result = await ajaxCall(settings + 'blocks', payload);
        const summary = [
            'Endpoint: ' + fleet.url, 'Account: ' + fleet.username, 'Collector ID: ' + fleet.id,
            'Certificate authority: ' + (field('fleet.ca_ref').find(':selected').text() || fleet.ca_ref),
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
        focusAfter = field('alloy-ack')[0];
        field('alloy-trust')[0].scrollIntoView({block: 'nearest'});
        return false;
    }

    async function submit(save) {
        const payload = candidate();
        if (!await reviewFleet(payload)) return;
        const request = {...payload};
        if (save && plan) {
            request.state_plan = plan;
            request.state_action = field('alloy-decision').val();
            if (!request.state_action) throw new FormError('Choose a state action before saving.', field('alloy-decision')[0]);
        } else if (save) {
            request.plan_if_required = true;
        }
        feedback(save ? 'Saving settings…' : 'Validating the draft…');
        let result;
        try {
            result = await ajaxCall(settings + (save ? 'set' : 'validate'), request);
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
        if (!save || (result.result === 'state_required' && result.state_plan)) {
            if (result.preview !== undefined) field('alloy-document').text(result.preview);
            if (result.blocks) updateBlocks(result.blocks);
            reviewState(result);
            const checked = result.validated === true
                ? 'Alloy validated the configuration. Delivery has not been checked.'
                : result.validated === false ? 'Settings checked. Alloy is disabled, so runtime validation was skipped.'
                : 'Settings checked. Runtime validation was not confirmed.';
            feedback(checked + (plan ? ' Choose how to handle stored state, then save within five minutes.' : ''),
                plan ? 'warning' : 'success');
            return;
        }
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
        const phases = {
            preflight: 'Preflight', validating: 'Validation', checking_space: 'Capacity check',
            copying: 'Copying storage', moving: 'Updating storage', storage: 'Storage access',
            activating: 'Activation', starting: 'Startup', stopping: 'Shutdown',
            committing: 'Commit', recovering: 'Recovery'
        };
        const results = {
            'failed-restored': 'The previous configuration was restored. Check the rejected revision before applying again.',
            'failed-stopped': 'Alloy is stopped. Check the saved settings and recovery instructions.',
            'failed-stopping': 'Alloy could not stop safely. Check the process and refresh status before continuing.',
            conflict: 'The operation conflicted with another change. Refresh status before continuing.',
            failed: 'The operation failed. Check service status and the system log.'
        };
        const ok = job.result === 'succeeded';
        const phase = Object.hasOwn(phases, job.phase) ? phases[job.phase] + '. ' : '';
        const hint = Object.hasOwn(hints, job.reason) ? hints[job.reason] : '';
        const outcome = Object.hasOwn(results, job.result) ? results[job.result] : results.failed;
        const reason = phase + [hint, hint && job.result === 'conflict' ? '' : outcome].filter(Boolean).join(' ');
        field('alloy-operation').attr('class', ok ? 'text-success' : 'text-danger')
            .text(action + ': ' + (ok ? 'succeeded' : reason));
    }

    function refresh() {
        clearTimeout(poll);
        if (document.hidden) {
            refreshPending = true;
            return;
        }
        // Only one status read at a time. A new operation or reload still
        // needs its own read after the previous request has settled.
        if (statusRequest) {
            if (statusRequest.operation !== operation || statusRequest.saved !== saved) refreshPending = true;
            return;
        }
        refreshPending = false;
        statusRequest = {operation, saved};
        // The request guard above coalesces clicks. Keep keyboard focus intact during polls too.
        field('alloy-refresh').attr('aria-disabled', 'true');
        readStatus(operation).finally(() => {
            statusRequest = null;
            field('alloy-refresh').removeAttr('aria-disabled');
            if (refreshPending) refresh();
        });
    }

    async function readStatus(current) {
        try {
            const state = await serviceRequest(ajaxGet(service + 'status', current ? {request_id: current.id} : {}));
            if (operation !== current) return;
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
            const pending = [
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
            ].filter(Boolean).join(' ');
            if (field('alloy-pending').text() !== pending) field('alloy-pending').text(pending);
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
            if (operation !== current) return;
            recoverable = false;
            field('alloy-debug-help').prop('hidden', true);
            field('alloy-status').text('Status unavailable. Settings remain accessible.');
        }
        if (operation && !operation.unconfirmed && Date.now() < operation.deadline) {
            if (document.hidden) refreshPending = true;
            else poll = setTimeout(refresh, 2000);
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

    window.addEventListener('beforeunload', event => {
        if (!dirty) return;
        event.preventDefault();
        event.returnValue = true;
    });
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
        if (key.includes('.')) updateBlocks([]);
        labelRows();
        changed();
        const row = rows(key).children().last();
        feedback(rowTitle(key, row.index()) + ' added to the draft.');
        focusControl(row.find('[data-key]').first());
    });
    root.on('click', '[data-blocks]', function () {
        editing(async () => {
            const result = await ajaxCall(settings + 'blocks', candidate());
            updateBlocks(result.blocks, this.dataset.blocks);
            const customise = this.dataset.blocks && (document.activeElement === this || document.activeElement === document.body);
            root.find('a[href="#alloy-advanced"]').tab('show');
            if (customise) focusAfter = field('advanced.target')[0];
            feedback(field('advanced.target').val() ? 'Choose a block to customise.' : 'Enable a source or destination first.');
        });
    });
    root.on('click', '[data-service]', function () {
        editing(() => operate(this.dataset.service));
    });
    field('alloy-refresh').on('click', refresh);
    function preview(focus) {
        if (!saved) return;
        editing(async () => {
            field('alloy-preview-status').text('Preparing redacted preview…');
            field('alloy-document').empty();
            let result;
            try {
                result = await ajaxCall(settings + 'preview', candidate());
            } catch (error) {
                field('alloy-preview-status').text('Preview unavailable. Review the settings message.');
                throw error;
            }
            field('alloy-document').text(result.preview);
            field('alloy-preview-status').text('Preview updated. Credentials and custom bodies are omitted.');
            if (focus) focusAfter = field('alloy-document')[0];
        });
    }
    field('alloy-render').on('click', () => preview(true));
    root.find('a[href="#alloy-preview"]').on('shown.bs.tab', () => preview(false));
    root.find('a[href="#alloy-advanced"]').on('shown.bs.tab', () => {
        if (!saved || field('advanced.target').val()) return;
        editing(async () => updateBlocks((await ajaxCall(settings + 'blocks', candidate())).blocks));
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            clearTimeout(poll);
            if (operation) refreshPending = true;
        } else {
            checkPlan();
            if (refreshPending) refresh();
        }
    });
    field('alloy-save').on('click', () => {
        checkPlan();
        if (field('alloy-save').prop('disabled')) {
            field('alloy-validate').trigger('focus');
            return;
        }
        editing(() => submit(true));
    });
    field('alloy-validate').on('click', () => editing(() => submit(false)));
    field('alloy-reload').on('click', () => {
        if (!dirty || confirm('Discard unsaved settings and load the saved revision?')) editing(load);
    });
    editing(load);
});
