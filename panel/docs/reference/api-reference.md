# API reference

Every endpoint below is served under the workspace base path `/api/v1` on the panel address. Authenticate with a workspace API key as `Authorization: Bearer YOUR_API_KEY`; the workspace comes from the key. Responses use the `data` envelope and errors use an `error` object as described in the [API guide](/docs/guides/api).

The machine-readable OpenAPI 3.1 specification is always available from:

```http
GET /api/v1/openapi.json
```

Paths in the tables include the `/api/v1` base path, so `GET /api/v1/machines` is the full path. Each endpoint is listed with its MCP tool name; the same workspace role and key checks apply whether the call comes from REST or MCP. Keys never grant more than the role of the person who created them. Routes for extensions or packages appear only when those packages are installed.

## Workspace

The workspace itself, search, issues, activity and your own notification settings.

| Method  | Path                       | Tool                      |
| ------- | -------------------------- | ------------------------- |
| `GET`   | `/api/v1/workspace`        | `get_workspace`           |
| `PATCH` | `/api/v1/workspace`        | `update_workspace`        |
| `GET`   | `/api/v1/search`           | `search`                  |
| `GET`   | `/api/v1/issues`           | `list_issues`             |
| `POST`  | `/api/v1/issues/dismiss`   | `dismiss_issues`          |
| `GET`   | `/api/v1/activity`         | `get_activity`            |
| `GET`   | `/api/v1/me/notifications` | `get_my_notifications`    |
| `PATCH` | `/api/v1/me/notifications` | `update_my_notifications` |
| `GET`   | `/api/v1/theme`            | `get_dashboard_theme`     |
| `PUT`   | `/api/v1/theme/draft`      | `update_dashboard_theme`  |
| `POST`  | `/api/v1/theme/publish`    | `publish_dashboard_theme` |

## Machines

Servers running the AthelnOS daemon: details, maintenance, updates, known vulnerabilities, reboots and the firewall.

| Method   | Path                                               | Tool                            |
| -------- | -------------------------------------------------- | ------------------------------- |
| `GET`    | `/api/v1/machines`                                 | `list_machines`                 |
| `POST`   | `/api/v1/machines`                                 | `add_machine`                   |
| `GET`    | `/api/v1/machines/connections/{enrolment}`         | `get_machine_connection_status` |
| `GET`    | `/api/v1/machines/{machine}`                       | `get_machine`                   |
| `PATCH`  | `/api/v1/machines/{machine}`                       | `update_machine`                |
| `DELETE` | `/api/v1/machines/{machine}`                       | `remove_machine`                |
| `PUT`    | `/api/v1/machines/{machine}/icon`                  | `set_machine_icon`              |
| `DELETE` | `/api/v1/machines/{machine}/icon`                  | `remove_machine_icon`           |
| `POST`   | `/api/v1/machines/{machine}/maintenance`           | `start_maintenance`             |
| `DELETE` | `/api/v1/machines/{machine}/maintenance`           | `end_maintenance`               |
| `POST`   | `/api/v1/machines/{machine}/rescan`                | `rescan_machine`                |
| `POST`   | `/api/v1/machines/{machine}/clear-data`            | `clear_machine_data`            |
| `POST`   | `/api/v1/machines/{machine}/updates/check`         | `check_updates`                 |
| `GET`    | `/api/v1/machines/{machine}/updates`               | `get_updates_result`            |
| `POST`   | `/api/v1/machines/{machine}/updates/install`       | `install_updates`               |
| `POST`   | `/api/v1/machines/{machine}/packages`              | `install_packages`              |
| `POST`   | `/api/v1/machines/{machine}/reboot`                | `reboot_machine`                |
| `GET`    | `/api/v1/package-updates`                          | `list_package_updates`          |
| `GET`    | `/api/v1/vulnerabilities`                          | `list_vulnerabilities`          |
| `GET`    | `/api/v1/machines/{machine}/vulnerabilities`       | `list_vulnerabilities`          |
| `POST`   | `/api/v1/package-rollouts`                         | `create_package_rollout`        |
| `GET`    | `/api/v1/package-rollouts`                         | `get_package_rollout`           |
| `GET`    | `/api/v1/package-rollouts/{rollout}`               | `get_package_rollout`           |
| `POST`   | `/api/v1/machines/{machine}/disk-usage`            | `get_disk_usage`                |
| `GET`    | `/api/v1/machines/{machine}/firewall`              | `get_firewall`                  |
| `POST`   | `/api/v1/machines/{machine}/firewall/ports`        | `open_port`                     |
| `DELETE` | `/api/v1/machines/{machine}/firewall/ports/{port}` | `close_port`                    |

