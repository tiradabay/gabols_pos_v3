<?php

require_once __DIR__ . '/../app/Helpers/DeploymentUrl.php';

return [
    // Cash checkout activated for the existing POS payment flow.
    'cash_checkout_enabled' => true,
    // Supervised client demo only; permanent production activation is not approved.
    'gcash_payments_enabled' => true,
    'app_name' => 'Gabol\'s Coffee & More POS',
    'timezone' => 'Asia/Manila',
    'currency' => '₱',
    'base_url' => DeploymentUrl::baseUrl($_SERVER),
];
