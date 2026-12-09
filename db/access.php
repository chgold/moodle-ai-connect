<?php
defined('MOODLE_INTERNAL') || die();

$capabilities = [
    'local/aiconnect:view' => [
        'captype'      => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => ['user' => CAP_ALLOW, 'student' => CAP_ALLOW, 'teacher' => CAP_ALLOW],
    ],
    'local/aiconnect:use' => [
        'captype'      => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            'student' => CAP_ALLOW, 'teacher' => CAP_ALLOW, 'editingteacher' => CAP_ALLOW, 'manager' => CAP_ALLOW,
        ],
    ],
    'local/aiconnect:usepro' => [
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => ['editingteacher' => CAP_ALLOW, 'manager' => CAP_ALLOW],
    ],
    // 2.3.0 (user confirmation v2): give AI apps a standing permission ("approve and remember")
    // to run actions that otherwise need the user's confirmation. Checked when a grant is created
    // AND on every use. Default: managers (and site administrators, who have every capability).
    // Users without it confirm every such action one by one.
    'local/aiconnect:standinggrant' => [
        'riskbitmask'  => RISK_DATALOSS,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => ['manager' => CAP_ALLOW],
    ],
];