## Tags

Words you put on machines and projects to sort and filter them. Policies and the fleet status page can follow them.

| Method   | Path                       | Tool              |
| -------- | -------------------------- | ----------------- |
| `GET`    | `/api/v1/tags`             | `list_tags`       |
| `POST`   | `/api/v1/tags`             | `create_tag`      |
| `PATCH`  | `/api/v1/tags/{tag}`       | `update_tag`      |
| `DELETE` | `/api/v1/tags/{tag}`       | `delete_tag`      |
| `POST`   | `/api/v1/tags/{tag}/merge` | `merge_tags`      |
| `POST`   | `/api/v1/tags/assign`      | `tag_resources`   |
| `POST`   | `/api/v1/tags/unassign`    | `untag_resources` |

## Imports

Reading another platform, for now Dokploy, to see what would move into AthelnOS.

| Method | Path                            | Tool                  |
| ------ | ------------------------------- | --------------------- |
| `POST` | `/api/v1/imports/dokploy`       | `import_from_dokploy` |
| `GET`  | `/api/v1/imports`               | `get_import`          |
| `GET`  | `/api/v1/imports/{import}`      | `get_import`          |
| `POST` | `/api/v1/imports/{import}/move` | `move_import`         |
| `POST` | `/api/v1/imports/{import}/data` | `copy_import_data`    |

## Machine groups

Deprecated: machine groups are tags now. These work on tags and go away in a later release.

| Method   | Path                             | Tool                   |
| -------- | -------------------------------- | ---------------------- |
| `GET`    | `/api/v1/machine-groups`         | `list_machine_groups`  |
| `POST`   | `/api/v1/machine-groups`         | `create_machine_group` |
| `PATCH`  | `/api/v1/machine-groups/{group}` | `update_machine_group` |
| `DELETE` | `/api/v1/machine-groups/{group}` | `delete_machine_group` |

## Machine policies

Per-tag policies for updates, maintenance and automated actions on machines.

| Method  | Path                                | Tool                    |
| ------- | ----------------------------------- | ----------------------- |
| `GET`   | `/api/v1/machine-policies`          | `list_machine_policies` |
| `POST`  | `/api/v1/machine-policies`          | `create_machine_policy` |
| `PATCH` | `/api/v1/machine-policies/{policy}` | `update_machine_policy` |

## Services

What runs on a machine: containers and systemd units, their lifecycle, logs and commands.

| Method   | Path                                                     | Tool                  |
| -------- | -------------------------------------------------------- | --------------------- |
| `GET`    | `/api/v1/services`                                       | `list_services`       |
| `GET`    | `/api/v1/machines/{machine}/services`                    | `list_services`       |
| `POST`   | `/api/v1/machines/{machine}/services/hide`               | `hide_service`        |
| `POST`   | `/api/v1/machines/{machine}/services/unhide`             | `unhide_service`      |
| `GET`    | `/api/v1/machines/{machine}/services/{service}`          | `get_service`         |
| `PATCH`  | `/api/v1/machines/{machine}/services/{service}`          | `rename_service`      |
| `DELETE` | `/api/v1/machines/{machine}/services/{service}`          | `remove_service`      |
| `POST`   | `/api/v1/machines/{machine}/services/{service}/start`    | `start_service`       |
| `POST`   | `/api/v1/machines/{machine}/services/{service}/stop`     | `stop_service`        |
| `POST`   | `/api/v1/machines/{machine}/services/{service}/restart`  | `restart_service`     |
| `POST`   | `/api/v1/machines/{machine}/services/{service}/reload`   | `reload_service`      |
| `POST`   | `/api/v1/machines/{machine}/services/{service}/adopt`    | `adopt_service`       |
| `POST`   | `/api/v1/machines/{machine}/services/{service}/repair`   | `repair_service`      |
| `POST`   | `/api/v1/machines/{machine}/services/{service}/clone`    | `clone_service`       |
| `GET`    | `/api/v1/machines/{machine}/services/{service}/logs`     | `get_service_logs`    |
| `POST`   | `/api/v1/machines/{machine}/services/{service}/commands` | `run_command`         |
| `PUT`    | `/api/v1/machines/{machine}/services/{service}/icon`     | `set_service_icon`    |
| `DELETE` | `/api/v1/machines/{machine}/services/{service}/icon`     | `remove_service_icon` |

