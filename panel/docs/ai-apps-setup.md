# AI and MCP setup

Use this guide to prepare a workspace for AI apps and connect the first client over MCP.

## 1. Choose workspace models (optional)

Open **Settings › AI and MCP** and look at **Model for each feature**. The workspace can use AthelnOS's built-in model or a provider you configure. Add a provider key if you want a specific provider or model; provider keys are stored for the workspace and are never shown again after creation. Provider changes apply to the features that use that provider.

This step is optional for read-only MCP exploration, but it is required for features that run AI actions, such as coding agents that use a workspace provider. For OpenCode agents, also choose an explicit model when creating the task.

## 2. Accept the MCP terms

On **Settings › AI and MCP**, read **Before you connect an AI app** and accept:

> MCP is experimental, may cause data loss, and I accept the AthelnOS MCP terms.

You must accept the terms before creating an MCP key. The terms explain that an AI app can act with your role in the workspace and that you should review its actions.

## 3. Copy the workspace server URL

The **Connect an AI app** section shows the Server URL for the current workspace, for example:

```text
https://your-panel-host/<workspace>/mcp
```

Use the exact URL shown on the page, not a different host or path. The panel handles OAuth metadata and the MCP server on that address. Click **Copy** and keep the page open while you configure the client.

## 4. Connect your app

Pick the client from the list on the page and follow its steps:

- **Claude** — open Settings › Connectors, choose **Add custom connector**, name it AthelnOS, paste the server URL and leave the OAuth fields empty. Choose **Connect** and approve the workspace and access in AthelnOS.
- **ChatGPT** — open Settings › Apps & Connectors › Advanced settings and enable Developer mode, then choose **Create**, name the connector, paste the server URL and select OAuth. Approve the connection in AthelnOS, then enable AthelOS from the tools menu in a chat.
- **Claude Code** — add the HTTP transport with the command shown on the page, run `/mcp`, choose **athelnos** and authenticate in the browser.
- **Codex** — in the Codex app open Plugins › MCPs, add a Streamable HTTP server with the URL and authenticate; in the CLI use the command shown in the panel and `codex mcp login athelnos`.
- **Cursor** — in Agent mode add a custom MCP server with the HTTP transport and the server URL, then authenticate when prompted.
- **VS Code / Copilot** and **Windsurf** — follow the steps shown for that client on the page.

When AthelnOS opens the approval screen, check that the workspace and the requested access match what you intended, then approve. The connection appears under **Keys and connected apps** with the app name and owner.

### Apps without OAuth

If your client cannot sign in with OAuth, choose **Use an API key instead** on the page. Create a key with a name such as `Cursor on my laptop`, choose what it may do and copy the one-time secret:

- **See your workspace** — read access to machines, services, monitors, status pages, workflows, backups, logs and activity.
- **Make changes** — read plus write actions your role allows.
- **Run commands** — read plus write plus shell commands inside containers. The key owner must have two-factor authentication enabled, and the console must be unlocked before the key can run commands.

For API keys, choose a client such as Cursor to see the exact configuration snippet, or use the `Authorization: Bearer <key>` header with the server URL. A key acts as you with your role in the workspace and works only for that workspace. You can keep up to 20 active keys per user per workspace; revoke one from the same page to stop it immediately.

## 5. Check usage and permissions

- **AI tool calls** shows this month's usage against your allowance and whether an upgrade is available.
- **Recent activity** lists calls made through MCP, including the tool, whether it worked and its status.
- **Keys and connected apps** lists API keys and OAuth connections. Owners and admins see all members' connections; other members see their own. Use **Revoke** for a key or **Disconnect** for an OAuth app to stop access.
- A read-only key or a member with only read permissions can inspect workspace data but cannot deploy, change settings or run commands. Commands always require two-factor authentication and console unlock.
- If an app cannot connect, confirm you accepted the MCP terms, copied the exact Server URL, and that the panel is reachable over HTTPS from the app. For OAuth, check the client supports remote MCP with Streamable HTTP and dynamic client registration.

## What to do next

Ask the app for a read-only summary first, for example “List the machines in this workspace.” Once you are comfortable, use it to check monitors, inspect deploys or troubleshoot services. Review changes before approving destructive actions.

## Related documentation

- [Connect an AI app](/docs/guides/ai-apps) — protocol, OAuth details and client list.
- [The AthelnOS API](/docs/guides/api) — create and use REST API keys.
- [Coding agents](/docs/guides/agents) — run coding agents on your machines.
