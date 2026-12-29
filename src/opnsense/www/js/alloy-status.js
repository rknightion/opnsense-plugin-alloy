// SPDX-License-Identifier: BSD-2-Clause

// The status page and dashboard deliberately display only known fields and values.
export function statusValues(state, translations = {}) {
    // Older dashboard metadata can omit the value labels until it is refreshed.
    const label = (key, fallback) => translations[key] || fallback;
    const unknown = label('unknown', 'Unknown');
    const notApplicable = label('notApplicable', 'Not applicable');
    const choice = (value, labels) => typeof value === 'string' && Object.hasOwn(labels, value) ? labels[value] : unknown;
    const yesNo = value => value === true ? label('yes', 'Yes') : value === false ? label('no', 'No') : unknown;
    const count = value => Number.isSafeInteger(value) && value >= 0 ? value.toLocaleString() : unknown;
    const revision = value => typeof value === 'string' && /^(0|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/.test(value)
        ? value : null;
    const saved = revision(state.saved_revision);
    const active = revision(state.active_revision);
    const local = state.mode === 'local' || state.fleet === 'not-applicable';
    const stamp = Number.isSafeInteger(state.last_load) && state.last_load > 0 ? new Date(state.last_load * 1000) : null;
    const fetched = stamp && Number.isFinite(stamp.getTime()) ? stamp.toLocaleString() : unknown;
    return {
        process: choice(state.process, {
            running: label('running', 'Running'),
            stopped: label('stopped', 'Stopped'),
            'restart-loop': label('restartLoop', 'Restart loop'),
            orphaned: label('orphaned', 'Orphaned')
        }),
        ready: yesNo(state.ready),
        health: choice(state.health, {healthy: label('healthy', 'Healthy'), unhealthy: label('unhealthy', 'Unhealthy')}),
        mode: choice(state.mode, {local: label('localMode', 'Local'), fleet: label('fleetMode', 'Fleet')}),
        live_debugging: yesNo(state.live_debugging),
        fleet: local ? notApplicable : choice(state.fleet, {loaded: label('loaded', 'Loaded'), failed: label('failed', 'Failed')}),
        last_load: local ? notApplicable : fetched,
        load_failures: local ? notApplicable : count(state.load_failures),
        in_sync: local ? notApplicable : yesNo(state.in_sync),
        delivery: choice(state.delivery, {
            activity: label('activity', 'Activity recorded'),
            'loss-reported': label('lossReported', 'Loss reported')
        }),
        metrics_pending: count(state.metrics_pending),
        metrics_failed: count(state.metrics_failed),
        metrics_sent: count(state.metrics_sent),
        logs_sent: count(state.logs_sent),
        logs_dropped: count(state.logs_dropped),
        saved_revision: saved ?? unknown,
        active_revision: state.active_revision === null ? label('none', 'None') : active ?? unknown,
        revisions: state.active_revision === null ? label('noActiveRevision', 'No active revision')
            : active === null || saved === null ? unknown
            : active === saved ? label('revisionsMatch', 'Revisions match') : label('pendingChanges', 'Saved changes pending'),
        recovery: state.maintenance === 'rollback-required' ? label('offlineRestore', 'Offline package restore required')
            : state.maintenance ? label('maintenance', 'Package maintenance in progress')
            : state.recoverable ? label('interrupted', 'Interrupted operation needs attention')
            : typeof state.recovery === 'string' && state.recovery !== '' ? label('serviceInProgress', 'Service changes in progress')
            : state.restore_required ? label('restored', 'Restore detected')
            : state.rejected_revision ? label('rejected', 'Revision rejected') : label('noRecovery', 'No recovery reported')
    };
}

function format(message, ...values) {
    return message.replace(/%\{([1-9][0-9]*)\}/g, (placeholder, index) => values[Number(index) - 1] ?? placeholder);
}

export function watchStatus(root) {
    const output = root.querySelector('[data-last-check]');
    const live = root.querySelector('[role="status"]');
    const refresh = root.querySelector('[data-refresh]');
    const toggle = root.querySelector('[data-toggle-polling]');
    const polling = root.querySelector('[data-polling-state]');
    const cells = root.querySelectorAll('[data-value]');
    let timer, available;
    let paused = false;
    let pending = false;
    let manual = false;

    async function update(fromButton = false) {
        if (document.hidden) return;
        // A manual refresh can share an existing read and still receive its result.
        manual ||= fromButton;
        if (pending) return;
        clearTimeout(timer);
        pending = true;
        let timeout, values;
        try {
            const request = ajaxGet('/api/alloy/service/status', {});
            timeout = setTimeout(() => request.abort(), 15000);
            const state = await request;
            if (typeof state?.process === 'string') values = statusValues(state, root.dataset);
        } catch {
            // A failed read leaves the status unavailable until the next successful read.
        } finally {
            clearTimeout(timeout);
        }

        const changes = [];
        for (const cell of cells) {
            const value = values?.[cell.dataset.value] ?? '—';
            if (cell.textContent !== value) {
                cell.textContent = value;
                if (available && values) {
                    const label = cell.closest('tr').querySelector('th').textContent;
                    changes.push(format(live.dataset.valueChanged, label, value));
                }
            }
        }
        output.className = values ? 'text-muted' : 'text-danger';
        output.textContent = values ? format(output.dataset.updated, new Date().toLocaleTimeString())
            : output.dataset.unavailable;

        if (values && available === false) {
            live.textContent = format(live.dataset.recovered, output.textContent);
        } else if (changes.length) {
            live.textContent = format(live.dataset.changed, changes.join('; '));
        } else if (manual || (!values && available !== false)) {
            live.textContent = output.textContent;
        }
        available = Boolean(values);
        pending = false;
        manual = false;
        if (!paused && !document.hidden) timer = setTimeout(update, 30000);
    }

    refresh.addEventListener('click', () => update(true));
    toggle.addEventListener('click', () => {
        paused = !paused;
        toggle.textContent = paused ? toggle.dataset.resume : toggle.dataset.pause;
        polling.textContent = paused ? polling.dataset.paused : polling.dataset.enabled;
        if (paused) clearTimeout(timer);
        else update();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) clearTimeout(timer);
        else if (!paused) update();
    });
    update();
}
