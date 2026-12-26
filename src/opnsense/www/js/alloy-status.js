// SPDX-License-Identifier: BSD-2-Clause

// The status page and dashboard deliberately display only known fields and values.
export function statusValues(state) {
    const unknown = 'Unknown';
    const choice = (value, labels) => typeof value === 'string' && Object.hasOwn(labels, value) ? labels[value] : unknown;
    const yesNo = value => value === true ? 'Yes' : value === false ? 'No' : unknown;
    const count = value => Number.isSafeInteger(value) && value >= 0 ? value.toLocaleString() : unknown;
    const revision = value => typeof value === 'string' && /^(0|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/.test(value)
        ? value : unknown;
    const saved = revision(state.saved_revision);
    const active = revision(state.active_revision);
    const local = state.mode === 'local' || state.fleet === 'not-applicable';
    const stamp = Number.isSafeInteger(state.last_load) && state.last_load > 0 ? new Date(state.last_load * 1000) : null;
    const fetched = stamp && Number.isFinite(stamp.getTime()) ? stamp.toLocaleString() : unknown;
    return {
        process: choice(state.process, {running: 'Running', stopped: 'Stopped', 'restart-loop': 'Restart loop', orphaned: 'Orphaned'}),
        ready: yesNo(state.ready),
        health: choice(state.health, {healthy: 'Healthy', unhealthy: 'Unhealthy'}),
        mode: choice(state.mode, {local: 'Local', fleet: 'Fleet'}),
        live_debugging: yesNo(state.live_debugging),
        fleet: local ? 'Not applicable' : choice(state.fleet, {loaded: 'Loaded', failed: 'Failed'}),
        last_load: local ? 'Not applicable' : fetched,
        load_failures: local ? 'Not applicable' : count(state.load_failures),
        in_sync: local ? 'Not applicable' : yesNo(state.in_sync),
        delivery: choice(state.delivery, {activity: 'Activity recorded', 'loss-reported': 'Loss reported'}),
        metrics_pending: count(state.metrics_pending),
        metrics_failed: count(state.metrics_failed),
        metrics_sent: count(state.metrics_sent),
        logs_sent: count(state.logs_sent),
        logs_dropped: count(state.logs_dropped),
        saved_revision: saved,
        active_revision: state.active_revision === null ? 'None' : active,
        revisions: state.active_revision === null ? 'No active revision'
            : active === unknown || saved === unknown ? unknown : active === saved ? 'Revisions match' : 'Saved changes pending',
        recovery: state.maintenance === 'rollback-required' ? 'Offline package restore required'
            : state.maintenance ? 'Package maintenance in progress'
            : state.recoverable ? 'Interrupted operation needs attention'
            : state.restore_required ? 'Restore detected'
            : state.rejected_revision ? 'Revision rejected' : 'No recovery reported'
    };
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
            if (typeof state?.process === 'string') values = statusValues(state);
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
                    changes.push(label + ': ' + value);
                }
            }
        }
        output.className = values ? 'text-muted' : 'text-danger';
        output.textContent = values ? output.dataset.updated + ' ' + new Date().toLocaleTimeString()
            : output.dataset.unavailable;

        if (values && available === false) {
            live.textContent = live.dataset.recovered + ' ' + output.textContent;
        } else if (changes.length) {
            live.textContent = live.dataset.changed + ' ' + changes.join('; ');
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
