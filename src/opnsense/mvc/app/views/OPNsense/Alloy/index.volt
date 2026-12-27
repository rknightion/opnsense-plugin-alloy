{# SPDX-License-Identifier: BSD-2-Clause #}
{% if not allowed %}
    <div class="alert alert-danger">{{ lang._('Alloy settings require a full administrator with write access.') }}</div>
{% else %}
<div id="alloy">
    {{ partial("OPNsense/Alloy/messages", ['lang':lang]) }}
    <div class="content-box">
        <div class="content-box-main">
            <div class="pull-right">
                <button type="button" class="btn btn-default" id="alloy-reload">{{ lang._('Reload saved settings') }}</button>
                <button type="button" class="btn btn-default" data-service="start">{{ lang._('Start') }}</button>
                <button type="button" class="btn btn-default" data-service="stop">{{ lang._('Stop') }}</button>
                <button type="button" class="btn btn-default" data-service="restart">{{ lang._('Restart') }}</button>
                <button type="button" class="btn btn-default" id="alloy-refresh">{{ lang._('Refresh status') }}</button>
            </div>
            <p id="alloy-status" role="status">{{ lang._('Loading service status…') }}</p>
            <p>
                <a href="/ui/alloy/status">{{ lang._('Fleet and delivery details') }}</a>
                · <a href="/ui/diagnostics/log/core/alloy">{{ lang._('Alloy log') }}</a>
            </p>
            <p class="help-block" id="alloy-debug-help" hidden>{{ lang._('Live debugging is enabled. From a trusted connection to the configured Alloy listener, open the component and select Live debugging. Samples may contain sensitive data.') }}</p>
            <div>{{ lang._('Saved revision') }} <code id="alloy-saved">—</code></div>
            <div>{{ lang._('Active revision') }} <code id="alloy-active">—</code></div>
            <p class="text-warning" id="alloy-pending" role="status" aria-atomic="true"></p>
            <button type="button" class="btn btn-warning" data-service="recover" hidden disabled>{{ lang._('Recover interrupted operation') }}</button>
            <p id="alloy-operation" role="status" tabindex="-1"></p>
        </div>
    </div>
    <div id="alloy-feedback" role="status" aria-atomic="true" class="alert alert-info">{{ lang._('Loading saved settings…') }}</div>
    <fieldset id="alloy-editor" disabled>
        <legend class="sr-only">{{ lang._('Grafana Alloy settings') }}</legend>
        <details id="alloy-setup" class="content-box-main">
            <summary>{{ lang._('Set up Grafana Cloud collection') }}</summary>
            <div class="row">
                <div class="col-md-6">
                    <h2 class="h3">{{ lang._('Fleet Management') }}</h2>
                    <p>{{ lang._('Copy the Fleet HTTPS endpoint, account ID and enrolment token from your Grafana Cloud stack. Give this firewall a unique collector ID. Assign its pipelines in Fleet Management.') }}</p>
                    <button type="button" class="btn btn-default" data-setup="fleet">{{ lang._('Select Fleet and enter details') }}</button>
                </div>
                <div class="col-md-6">
                    <h2 class="h3">{{ lang._('Local pipelines') }}</h2>
                    <p>{{ lang._('Choose metrics or logs and add a source. From your stack, copy the Prometheus remote write URL or Loki push URL and the corresponding instance ID. Use a token with write access for each destination.') }}</p>
                    <button type="button" class="btn btn-default" data-setup="local">{{ lang._('Select Local and choose pipelines') }}</button>
                </div>
            </div>
            <p>{{ lang._('Enable Alloy on the Service tab. Validate, review any access or queue decisions, then Save. Choose Apply saved settings to activate the revision. Check that data arrives at its destination.') }}</p>
        </details>
        <p id="alloy-mode" role="status" aria-atomic="true"></p>
        <div class="text-warning" id="alloy-incomplete" role="status" aria-atomic="true"></div>
        <ul class="nav nav-tabs" data-tabs="tabs" id="maintabs" role="tablist" aria-label="{{ lang._('Alloy settings') }}">
            <li role="presentation" class="active"><a role="tab" aria-selected="true" id="alloy-tab-general" aria-controls="alloy-general" data-toggle="tab" href="#alloy-general">{{ lang._('Service') }}</a></li>
            <li role="presentation"><a role="tab" aria-selected="false" tabindex="-1" id="alloy-tab-fleet" aria-controls="alloy-fleet" data-toggle="tab" href="#alloy-fleet">{{ lang._('Fleet') }}</a></li>
            <li role="presentation"><a role="tab" aria-selected="false" tabindex="-1" id="alloy-tab-local" aria-controls="alloy-local" data-toggle="tab" href="#alloy-local">{{ lang._('Local pipelines') }}</a></li>
            <li role="presentation"><a role="tab" aria-selected="false" tabindex="-1" id="alloy-tab-advanced" aria-controls="alloy-advanced" data-toggle="tab" href="#alloy-advanced">{{ lang._('Advanced') }}</a></li>
            <li role="presentation"><a role="tab" aria-selected="false" tabindex="-1" id="alloy-tab-preview" aria-controls="alloy-preview" data-toggle="tab" href="#alloy-preview">{{ lang._('Redacted preview') }}</a></li>
        </ul>
        <button type="button" class="btn btn-default" id="alloy-undo" hidden></button>
        <div class="tab-content content-box">
            <div class="tab-pane active" id="alloy-general" role="tabpanel" aria-labelledby="alloy-tab-general">
                {{ partial("layout_partials/base_form", ['fields':generalForm, 'id':'frm_alloy_general']) }}
                <details class="content-box-main">
                    <summary>{{ lang._('Move storage') }}</summary>
                    <p id="alloy-move-disabled" class="text-info" hidden>{{ lang._('Enable Alloy, save the settings and apply them before moving storage.') }}</p>
                    <p>{{ lang._('Move saved state to an empty directory. This may interrupt collection. Save any pending edits first.') }}</p>
                    <label>{{ lang._('New absolute path') }} <input id="alloy-storage" class="form-control"></label>
                    <button type="button" data-service="moveStorage" class="btn btn-default">{{ lang._('Move storage') }}</button>
                </details>
            </div>
            <div class="tab-pane" id="alloy-fleet" role="tabpanel" aria-labelledby="alloy-tab-fleet" tabindex="0">
                <p class="alert alert-info" data-inactive="fleet">{{ lang._('Fleet is inactive. Its settings are retained.') }}</p>
                <fieldset data-mode="fleet">
                    <legend class="sr-only">{{ lang._('Fleet Management') }}</legend>
                    {{ partial("layout_partials/base_form", ['fields':fleetForm, 'id':'frm_alloy_fleet']) }}
                    <p class="alert alert-warning">{{ lang._('Fleet publishers can run pipelines that read and send exported credentials and any data accessible to the service account. Root includes privileged firewall files and devices. Review the account and exposed names before enabling Fleet.') }}</p>
                    <p id="alloy-trusted"></p>
                </fieldset>
            </div>
            <div class="tab-pane" id="alloy-local" role="tabpanel" aria-labelledby="alloy-tab-local" tabindex="0">
                <p class="alert alert-info" data-inactive="local">{{ lang._('Fleet owns the pipelines. Local settings are retained and inactive.') }}</p>
                <fieldset data-mode="local">
                    <legend class="sr-only">{{ lang._('Local pipelines') }}</legend>
                    <h2 class="h3">{{ lang._('Metrics') }}</h2>
                    {{ partial("layout_partials/base_form", ['fields':metricsForm, 'id':'frm_alloy_metrics']) }}
                    <div class="content-box-main">
                        <div data-rows="metrics.targets"></div>
                        <button type="button" class="btn btn-default" data-add="metrics.targets">{{ lang._('Add scrape target') }}</button>
                        <button type="button" class="btn btn-default" data-blocks="metrics.">{{ lang._('Customise metric blocks') }}</button>
                    </div>
                    <h2 class="h3">{{ lang._('Logs') }}</h2>
                    {{ partial("layout_partials/base_form", ['fields':logsForm, 'id':'frm_alloy_logs']) }}
                    <div class="content-box-main">
                        <div data-rows="logs.files"></div>
                        <button type="button" class="btn btn-default" data-add="logs.files">{{ lang._('Add log file') }}</button>
                        <button type="button" class="btn btn-default" data-blocks="logs.">{{ lang._('Customise log blocks') }}</button>
                    </div>
                </fieldset>
            </div>
            <div class="tab-pane" id="alloy-advanced" role="tabpanel" aria-labelledby="alloy-tab-advanced">
                <h2 class="h3">{{ lang._('Additional configuration') }}</h2>
                <p>{{ lang._('Use target_relabel before scraping, relabel for samples and process for log stages. Lower order numbers run first. Full administrators can read literal secrets in custom text. Use sys.env for credentials. The preview omits custom bodies.') }}</p>
                {{ partial("layout_partials/base_form", ['fields':advancedForm, 'id':'frm_alloy_advanced']) }}
                <button type="button" class="btn btn-default" data-blocks="">{{ lang._('Refresh available blocks') }}</button>
                <button type="button" class="btn btn-default" data-add="customisations">{{ lang._('Add configuration') }}</button>
                <div data-rows="customisations"></div>
                <h2 class="h3">{{ lang._('Environment') }}</h2>
                <p>{{ lang._('Only the selected mode and shared values are exported. A blank value retains the stored secret.') }}</p>
                <div data-rows="environment"></div>
                <button type="button" class="btn btn-default" data-add="environment">{{ lang._('Add variable') }}</button>
                <h2 class="h3">{{ lang._('Startup options') }}</h2>
                <div data-rows="arguments"></div>
                <button type="button" class="btn btn-default" data-add="arguments">{{ lang._('Add option') }}</button>
            </div>
            <div class="tab-pane" id="alloy-preview" role="tabpanel" aria-labelledby="alloy-tab-preview">
                <p>{{ lang._('Preview omits credentials and custom bodies. Validate checks settings. When enabled, Alloy also checks the rendered configuration. Verify delivery at the destination.') }}</p>
                <button type="button" class="btn btn-default" id="alloy-render" aria-controls="alloy-document">{{ lang._('Refresh preview') }}</button>
                <span role="status" id="alloy-preview-status"></span>
                <pre id="alloy-document" tabindex="0" role="region" aria-label="{{ lang._('Redacted draft configuration') }}"></pre>
            </div>
        </div>
        <div class="content-box-main">
            <div id="alloy-trust" class="alert alert-warning" hidden>
                <h2 class="h4">{{ lang._('Review Fleet access') }}</h2>
                <pre id="alloy-exposure" tabindex="0" role="region" aria-label="{{ lang._('Fleet access summary') }}"></pre>
                <label><input type="checkbox" id="alloy-ack" aria-describedby="alloy-exposure"> {{ lang._('I trust these Fleet publishers with the listed access and variables.') }}</label>
            </div>
            <div id="alloy-plan" class="alert alert-warning" hidden>
                <p id="alloy-state-help">{{ lang._('Drain old queues before switching destinations. Fresh state keeps old queues and caches offline. Retain state only when every destination is unchanged.') }}</p>
                <p id="alloy-expiry" role="status" aria-atomic="true"></p>
                <label>{{ lang._('State decision') }} <select id="alloy-decision" class="form-control" aria-describedby="alloy-state-help alloy-expiry"></select></label>
            </div>
            <p>{{ lang._('Save records settings for the next Apply or boot. Start and Restart use the active settings. Stop is temporary.') }}</p>
            <button type="button" class="btn btn-primary" id="alloy-validate">{{ lang._('Validate') }}</button>
            <button type="button" class="btn btn-primary" id="alloy-save">{{ lang._('Save') }}</button>
            <button type="button" class="btn btn-primary pull-right" data-service="apply">{{ lang._('Apply saved settings') }}</button>
        </div>
    </fieldset>
</div>
<script src="{{ cache_safe('/ui/js/alloy.js') }}"></script>
{% endif %}
