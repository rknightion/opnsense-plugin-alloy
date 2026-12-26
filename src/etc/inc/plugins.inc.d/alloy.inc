<?php

// SPDX-License-Identifier: BSD-2-Clause

function alloy_services()
{
    return [[
        'description' => gettext('Grafana Alloy'),
        'name' => 'alloy',
        'pidfile' => '/var/db/alloy-plugin/private/child.pid',
        'configd' => [
            'start' => ['alloy start'],
            'stop' => ['alloy stop'],
            'restart' => ['alloy restart'],
            'status' => ['alloy status'],
        ],
    ]];
}

function alloy_syslog()
{
    return ['alloy' => ['facility' => ['alloy']]];
}
