<?php

return [
    'audit_retention_days' => (int) env('VASMAX_AUDIT_RETENTION_DAYS', 30),
    'require_flow_core' => (bool) env('VASMAX_REQUIRE_FLOW_CORE', false),
    'product_version' => env('VASMAX_PRODUCT_VERSION', ''),
    'panel_revision' => env('VASMAX_PANEL_REVISION', ''),
    'release_read_token' => env('VASMAX_RELEASE_READ_TOKEN'),
    'legacy_admin_manifest_sha256' => env('VASMAX_LEGACY_ADMIN_MANIFEST_SHA256'),
];
