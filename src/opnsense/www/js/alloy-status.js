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
    const output = root.querySelector('[role="status"]');
    const refresh = root.querySelector('button');
    let timer, request;

    async function update() {
        if (request || document.hidden) return;
        clearTimeout(timer);
        refresh.disabled = true;
        request = ajaxGet('/api/alloy/service/status', {});
        const timeout = setTimeout(() => request.abort(), 15000);
        let values;
        try {
            const state = await request;
            if (typeof state?.process !== 'string') throw new Error();
            values = statusValues(state);
            output.className = 'text-muted';
            output.textContent = output.dataset.updated + ' ' + new Date().toLocaleTimeString();
        } catch {
            output.className = 'text-danger';
            output.textContent = output.dataset.unavailable;
        } finally {
            root.querySelectorAll('[data-value]').forEach(cell => {
                cell.textContent = values?.[cell.dataset.value] ?? '—';
            });
            clearTimeout(timeout);
            request = null;
            refresh.disabled = false;
            if (!document.hidden) timer = setTimeout(update, 30000);
        }
    }

    refresh.addEventListener('click', update);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) clearTimeout(timer);
        else update();
    });
    update();
}
