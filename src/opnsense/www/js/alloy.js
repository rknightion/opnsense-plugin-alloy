// SPDX-License-Identifier: BSD-2-Clause
// The native AJAX helpers attach the OPNsense session's CSRF token.
$(function () {
    'use strict';

    const root = $('#alloy');
    const field = id => $(document.getElementById(id));
    if (!root.length) return;
    const messages = document.getElementById('alloy-messages').dataset;
    // Translations can reorder placeholders. Interpolated values are never parsed as templates.
    const format = (message, ...values) => message.replace(/%\{([1-9][0-9]*)\}/g,
        (placeholder, index) => values[Number(index) - 1] ?? placeholder);
    const settings = '/api/alloy/settings/';
    const service = '/api/alloy/service/';
    const actionNames = Object.fromEntries(Array.from(root[0].querySelectorAll('button[data-service]'),
        button => [button.dataset.service, button.textContent.trim()]));
    const statusLabels = {
        process: {
            running: messages.stateRunning, stopped: messages.stateStopped,
            'restart-loop': messages.stateRestartLoop, orphaned: messages.stateOrphaned
        },
        health: {healthy: messages.stateHealthy, unhealthy: messages.stateUnhealthy},
        fleet: {loaded: messages.stateLoaded, failed: messages.stateFailed, 'not-applicable': messages.stateNotApplicable},
        delivery: {activity: messages.stateActivity, 'loss-reported': messages.stateLossReported}
    };
    const statusLabel = (key, value) => typeof value === 'string' && Object.hasOwn(statusLabels[key], value)
        ? statusLabels[key][value] : messages.stateUnknown;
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
    const httpAuthHint = messages.hintHttpCredentials;
    const hints = {
        'general.http_user': httpAuthHint,
        'general.port': messages.hintGeneralPort,
        'general.address': messages.hintGeneralAddress,
        'general.storage': messages.hintGeneralStorage,
        'general.sampling_fraction': messages.hintGeneralSamplingFraction,
        'general.stop_timeout': messages.hintGeneralStopTimeout,
        'general.http_password': httpAuthHint,
        'general.cert_ref': messages.hintGeneralCertRef,
        'general.ca_ref': messages.hintGeneralCaRef,
        'general.tracing_outputs': messages.hintGeneralTracingOutputs,
        'general.probe_cert_ref': messages.hintGeneralProbeCertRef,
        'fleet.url': messages.hintFleetUrl,
        'fleet.id': messages.hintFleetId,
        'fleet.username': messages.hintFleetUsername,
        'fleet.token': messages.hintFleetToken,
        'fleet.poll': messages.hintFleetPoll,
        'fleet.attributes': messages.hintFleetAttributes,
        'fleet.acknowledgement_required': messages.hintFleetAcknowledgementRequired,
        'metrics.collectors': messages.hintMetricsCollectors,
        'metrics.textfile_dir': messages.hintMetricsTextfileDir,
        'metrics.labels.instance': messages.hintMetricsLabelsInstance,
        'metrics.sources': messages.hintMetricsSources,
        'metrics.url': messages.hintMetricsUrl,
        'metrics.username': messages.hintMetricsUsername,
        'metrics.token': messages.hintMetricsToken,
        'metrics.targets.address': messages.hintMetricsTargetsAddress,
        'logs.sources': messages.hintLogsSources,
        'logs.url': messages.hintLogsUrl,
        'logs.username': messages.hintLogsUsername,
        'logs.token': messages.hintLogsToken,
        'logs.files.path': messages.hintLogsFilesPath,
        'arguments.graphql': messages.hintArgumentsGraphql,
        'arguments.flag_or_value': messages.hintArgumentsFlagOrValue,
        'environment.scope': messages.hintEnvironmentScope,
        'arguments.stability': messages.hintArgumentsStability,
        'arguments.duplicate': messages.hintArgumentsDuplicate,
        'environment.duplicate': messages.hintEnvironmentDuplicate,
        'environment.name': messages.hintEnvironmentName,
        'customisations.order': messages.hintCustomisationsOrder,
        'customisations.target': messages.hintCustomisationsTarget,
        'customisations.dangling': messages.hintCustomisationsDangling,
        'fragment.braces': messages.hintFragmentBraces,
        'fragment.escape': messages.hintFragmentEscape,
        'fragment.newline': messages.hintFragmentNewline,
        'fragment.string': messages.hintFragmentString,
        'fragment.comment': messages.hintFragmentComment,
        'fragment.reserved': messages.hintFragmentReserved,
        'fragment.tls': messages.hintFragmentTls,
        certificate: messages.hintCertificate,
        labels: messages.hintLabels,
        'request.size': messages.hintRequestSize,
        'model.size': messages.hintModelSize,
        'customisations.text': messages.hintCustomisationsText,
        request: messages.hintRequest,
        duration: messages.hintDuration,
        invalid_configuration: messages.hintInvalidConfiguration,
        unmatched_source: messages.hintUnmatchedSource,
        unreadable_source: messages.hintUnreadableSource,
        backend_unavailable: messages.hintBackendUnavailable,
        denied: messages.hintDenied,
        apply_required: messages.hintApplyRequired,
        restore_required: messages.hintRestoreRequired,
        move_required: messages.hintMoveRequired,
        unsafe_move: messages.hintUnsafeMove,
        insufficient_space: messages.hintInsufficientSpace,
        space_unavailable: messages.hintSpaceUnavailable,
        copy_failed: messages.hintCopyFailed,
        storage_failed: messages.hintStorageFailed,
        move_failed: messages.hintMoveFailed,
        preflight_failed: messages.hintPreflightFailed,
        validation_failed: messages.hintValidationFailed,
        activation_failed: messages.hintActivationFailed,
        commit_failed: messages.hintCommitFailed,
        stop_failed: messages.hintStopFailed,
        start_failed: messages.hintStartFailed,
        recovery_failed: messages.hintRecoveryFailed,
        interrupted: messages.hintInterrupted,
        busy: messages.hintBusy,
        maintenance: messages.hintMaintenance,
        recovery_required: messages.hintRecoveryRequired,
        no_recovery: messages.hintNoRecovery,
        handover: messages.hintHandover,
        stale: messages.hintStale,
        stale_revision: messages.hintStale,
        state_conflict: messages.hintStateConflict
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
            : error.status === 422 ? messages.draftInvalid
            : error.status === 409 ? messages.refreshAndValidate
            : messages.requestFailed;
        if (error.status === 409) message = format(messages.conflictAdvice, message);
        if (availableBlocks.includes(data.field)) {
            message = format(messages.checkBlock, message, blockName(data.field));
            if (!input.length) {
                updateBlocks(availableBlocks);
                input = field('advanced.target').val(data.field);
            }
        }
        if (input.is(':disabled')) {
            const clear = input.next('.alloy-clear').find('input:checked');
            input = clear.length ? clear : field('general.mode');
            if (!clear.length) message = format(messages.switchMode, message);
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
                    message = format(messages.syntaxPosition, message, data.line, column);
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
            $(this).find('small').text(inactive ? messages.inactiveMode : '');
        });
        root.find('[data-add="customisations"]').prop('disabled', !field('advanced.target').val());
        if (saved) showIncomplete();
    }

    function showIncomplete() {
        const missing = [];
        const fleet = mode() === 'fleet';
        const note = fleet ? messages.draftFleet
            : messages.draftLocal;
        if (field('alloy-mode').text() !== note) field('alloy-mode').text(note);
        for (const group of fleet ? ['fleet'] : ['metrics', 'logs']) {
            if (group !== 'fleet' && !field(group + '.enabled').prop('checked')) continue;
            const [urlLabel, userLabel, tokenLabel] = {
                fleet: [messages.fleetEndpointLabel, messages.fleetAccountLabel, messages.enrolmentTokenLabel],
                metrics: [messages.metricsEndpointLabel, messages.metricsUserLabel, messages.metricsTokenLabel],
                logs: [messages.logsEndpointLabel, messages.logsUserLabel, messages.logsTokenLabel]
            }[group];
            const url = group + '.url';
            if (!field(url).val().trim()) missing.push([url, urlLabel]);
            const username = group + '.username';
            const user = field(username).val();
            const token = group + '.token';
            const value = field(token).val();
            const stored = saved.is_set[token] && !root.find('[data-clear="' + token + '"]').prop('checked');
            const hasToken = value ? fleet || value.trim() !== '' : stored;
            if (fleet || user || value || stored) {
                if (!user.trim()) missing.push([username, userLabel]);
                if (fleet && !field('fleet.id').val().trim()) missing.push(['fleet.id', messages.collectorIdLabel]);
                if (!hasToken) missing.push([token, tokenLabel]);
            }
            if (group === 'metrics' && !field('metrics.host').prop('checked') && !field('metrics.self').prop('checked')
                && !rows('metrics.targets').children().length) missing.push(['metrics.sources', messages.missingMetricSource]);
            if (group === 'logs' && !rows('logs.files').children().length) missing.push(['logs.sources', messages.missingLogSource]);
            if (group !== 'fleet') {
                const key = group === 'metrics' ? 'metrics.targets' : 'logs.files';
                const name = group === 'metrics' ? 'address' : 'path';
                rows(key).children().each(function (index) {
                    if (!$(this).find('[data-key="' + name + '"]').val().trim()) {
                        const label = name === 'address' ? messages.missingAddressLabel : messages.missingPathLabel;
                        missing.push([key + '.' + this.dataset.id + '.' + name,
                            format(messages.missingRowField, rowTitle(key, index), label)]);
                    }
                });
            }
        }
        const region = field('alloy-incomplete');
        const signature = JSON.stringify(missing);
        if (region.data('signature') === signature) return;
        region.data('signature', signature).empty();
        if (missing.length) {
            region.append($('<strong>').text(messages.requiredForCollection));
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
        feedback(messages.unsavedEdits, 'warning');
        controls();
    }

    function options(select, choices, value) {
        select.empty();
        const entries = Array.isArray(choices) ? choices.map(item => [item, item]) : Object.entries(choices);
        for (const [key, label] of entries) select.append(new Option(label, key));
        if (value !== undefined && value !== null) {
            if (value && !entries.some(([key]) => key === value)) {
                select.append(new Option(format(messages.unavailableOption, value), value));
            }
            select.val(value);
        }
        return select;
    }

    function secret(input, key) {
        const present = saved.is_set[key] === true;
        input.val('').attr('placeholder', present ? messages.storedSecret : messages.secretNotSet);
        const clear = $('<input type="checkbox">').attr('data-clear', key).prop('disabled', !present);
        const name = input.attr('aria-label');
        if (name) clear.attr('aria-label', format(messages.clearNamedSecret, name));
        clear.on('change', () => input.prop('disabled', clear.prop('checked')).val(''));
        input.after($('<label class="alloy-clear">').append(clear, document.createTextNode(' ' + messages.clearSecret)));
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
                throw new FormError(messages.mapInvalid, control);
            }
            if (Object.values(parsed).some(entry => typeof entry !== 'string')) {
                throw new FormError(messages.mapStrings, control);
            }
            return parsed;
        }
        const map = Object.create(null);
        for (const line of value.split(/\r?\n/)) {
            if (!line.trim()) continue;
            const i = line.indexOf('=');
            const name = line.slice(0, i).trim();
            if (i < 1 || !name || Object.hasOwn(map, name)) {
                throw new FormError(messages.mapDuplicates, control);
            }
            map[name] = line.slice(i + 1);
        }
        return map;
    }

    function inputFor(kind, value) {
        if (kind === 'bool') {
            return $('<input type="checkbox">').prop('checked', value === true);
        }
        if (kind && typeof kind === 'object') {
            return options($('<select class="form-control">'), kind, value);
        }
        const multi = ['map', 'body', 'list'].includes(kind);
        const input = multi ? $('<textarea class="form-control">').attr('rows', kind === 'body' ? 6 : 2)
            : $('<input class="form-control">').attr('type', kind === 'int' ? 'number' : kind === 'password' ? 'password' : 'text');
        if (kind === 'password') input.attr('autocomplete', 'new-password');
        if (kind === 'list') input.attr('placeholder', messages.listPlaceholder);
        return input.val(kind === 'map' ? formatMap(value) : kind === 'list' ? (value || []).join('\n') : value ?? '');
    }

    function rowTitle(key, index) {
        const names = {
            'metrics.targets': messages.scrapeTargetNumber,
            'logs.files': messages.logFileNumber,
            environment: messages.variableNumber,
            arguments: messages.startupOptionNumber,
            customisations: messages.customisationNumber
        };
        return format(names[key], index + 1);
    }

    function blockName(target) {
        return target.replace(/^(metrics\.targets|logs\.files)\.([^.]+)\./, (_, key, id) => {
            const index = rows(key).children().filter((_, row) => row.dataset.id === id).index();
            return (index < 0 ? messages.missingSource : rowTitle(key, index)) + ' · ';
        });
    }

    function labelRows() {
        for (const key of collections) {
            rows(key).children().each(function (index) {
                const name = rowTitle(key, index);
                const row = $(this);
                row.find('.panel-title').text(name);
                row.find('[data-remove]').attr('aria-label', format(messages.removeNamedRow, name));
                row.find('[data-clear]').attr('aria-label', format(messages.clearNamedSecret, name));
                if (key === 'customisations') row.find('code').text(blockName(this.dataset.target));
            });
        }
        const last = removed.at(-1);
        field('alloy-undo').prop('hidden', !last).text(last ? format(messages.undoRemoval, last.title) : '');
    }

    function removeRow(key, row) {
        const title = rowTitle(key, row.index());
        const prefix = key + '.' + row[0].dataset.id + '.';
        const linked = rows('customisations').children().filter((_, item) => item.dataset.target.startsWith(prefix));
        if (linked.length && !confirm(format(messages.confirmRemoveLinked, title, linked.length))) return;
        // Detach until Save or Reload so Undo also restores unsaved fields and stored-secret choices.
        const entries = [row, ...linked.toArray().map(item => $(item))]
            .map(item => ({item, parent: item.parent(), index: item.index()}));
        clearHint(); // Clear references while the row and its hint are still attached.
        removed.push({title, entries});
        entries.forEach(entry => entry.item.detach());
        if (key.includes('.')) updateBlocks([]);
        labelRows();
        changed();
        feedback(format(messages.rowRemoved, title), 'warning');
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
        feedback(format(messages.rowRestored, last.title));
        const input = row.find('[data-key]:enabled').first();
        focusControl(input.length ? input : field('general.mode'));
    });

    function addRow(key, id, data) {
        const prefix = 'row-' + key.replace('.', '-') + '-' + id;
        const row = $('<div class="panel panel-default" role="group">')
            .attr({'data-id': id, 'aria-labelledby': prefix}).appendTo(rows(key));
        const heading = $('<div class="panel-heading clearfix">').appendTo(row);
        const body = $('<div class="panel-body">').appendTo(row);
        const remove = $('<button type="button" class="btn btn-default pull-right" data-remove>').text(messages.removeRow);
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
                add('address', messages.scrapeAddressLabel);
                add('interval', messages.scrapeIntervalLabel)
                    .attr('placeholder', messages.useMetricsInterval);
            } else {
                add('path', messages.logPathLabel);
            }
            add('labels', messages.labelsLabel, 'map');
        } else if (key === 'environment') {
            add('name', messages.variableNameLabel);
            add('scope', messages.exportScopeLabel, {
                local: messages.scopeLocal, fleet: messages.scopeFleet, shared: messages.scopeShared
            });
            add('value', messages.valueLabel, 'password');
        } else if (key === 'arguments') {
            const flag = add('flag', messages.optionLabel, Object.keys(saved.flags));
            function valueEditor() {
                body.find('[data-key=value]').closest('.form-group').remove();
                const kind = saved.flags[flag.val()];
                add('value', format(messages.typedValue, kind), kind);
            }
            flag.on('change', () => {
                data = {};
                valueEditor();
            });
            valueEditor();
        } else {
            row.attr('data-target', data.target);
            body.append($('<code>'), ' ', $('<small class="text-muted">'));
            add('order', messages.orderLabel, 'int').val(data.order ?? 0);
            add('text', messages.additionalConfigLabel, 'body').attr('spellcheck', 'false');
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
            throw new FormError(messages.wholeNumber, control);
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
        if (!data.alloy || data.version !== 1 || !Array.isArray(data.blocks)) throw new FormError(messages.settingsUnsupported);
        if (!saved) field('alloy-setup').prop('open', data.revision === '0');
        saved = data;
        removed.length = 0;
        resetReview();
        root.find('.alloy-clear').remove();
        const choices = {
            'general.mode': {fleet: messages.modeFleet, local: messages.modeLocal},
            'general.stability': ['generally-available', 'public-preview', 'experimental'],
            'general.user': ['alloy', 'root'],
            'general.log_level': ['error', 'warn', 'info', 'debug'],
            'general.log_format': ['logfmt', 'json'],
            'general.cert_ref': {'': messages.noTls, ...data.certificates},
            'general.probe_cert_ref': {'': messages.noClientCertificate, ...data.certificates},
            'general.ca_ref': {'': messages.noClientAuthentication, ...data.authorities},
            'fleet.ca_ref': {'': messages.systemTrustStore, ...data.authorities}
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
        field('alloy-trusted').text(format(data.trusted ? messages.trustConfirmed : messages.trustUnconfirmed,
            data.exposed.join(', ')));
        field('alloy-saved').text(saved.revision);
        dirty = false;
        feedback(messages.loadedSettings);
        updateBlocks(data.blocks);
        refresh();
    }

    function expirePlan() {
        clearTimeout(planTimer);
        plan = null;
        const moveFocus = ['alloy-save', 'alloy-decision'].includes(document.activeElement?.id);
        field('alloy-decision').val('').prop('disabled', true);
        field('alloy-save').prop('disabled', true);
        field('alloy-expiry').text(messages.statePlanExpired);
        if (moveFocus) focusControl(field('alloy-validate'));
    }

    function checkPlan() {
        if (!plan) return;
        clearTimeout(planTimer);
        const remaining = planDeadline - Date.now();
        if (remaining <= 0) return expirePlan();
        field('alloy-expiry').text(remaining <= 60000
            ? messages.statePlanMinute
            : format(messages.statePlanByTime, new Date(planDeadline).toLocaleTimeString()));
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
            const choices = {'': messages.chooseStateAction, fresh: messages.startEmptyState};
            if (result.state_actions.includes('retain')) choices.retain = messages.keepState;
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
            format(messages.fleetEndpoint, fleet.url), format(messages.fleetAccount, fleet.username), format(messages.fleetCollector, fleet.id),
            format(messages.fleetCa, field('fleet.ca_ref').find(':selected').text() || fleet.ca_ref),
            format(messages.fleetOsUser, general.user), format(messages.fleetExposed, result.exposed.join(', ')),
            messages.fleetReadWarning,
            general.user === 'root' ? messages.fleetRootWarning : ''
        ].join('\n');
        const view = field('alloy-exposure');
        if (field('alloy-ack').prop('checked') && view.text() === summary) {
            payload.acknowledge_fleet = true;
            return true;
        }
        field('alloy-ack').prop('checked', false);
        view.text(summary);
        field('alloy-trust').prop('hidden', false);
        feedback(messages.fleetAcknowledge, 'warning');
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
            if (!request.state_action) throw new FormError(messages.chooseActionBeforeSave, field('alloy-decision')[0]);
        } else if (save) {
            request.plan_if_required = true;
        }
        feedback(save ? messages.saving : messages.validatingDraft);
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
                ? messages.validatedConfiguration
                : result.validated === false ? messages.validationDisabled
                : messages.validationUnconfirmed;
            feedback(plan ? format(messages.statePlanPrompt, checked) : checked,
                plan ? 'warning' : 'success');
            return;
        }
        if (result.result !== 'saved') throw new FormError(messages.saveUnconfirmed);
        // A committed revision cannot be retried with the old form, even if refreshing fails.
        saved = null;
        root.find('input[type=password]').val('');
        dirty = false;
        await load();
        feedback(payload.alloy.general.enabled ? messages.savedConfiguration
            : messages.savedDisabled, 'success');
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
            preflight: messages.phasePreflight, validating: messages.phaseValidation, checking_space: messages.phaseCapacity,
            copying: messages.phaseCopy, moving: messages.phaseMove, storage: messages.phaseStorage,
            activating: messages.phaseActivate, starting: messages.phaseStartup, stopping: messages.phaseShutdown,
            committing: messages.phaseCommit, recovering: messages.phaseRecover
        };
        const results = {
            'failed-restored': messages.resultRestored,
            'failed-stopped': messages.resultStopped,
            'failed-stopping': messages.resultStopping,
            conflict: messages.resultConflict,
            failed: messages.resultFailed
        };
        const ok = job.result === 'succeeded';
        const phase = Object.hasOwn(phases, job.phase) ? phases[job.phase] + '. ' : '';
        const hint = Object.hasOwn(hints, job.reason) ? hints[job.reason] : '';
        const outcome = Object.hasOwn(results, job.result) ? results[job.result] : results.failed;
        const reason = phase + [hint, hint && job.result === 'conflict' ? '' : outcome].filter(Boolean).join(' ');
        field('alloy-operation').attr('class', ok ? 'text-success' : 'text-danger')
            .text(ok ? format(messages.operationSucceeded, actionNames[action])
                : format(messages.operationFailed, actionNames[action], reason));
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
                format(messages.statusPair, messages.statusProcess, statusLabel('process', state.process)),
                format(messages.statusPair, messages.statusReady, state.ready ? messages.statusYes : messages.statusNo),
                format(messages.statusPair, messages.statusHealth, statusLabel('health', state.health)),
                format(messages.statusPair, messages.statusFleet, statusLabel('fleet', state.fleet)),
                format(messages.statusPair, messages.statusDelivery, statusLabel('delivery', state.delivery))
            ].join(' · '));
            field('alloy-debug-help').prop('hidden', !state.live_debugging || !state.ready);
            field('alloy-saved').text(state.saved_revision);
            field('alloy-active').text(state.active_revision || messages.revisionNone);
            const pending = [
                state.saved_revision !== state.active_revision && messages.pendingRevision,
                saved && state.saved_revision !== saved.revision && messages.settingsChanged,
                state.restore_required && !maintenance && !recoverable && messages.restoreDetected,
                state.rejected_revision && format(messages.revisionRejected, state.rejected_revision),
                state.process === 'orphaned' && messages.orphanedProcess,
                state.maintenance === 'rollback-required'
                    ? messages.rollbackOffline
                    : state.maintenance && messages.maintenanceInProgress,
                recoverable && (state.recovery === 'committed'
                    ? messages.cleanupInterrupted
                    : messages.operationInterrupted),
                state.recovery && !recoverable && !state.maintenance && messages.serviceInProgress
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
            field('alloy-status').text(messages.statusUnavailable);
        }
        if (operation && !operation.unconfirmed && Date.now() < operation.deadline) {
            if (document.hidden) refreshPending = true;
            else poll = setTimeout(refresh, 2000);
        } else if (operation) {
            operation.unconfirmed = true;
            field('alloy-operation').attr('class', 'text-warning').text(
                format(messages.operationUnconfirmed, actionNames[operation.action]));
        }
        controls();
    }

    async function operate(action) {
        if (!saved || (operation && !operation.unconfirmed) || (action === 'recover' && !recoverable)) return;
        if (dirty && action === 'moveStorage') throw new FormError(messages.moveNeedsSave);
        if (operation && !confirm(messages.confirmNewRequest)) return;
        if (action === 'apply' && dirty && !confirm(messages.confirmApply)) return;
        if (action === 'recover' && !confirm(messages.confirmRecovery)) return;
        const id = uuid();
        const payload = {expected_revision: saved.revision, request_id: id};
        if (action === 'moveStorage') {
            payload.target = field('alloy-storage').val();
            if (!payload.target.startsWith('/')) {
                throw new FormError(messages.moveNeedsPath, field('alloy-storage')[0]);
            }
            if (!confirm(messages.confirmMove)) return;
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
            .text(accepted ? format(messages.operationPending, actionNames[action])
                : format(messages.operationResponseLost, actionNames[action]));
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
        feedback(format(messages.rowAdded, rowTitle(key, row.index())));
        focusControl(row.find('[data-key]').first());
    });
    root.on('click', '[data-blocks]', function () {
        editing(async () => {
            const result = await ajaxCall(settings + 'blocks', candidate());
            updateBlocks(result.blocks, this.dataset.blocks);
            const customise = this.dataset.blocks && (document.activeElement === this || document.activeElement === document.body);
            root.find('a[href="#alloy-advanced"]').tab('show');
            if (customise) focusAfter = field('advanced.target')[0];
            feedback(field('advanced.target').val() ? messages.chooseBlock : messages.blockSourceNeeded);
        });
    });
    root.on('click', '[data-service]', function () {
        editing(() => operate(this.dataset.service));
    });
    field('alloy-refresh').on('click', refresh);
    function preview(focus) {
        if (!saved) return;
        editing(async () => {
            field('alloy-preview-status').text(messages.preparingPreview);
            field('alloy-document').empty();
            let result;
            try {
                result = await ajaxCall(settings + 'preview', candidate());
            } catch (error) {
                field('alloy-preview-status').text(messages.previewUnavailable);
                throw error;
            }
            field('alloy-document').text(result.preview);
            field('alloy-preview-status').text(messages.previewUpdated);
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
        if (!dirty || confirm(messages.discardEdits)) editing(load);
    });
    editing(load);
});
