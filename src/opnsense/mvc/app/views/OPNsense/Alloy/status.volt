{# SPDX-License-Identifier: BSD-2-Clause #}
<div id="alloy-status-page"
     data-unknown="{{ lang._('Unknown') }}"
     data-not-applicable="{{ lang._('Not applicable') }}"
     data-yes="{{ lang._('Yes') }}"
     data-no="{{ lang._('No') }}"
     data-running="{{ lang._('Running') }}"
     data-stopped="{{ lang._('Stopped') }}"
     data-restart-loop="{{ lang._('Restart loop') }}"
     data-orphaned="{{ lang._('Orphaned') }}"
     data-healthy="{{ lang._('Healthy') }}"
     data-unhealthy="{{ lang._('Unhealthy') }}"
     data-local-mode="{{ lang._('Local') }}"
     data-fleet-mode="{{ lang._('Fleet') }}"
     data-loaded="{{ lang._('Loaded') }}"
     data-failed="{{ lang._('Failed') }}"
     data-activity="{{ lang._('Activity recorded') }}"
     data-loss-reported="{{ lang._('Loss reported') }}"
     data-none="{{ lang._('None') }}"
     data-no-active-revision="{{ lang._('No active revision') }}"
     data-revisions-match="{{ lang._('Revisions match') }}"
     data-pending-changes="{{ lang._('Saved changes pending') }}"
     data-offline-restore="{{ lang._('Offline package restore required') }}"
     data-maintenance="{{ lang._('Package maintenance in progress') }}"
     data-interrupted="{{ lang._('Interrupted operation needs attention') }}"
     data-service-in-progress="{{ lang._('Service changes in progress') }}"
     data-restored="{{ lang._('Restore detected') }}"
     data-rejected="{{ lang._('Revision rejected') }}"
     data-no-recovery="{{ lang._('No recovery reported') }}">
    <div class="content-box">
        <div class="content-box-main clearfix">
            <div class="btn-group pull-right">
                <button type="button" class="btn btn-default" data-refresh>{{ lang._('Refresh status') }}</button>
                <button type="button" class="btn btn-default" data-toggle-polling aria-describedby="alloy-status-polling"
                        data-pause="{{ lang._('Pause automatic refresh') }}"
                        data-resume="{{ lang._('Resume automatic refresh') }}">{{ lang._('Pause automatic refresh') }}</button>
            </div>
            <p data-last-check data-updated="{{ lang._('Last checked %{1}') }}"
               data-unavailable="{{ lang._('Status unavailable. Check access and connectivity.') }}">{{ lang._('Loading Alloy status…') }}</p>
            <p role="status" aria-atomic="true" class="sr-only"
               data-changed="{{ lang._('Alloy status changed. %{1}') }}"
               data-value-changed="{{ lang._('%{1}: %{2}') }}"
               data-recovered="{{ lang._('Alloy status is available again. %{1}') }}"></p>
            <small id="alloy-status-polling" data-polling-state
                   data-enabled="{{ lang._('Read-only status refreshes every 30 seconds while this page is visible.') }}"
                   data-paused="{{ lang._('Automatic refresh is paused.') }}">{{ lang._('Read-only status refreshes every 30 seconds while this page is visible.') }}</small>
        </div>
    </div>
    <div class="row">
        <div class="col-md-6">
            <div class="content-box">
                <table class="table table-striped table-condensed">
                    <caption>{{ lang._('Collector') }}</caption>
                    <tbody>
                        <tr><th scope="row">{{ lang._('Process') }}</th><td data-value="process">—</td></tr>
                        <tr><th scope="row">{{ lang._('Ready') }}</th><td data-value="ready">—</td></tr>
                        <tr><th scope="row">{{ lang._('Component health') }}</th><td data-value="health">—</td></tr>
                        <tr><th scope="row">{{ lang._('Mode') }}</th><td data-value="mode">—</td></tr>
                        <tr><th scope="row">{{ lang._('Live debugging') }}</th><td data-value="live_debugging">—</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="content-box">
                <table class="table table-striped table-condensed">
                    <caption>{{ lang._('Fleet Management') }}</caption>
                    <tbody>
                        <tr><th scope="row">{{ lang._('Last reported load') }}</th><td data-value="fleet">—</td></tr>
                        <tr><th scope="row">{{ lang._('Last successful fetch') }}</th><td data-value="last_load">—</td></tr>
                        <tr><th scope="row">{{ lang._('Load failures') }}</th><td data-value="load_failures">—</td></tr>
                        <tr><th scope="row">{{ lang._('In sync with Fleet') }}</th><td data-value="in_sync">—</td></tr>
                    </tbody>
                </table>
                <p class="content-box-main">{{ lang._('Alloy can load a cached configuration. A previous load does not prove current connectivity or synchronisation.') }}</p>
            </div>
        </div>
        <div class="col-md-6">
            <div class="content-box">
                <table class="table table-striped table-condensed">
                    <caption>{{ lang._('Delivery counters') }}</caption>
                    <tbody>
                        <tr><th scope="row">{{ lang._('Reported activity') }}</th><td data-value="delivery">—</td></tr>
                        <tr><th scope="row">{{ lang._('Sample send attempts') }}</th><td data-value="metrics_sent">—</td></tr>
                        <tr><th scope="row">{{ lang._('Samples pending') }}</th><td data-value="metrics_pending">—</td></tr>
                        <tr><th scope="row">{{ lang._('Samples failed') }}</th><td data-value="metrics_failed">—</td></tr>
                        <tr><th scope="row">{{ lang._('Log entries sent') }}</th><td data-value="logs_sent">—</td></tr>
                        <tr><th scope="row">{{ lang._('Log entries dropped') }}</th><td data-value="logs_dropped">—</td></tr>
                    </tbody>
                </table>
                <p class="content-box-main">{{ lang._('Sample send attempts include retries. Counters can reset on restart. Verify receipt at the destination.') }}</p>
            </div>
            <div class="content-box">
                <table class="table table-striped table-condensed">
                    <caption>{{ lang._('Configuration') }}</caption>
                    <tbody>
                        <tr><th scope="row">{{ lang._('Saved and active') }}</th><td data-value="revisions">—</td></tr>
                        <tr><th scope="row">{{ lang._('Saved revision') }}</th><td><code data-value="saved_revision">—</code></td></tr>
                        <tr><th scope="row">{{ lang._('Active revision') }}</th><td><code data-value="active_revision">—</code></td></tr>
                        <tr><th scope="row">{{ lang._('Recovery') }}</th><td data-value="recovery">—</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<script type="module">
    import {watchStatus} from "{{ cache_safe('/ui/js/alloy-status.js') }}";
    watchStatus(document.getElementById('alloy-status-page'));
</script>
