<?php

// config for Itstudioat/Spa
return [
    'version' => '0.3.3',
    'logo' => 'logo.png',
    'copyright' => '(c) 2025 ITStudio.at by Günther Kron',
    'title' => 'Spa',
    'company' => 'ItStudio.at',
    'web_throttle' => 200, // web-requests per user per minute
    'api_throttle' => 600, // api-requests per user per minute
    'global_throttle' => 400, // all-requests per minute
    'multiple_choice_ingress_throttle' => 1200, // requests per minute and IP before attempt lookup
    'token_expire_time' => 30, // minutes when token expires
    'local_hopper_proof_reuse' => filter_var(env('SCHOOLTOOL_LOCAL_HOPPER_REUSE', false), FILTER_VALIDATE_BOOLEAN),
    'local_persistent_session' => filter_var(env('SCHOOLTOOL_LOCAL_PERSISTENT_SESSION', false), FILTER_VALIDATE_BOOLEAN),
    'register_admin_allowed' => filter_var(env('SCHOOLTOOL_ADMIN_SELF_REGISTRATION', false), FILTER_VALIDATE_BOOLEAN),
    'registered_admin_must_be_confirmed' => true,
    'timeout' => 3000, // timeout for messages
    'pagination' => 20, // Amount of records displayed at once
];