## Service groups

Groups of services on one machine.

| Method   | Path                                                     | Tool                        |
| -------- | -------------------------------------------------------- | --------------------------- |
| `GET`    | `/api/v1/machines/{machine}/service-groups`              | `list_service_groups`       |
| `POST`   | `/api/v1/machines/{machine}/service-groups`              | `create_service_group`      |
| `PATCH`  | `/api/v1/machines/{machine}/service-groups/{group}`      | `update_service_group`      |
| `DELETE` | `/api/v1/machines/{machine}/service-groups/{group}`      | `delete_service_group`      |
| `PUT`    | `/api/v1/machines/{machine}/service-groups/{group}/icon` | `set_service_group_icon`    |
| `DELETE` | `/api/v1/machines/{machine}/service-groups/{group}/icon` | `remove_service_group_icon` |

## Jobs

Work on a machine runs as a job. Follow it until it’s finished.

| Method | Path                        | Tool         |
| ------ | --------------------------- | ------------ |
| `GET`  | `/api/v1/jobs`              | `list_jobs`  |
| `GET`  | `/api/v1/jobs/{job}`        | `get_job`    |
| `POST` | `/api/v1/jobs/{job}/retry`  | `retry_job`  |
| `POST` | `/api/v1/jobs/{job}/cancel` | `cancel_job` |

## Apps and deploys

Deploy one-click templates or your own code, ship new versions, roll back and set domains.

| Method  | Path                                               | Tool                   |
| ------- | -------------------------------------------------- | ---------------------- |
| `GET`   | `/api/v1/templates`                                | `list_templates`       |
| `POST`  | `/api/v1/repositories/detect`                      | `detect_repository`    |
| `POST`  | `/api/v1/repositories/services`                    | `detect_services`      |
| `GET`   | `/api/v1/deploys`                                  | `list_deploys`         |
| `POST`  | `/api/v1/machines/{machine}/deploys/template`      | `deploy_template`      |
| `POST`  | `/api/v1/machines/{machine}/deploys/git`           | `deploy_from_git`      |
| `GET`   | `/api/v1/machines/{machine}/domains/check`         | `check_domain`         |
| `GET`   | `/api/v1/machines/{machine}/apps/{app}`            | `get_app`              |
| `GET`   | `/api/v1/machines/{machine}/apps/{app}/traffic`    | `get_site_traffic`     |
| `GET`   | `/api/v1/machines/{machine}/traffic`               | `list_site_traffic`    |
| `GET`   | `/api/v1/machines/{machine}/sites/{site}/traffic`  | `get_site_traffic`     |
| `POST`  | `/api/v1/machines/{machine}/sites/{site}/logging`  | `change_site_logging`  |
| `GET`   | `/api/v1/machines/{machine}/connections/{service}` | `get_connection`       |
| `POST`  | `/api/v1/machines/{machine}/apps/{app}/deploy`     | `deploy_new_version`   |
| `POST`  | `/api/v1/machines/{machine}/apps/{app}/redeploy`   | `redeploy_app`         |
| `POST`  | `/api/v1/machines/{machine}/apps/{app}/rollback`   | `rollback_app`         |
| `PUT`   | `/api/v1/machines/{machine}/apps/{app}/domain`     | `set_app_domain`       |
| `PATCH` | `/api/v1/machines/{machine}/apps/{app}/settings`   | `update_app_settings`  |
| `PATCH` | `/api/v1/machines/{machine}/apps/{app}/site`       | `update_site_settings` |

## Projects

Projects group apps, services, networks and connections into one workspace unit.

| Method | Path                                     | Tool                   |
| ------ | ---------------------------------------- | ---------------------- |
| `GET`  | `/api/v1/projects`                       | `list_projects`        |
| `POST` | `/api/v1/projects`                       | `create_project`       |
| `GET`  | `/api/v1/projects/{project}`             | `get_project`          |
| `POST` | `/api/v1/projects/{project}/parts`       | `add_to_project`       |
| `POST` | `/api/v1/projects/{project}/resources`   | `add_project_resource` |
| `POST` | `/api/v1/projects/{project}/connections` | `connect_project_app`  |

