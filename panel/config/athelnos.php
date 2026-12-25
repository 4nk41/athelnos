<?php

return [
    'status_page' => env('ATHELNOS_STATUS_PAGE'),

    'support_email' => env('ATHELNOS_SUPPORT_EMAIL'),

    'docs_url' => env('ATHELNOS_DOCS_URL'),

    'egress_ip' => env('ATHELNOS_EGRESS_IP'),

    // The panel and the daemon ship their source with every install.
    'open_source' => (bool) env('ATHELNOS_OPEN_SOURCE', true),

    'edition' => env('ATHELNOS_EDITION', 'self-hosted'),

    // Log capture is bounded by server wall clock even across outages and
    // restarts. The default window is 24 hours; the byte ceiling falls back
    // to the workspace plan or self-hosted limit when left unset.
    'log_capture_window_hours' => env('ATHELNOS_LOG_CAPTURE_WINDOW_HOURS', 24),
    'log_storage_bytes' => env('ATHELNOS_LOG_STORAGE_BYTES'),

    // Where workspaces live: https://<this>/<workspace-slug>/... Empty means
    // cloud.<APP_DOMAIN> on AthelnOS Cloud and APP_DOMAIN itself when self-hosted.
    'dashboard_domain' => env('DASHBOARD_DOMAIN'),

    'sign_ups' => env('ATHELNOS_SIGN_UPS', 'closed'),

    // The Agents page (coding agents on your own machines). A preview: off
    // unless ATHELNOS_AGENTS is set.
    'agents' => (bool) env('ATHELNOS_AGENTS', false),

    // Self-hosted behind a Cloudflare Tunnel (ATHELNOS_TUNNEL=cloudflare):
    // cloudflared hands the panel plain HTTP from inside the server, so the
    // visitor's address comes from Cloudflare's headers.
    'tunnel' => env('ATHELNOS_TUNNEL'),

    // cloudflared's ready check, on its metrics port next to the panel.
    'tunnel_ready_url' => env('ATHELNOS_TUNNEL_READY_URL', 'http://cloudflared:20241/ready'),

    'brand' => [
        'company' => env('ATHELNOS_COMPANY'),
        'address' => env('ATHELNOS_COMPANY_ADDRESS'),
        'website' => env('ATHELNOS_WEBSITE_NAME'),
        'terms_url' => env('ATHELNOS_TERMS_URL'),
        'privacy_url' => env('ATHELNOS_PRIVACY_URL'),
        'source_url' => env('ATHELNOS_SOURCE_URL', 'https://github.com/4nk41/athelnos'),
        'discord_url' => env('ATHELNOS_DISCORD_URL'),
        'agent_email' => env('ATHELNOS_AGENT_EMAIL'),
    ],

    'install' => [
        'docker' => (bool) env('ATHELNOS_DOCKER', false),
        'path' => env('ATHELNOS_INSTALL_PATH'),
    ],

    'updates' => [
        'version_file' => base_path('VERSION'),
        // Empty: self-hosted installs do not call an upstream release feed.
        'feed_url' => env('ATHELNOS_UPDATE_FEED_URL'),
    ],

    'telemetry' => [
        'enabled' => (bool) env('ATHELNOS_TELEMETRY', false),
        'url' => env('ATHELNOS_TELEMETRY_URL'),
    ],

    // Audit entries older than after_days are copied to this disk once each.
    // Empty means no archive: set a filesystems.php disk backed by an
    // S3-compatible bucket or a local volume. logs:prune still owns local
    // retention; archiving never deletes anything.
    'audit_archive' => [
        'disk' => env('ATHELNOS_AUDIT_ARCHIVE_DISK'),
        'prefix' => env('ATHELNOS_AUDIT_ARCHIVE_PREFIX', 'audit'),
        'after_days' => (int) env('ATHELNOS_AUDIT_ARCHIVE_AFTER_DAYS', 1),
        'batch' => (int) env('ATHELNOS_AUDIT_ARCHIVE_BATCH', 5_000),
    ],

    'self_hosted' => [
        'mcp_calls' => env('ATHELNOS_SELF_HOSTED_MCP_CALLS'),
        'log_retention_days' => env('ATHELNOS_SELF_HOSTED_LOG_RETENTION_DAYS', 30),
        'log_lines_per_day' => env('ATHELNOS_SELF_HOSTED_LOG_LINES_PER_DAY', 5_000_000),
        'log_storage_bytes' => env('ATHELNOS_SELF_HOSTED_LOG_STORAGE_BYTES', 10 * 1024 * 1024 * 1024),
        'activity_retention_days' => env('ATHELNOS_SELF_HOSTED_ACTIVITY_RETENTION_DAYS', 365),
        'monitors' => env('ATHELNOS_SELF_HOSTED_MONITORS', 1_000),
        'min_monitor_interval' => env('ATHELNOS_SELF_HOSTED_MIN_MONITOR_INTERVAL', 30),
        'status_subscribers' => env('ATHELNOS_SELF_HOSTED_STATUS_SUBSCRIBERS', 100_000),
        'api_requests_per_minute' => env('ATHELNOS_SELF_HOSTED_API_REQUESTS_PER_MINUTE', 1_000),
        'app_copies' => env('ATHELNOS_SELF_HOSTED_APP_COPIES'),
    ],

    'workflow_outside_emails_per_day' => (int) env('ATHELNOS_WORKFLOW_OUTSIDE_EMAILS_PER_DAY', 200),

    'legacy_admin_emails' => (string) env('ATHELNOS_ADMIN_EMAILS', ''),
];
