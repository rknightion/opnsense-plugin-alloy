<?php

// SPDX-License-Identifier: BSD-2-Clause

function alloy_services()
{
    return [[
        'description' => gettext('Grafana Alloy'),
        'name' => 'alloy',
        'pidfile' => '/var/db/alloy-plugin/private/child.pid',
        // Core service actions lack the plugin full-admin and revision checks. Empty
        // handlers also prevent the generic Stop fallback from killing the child.
        'locked' => true,
        'configd' => [
            'start' => [],
            'stop' => [],
            'restart' => [],
            'status' => ['alloy status'],
        ],
    ]];
}

function alloy_syslog()
{
    return ['alloy' => ['facility' => ['alloy']]];
}