## Monitors

Uptime checks for sites, ports and machines.

| Method   | Path                                | Tool                |
| -------- | ----------------------------------- | ------------------- |
| `GET`    | `/api/v1/monitors`                  | `list_monitors`     |
| `POST`   | `/api/v1/monitors`                  | `create_monitor`    |
| `GET`    | `/api/v1/monitors/{monitor}`        | `get_monitor`       |
| `PATCH`  | `/api/v1/monitors/{monitor}`        | `update_monitor`    |
| `DELETE` | `/api/v1/monitors/{monitor}`        | `delete_monitor`    |
| `POST`   | `/api/v1/monitors/{monitor}/check`  | `check_monitor_now` |
| `POST`   | `/api/v1/monitors/{monitor}/pause`  | `pause_monitor`     |
| `POST`   | `/api/v1/monitors/{monitor}/resume` | `resume_monitor`    |
| `POST`   | `/api/v1/monitors/{monitor}/mute`   | `mute_monitor`      |
| `DELETE` | `/api/v1/monitors/{monitor}/mute`   | `unmute_monitor`    |

Monitor objects carry both the authoritative current state and the legacy recorded result:

- `currentStatus` is authoritative for current state: `up`, `down`, `pending`, `paused`, `stale` (scheduled checks stopped arriving) or `unknown` (no result and the initial grace has elapsed).
- `status`, `since` and `lastCheckedAt` are preserved for API v1 clients. `status` is the last debounced result (`up`, `down`, `pending`, `paused`), `since` is when that result changed and `lastCheckedAt` is the last probe time, including manual checks. Manual check paths may update the stored `status`/`since` and always update `lastCheckedAt` when the result is persisted, but they do not update `lastScheduledCheckAt`, restore a stale result or change scheduled health.
- `lastScheduledCheckAt` is the last scheduled probe time. It changes only for scheduled checks and is reset on monitor reconfiguration or resume. An old stored result without a scheduled timestamp becomes `stale` after the freshness grace; existing rows keep their result and do not get a historical `lastScheduledCheckAt` backfilled.
- A no-target probe failure is still a successful sweep result: the sweep ran and recorded the failure, so it counts for scheduled freshness and probe health even though the target check failed.

`GET /api/v1/monitors` filters with `status` on the legacy last recorded `status` value, and with `currentStatus` on the authoritative current status. Both filters apply before `limit` and `offset` paging. `type`, `machine`, `query` and `muted` work as before.

`GET /api/v1/monitors` and `GET /api/v1/monitors/{monitor}` also include top-level `schedulerHealth`: `scheduler` (`healthy`, `stale` or `unknown`), `probe` (`healthy`, `stale`, `unknown` or `failed`) and ISO timestamps `lastTickAt`, `lastStartedAt`, `lastSuccessfulRunAt` and `lastFailedRunAt`. It reports health and timestamps only.

`POST /api/v1/monitors/{monitor}/check` runs a manual probe. Its `note` reports that the manual probe passed or failed and the monitor's actual current state when that state is stale, unknown or pending; a manual probe does not make a stale monitor current and does not change `schedulerHealth` or `lastScheduledCheckAt`.

## Alerts

Where alerts go.

| Method  | Path                      | Tool                    |
| ------- | ------------------------- | ----------------------- |
| `GET`   | `/api/v1/alerts/settings` | `get_alert_settings`    |
| `PATCH` | `/api/v1/alerts/settings` | `update_alert_settings` |
| `POST`  | `/api/v1/alerts/test`     | `send_test_alert`       |

## Status pages

Each machine’s public status page, and the workspace’s fleet page.

| Method  | Path                                                | Tool                       |
| ------- | --------------------------------------------------- | -------------------------- |
| `GET`   | `/api/v1/status-pages`                              | `list_status_pages`        |
| `GET`   | `/api/v1/status-pages/preview`                      | `preview_status_page`      |
| `GET`   | `/api/v1/status-pages/fleet`                        | `get_fleet_status_page`    |
| `PATCH` | `/api/v1/status-pages/fleet`                        | `update_fleet_status_page` |
| `GET`   | `/api/v1/status-pages/incidents`                    | `list_status_incidents`    |
| `POST`  | `/api/v1/status-pages/incidents`                    | `post_status_incident`     |
| `POST`  | `/api/v1/status-pages/incidents/{incident}/updates` | `update_status_incident`   |
| `GET`   | `/api/v1/machines/{machine}/status-page`            | `get_status_page`          |
| `PATCH` | `/api/v1/machines/{machine}/status-page`            | `update_status_page`       |
| `PUT`   | `/api/v1/machines/{machine}/status-page/layout`     | `arrange_status_page`      |

