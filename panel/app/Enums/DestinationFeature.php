<?php

namespace App\Enums;

enum DestinationFeature: string
{
    case MonitorProbe = 'monitor_probe';
    case MonitorWebhook = 'monitor_webhook';
    case WorkflowHttp = 'workflow_http';
    case IntegrationAi = 'integration_ai';
    case IntegrationGitlab = 'integration_gitlab';
    case IntegrationProxmox = 'integration_proxmox';
    case IntegrationNetbird = 'integration_netbird';
    case BackupStorage = 'backup_storage';
    case ImageRegistry = 'image_registry';
    case RemoteImage = 'remote_image';
    case DeployRef = 'deploy_ref';
    case LogStore = 'log_store';
    case IntegrationN8n = 'integration_n8n';
    case IntegrationGrafana = 'integration_grafana';
    case IntegrationOpenbao = 'integration_openbao';
    case IntegrationDokploy = 'integration_dokploy';

    public function envKey(): string
    {
        return 'ATHELNOS_ALLOWED_'.strtoupper($this->value).'_ORIGINS';
    }
}
