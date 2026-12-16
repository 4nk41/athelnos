# Coding agents

Agents in AthelnOS run Claude Code, Codex or OpenCode as coding tasks against one of your connected machines. Each task can run several agents side by side, and each agent can hand back a pull request for you to review or merge.

## Requirements

- The Agents feature must be enabled on the install.
- Your workspace plan must include automations (Pro or Scale), unless the task runs on hosted agents from a package that provides its own capacity.
- You need permission to manage machines in the workspace.
- Two-factor authentication must be enabled on your account before an agent task can start.
- To produce a pull request, connect a GitHub repository the workspace can use. The repository is entered as `owner/name` or as its GitHub URL, with an optional branch. If you do not need a pull request, leave the repository empty and ask the agent to work on the task directly.
- For OpenCode, choose a model such as `ollama/qwen3-coder:30b`. Claude Code and Codex use their default model unless you provide one.

## Start a task

Open **Agents** in the workspace and choose **New task**:

1. Pick the machine and a running container on that machine that can host the coding agent. The Agents page lists containers on connected machines; a package may also offer a hosted machine option when available.
2. Pick the agent: **Claude Code**, **Codex** or **OpenCode**.
3. Describe what the agent should do in the prompt. Add a title if you want it to appear in the task list and activity.
4. Optionally give a GitHub repository, branch, setup command, check command, and time limit. The time limit is between 5 and 60 minutes; the default is 20 minutes.
5. Choose how many agents should work in parallel. You can run more than one agent on the same prompt and compare their results.
6. Choose whether to start now or, where scheduling is available, at a time such as tonight.

You can also open the Agents page from a machine, service or log context; the task form can pick up that context so the prompt starts with the relevant details.

The Agents page and task page show live status, the agent's progress, changes, costs or usage, logs, and any pull request it opened. You can follow up with another run, stop a running task, open the changed files, or delete a finished task. Combining a task's changes, previewing them, or deploying them are separate actions from starting the agent and use the same checks as the rest of the workspace.

## Models and keys

Agents use the AI providers configured for the workspace. Open **Settings › AI and MCP** (or **AI keys** on the Agents page) to choose the model for each feature or add a provider key. Workspace AI keys are shared with MCP; they are not shown again after creation.

If an agent needs a provider the workspace does not have configured, add a provider key or use a model served by a connected machine (for example an Ollama model for OpenCode). Models that are available depend on the providers enabled on the install and the keys added to the workspace.

## Pull requests and safety

A task with a repository can ask the agent to work on a branch and open a pull request. Review the diff and pull request before merging. Agents run commands inside containers on machines you control; the workspace role of the person who started the task determines what the agent can reach. Treat agent output like any other automated change: check it, test it and merge deliberately.

## API and related documentation

Agent tasks can also be started and followed through the REST API under the Agents endpoints in the [API reference](/docs/reference/api-reference). Related guides:

- [The AthelnOS API](/docs/guides/api)
- [Connect an AI app](/docs/guides/ai-apps)
- [AI and MCP setup](/docs/guides/ai-apps-setup)