## Workflows

Automations: a trigger and the steps that follow it, and their runs.

| Method   | Path                                 | Tool                      |
| -------- | ------------------------------------ | ------------------------- |
| `GET`    | `/api/v1/workflows`                  | `list_workflows`          |
| `POST`   | `/api/v1/workflows`                  | `create_workflow`         |
| `GET`    | `/api/v1/workflows/reference`        | `get_workflow_reference`  |
| `GET`    | `/api/v1/workflows/templates`        | `list_workflow_templates` |
| `GET`    | `/api/v1/workflows/{workflow}`       | `get_workflow`            |
| `PATCH`  | `/api/v1/workflows/{workflow}`       | `update_workflow`         |
| `DELETE` | `/api/v1/workflows/{workflow}`       | `delete_workflow`         |
| `POST`   | `/api/v1/workflows/{workflow}/runs`  | `run_workflow`            |
| `GET`    | `/api/v1/workflow-runs`              | `list_workflow_runs`      |
| `GET`    | `/api/v1/workflow-runs/{run}`        | `get_workflow_run`        |
| `POST`   | `/api/v1/workflow-runs/{run}/cancel` | `cancel_workflow_run`     |

## Agents

Coding tasks run with Claude Code, Codex or OpenCode on connected machines.

| Method | Path                                               | Tool                       |
| ------ | -------------------------------------------------- | -------------------------- |
| `GET`  | `/api/v1/agents/machines`                          | `list_agent_machines`      |
| `GET`  | `/api/v1/agents/tasks`                             | `list_agent_tasks`         |
| `POST` | `/api/v1/agents/tasks`                             | `start_agents`             |
| `GET`  | `/api/v1/agents/tasks/{task}`                      | `get_agent_task`           |
| `POST` | `/api/v1/agents/tasks/{task}/agents`               | `add_agents`               |
| `POST` | `/api/v1/agents/tasks/{task}/stop`                 | `stop_agent_task`          |
| `POST` | `/api/v1/agents/tasks/{task}/agents/{agent}/merge` | `merge_agent_pull_request` |

## Backups

Backups of the services AthelnOS manages, and restoring them.

| Method   | Path                                               | Tool                        |
| -------- | -------------------------------------------------- | --------------------------- |
| `GET`    | `/api/v1/backups`                                  | `list_backups`              |
| `GET`    | `/api/v1/backups/destinations`                     | `list_backup_destinations`  |
| `POST`   | `/api/v1/backups/destinations`                     | `add_backup_destination`    |
| `POST`   | `/api/v1/backups/destinations/{destination}/check` | `check_backup_destination`  |
| `DELETE` | `/api/v1/backups/destinations/{destination}`       | `remove_backup_destination` |
| `POST`   | `/api/v1/backups/{backup}/restore`                 | `restore_backup`            |
| `POST`   | `/api/v1/machines/{machine}/backups`               | `run_backup`                |
| `PATCH`  | `/api/v1/machines/{machine}/backup-settings`       | `update_backup_settings`    |

## Logs

Search the logs your machines ship.

| Method | Path                 | Tool            |
| ------ | -------------------- | --------------- |
| `GET`  | `/api/v1/logs`       | `search_logs`   |
| `GET`  | `/api/v1/logs/stats` | `get_log_stats` |

## Team

Members, roles and invitations.

| Method   | Path                               | Tool                 |
| -------- | ---------------------------------- | -------------------- |
| `GET`    | `/api/v1/members`                  | `list_members`       |
| `PATCH`  | `/api/v1/members/{member}`         | `change_member_role` |
| `DELETE` | `/api/v1/members/{member}`         | `remove_member`      |
| `GET`    | `/api/v1/roles`                    | `list_roles`         |
| `POST`   | `/api/v1/invitations`              | `invite_member`      |
| `DELETE` | `/api/v1/invitations/{invitation}` | `cancel_invitation`  |
