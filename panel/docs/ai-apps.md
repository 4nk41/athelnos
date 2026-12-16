# Connect an AI app

AthelnOS runs a Model Context Protocol (MCP) server for every workspace. You can connect an AI app such as Claude, ChatGPT, Claude Code, Codex, Cursor, VS Code/Copilot or Windsurf to a workspace, then ask it to inspect machines, services, deploys, monitors, backups, logs, workflows and team settings, or to make changes you approve.

MCP is experimental. Actions can fail halfway, an AI can misread what you asked, and you could lose data. Review the MCP terms in the panel and accept them before connecting the first app.

## Server address and authentication

Each workspace has a remote MCP endpoint at:

```text
https://your-panel-host/<workspace>/mcp
```

Use the exact **Server URL** shown on **Settings › AI and MCP**: the panel fills in your host and workspace slug for you. AI apps connect with Streamable HTTP.

The panel supports OAuth for MCP clients:

- Apps can discover the authorization server and protected-resource metadata from the well-known endpoints published on the panel domain.
- Clients register through the standard OAuth registration endpoint and use authorization code with PKCE (`S256`).
- When you connect an app, AthelnOS opens an approval page showing the workspace and the access requested. Approve only if you recognize the client.
- Access tokens and refresh tokens are scoped to the workspace and to `workspace:read`, `workspace:write` and `workspace:commands`. Read access lets the app see workspace data; write lets it make changes; commands require two-factor authentication on your account and an unlocked console.
- The app acts as you, so it never gets more access than your workspace role allows.

An MCP server card is published at `/.well-known/mcp/server-card.json`, and the OAuth authorization server metadata is at `/.well-known/oauth-authorization-server`. These let compatible clients discover the server without manual configuration.

## Connect a client

1. Open the workspace's **Settings › AI and MCP** page, read the experimental notice and accept the MCP terms.
2. Copy the **Server URL**.
3. Follow the steps for your app on that page. For example, Claude uses **Settings › Connectors › Add custom connector** and accepts the server URL without OAuth fields; when you choose Connect, AthelnOS opens the approval page. ChatGPT uses **Settings › Apps & Connectors › Advanced settings** with Developer mode enabled, then **Create** with OAuth. Claude Code and Codex can also be configured from a terminal with the command shown in the panel.
4. Approve the connection in AthelnOS and return to the app.
5. Ask the app a small read-only question first, such as listing workspace machines, before asking it to change anything.

If an app cannot use OAuth, create an API key on the same page instead. Choose what the key may do (read, write or commands), copy the secret when it is shown, and paste it into the app's auth header configuration. The page shows a ready-made snippet for common clients. Keys can be revoked at any time; revoking or disconnecting stops access immediately.

## Tool calls and limits

MCP tool calls are recorded in the workspace's recent activity so you can see what an app asked for and whether it worked. The **AI tool calls** section tracks monthly usage against your allowance and includes an upgrade link when your plan has one. Each workspace member can keep up to 20 active MCP API keys; OAuth connections appear separately and can be disconnected from **Keys and connected apps**.

Command-scoped access needs two-factor authentication and a console unlock. Owners and admins can see connections made by other members; other members see their own. Workspace AI provider settings live on the same page: choose the model for each feature or add a provider key under **Model for each feature**.

## Related documentation

- [AI and MCP setup](/docs/guides/ai-apps-setup) — set up models, accept the terms and connect your first app.
- [The AthelnOS API](/docs/guides/api) — REST API keys and endpoints.
- [Agents](/docs/guides/agents) — coding agents running on your machines.
