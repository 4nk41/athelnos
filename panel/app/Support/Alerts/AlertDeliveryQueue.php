<?php

namespace App\Support\Alerts;

use App\Enums\DestinationFeature;
use App\Enums\WorkspaceRole;
use App\Jobs\DeliverAlert;
use App\Models\AlertDelivery;
use App\Models\Monitor;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Integrations\Chat\ChatAlert;
use App\Support\Integrations\Chat\ChatTarget;
use App\Support\Integrations\Chat\ChatTargets;
use App\Support\Integrations\Chat\ThreadedChat;
use App\Support\Mail\MailHealth;
use App\Support\Monitors\AlertKinds;
use App\Support\Monitors\MonitorProbe;
use App\Support\Network\DestinationDenied;
use App\Support\Network\DestinationPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use ReflectionObject;
use Throwable;

final class AlertDeliveryQueue
{
    public function __construct(
        private readonly DestinationPolicy $destinations,
        private readonly ChatTargets $chats,
    ) {}

    /**
     * @param  list<string>  $lines
     * @param  array<string, mixed>  $extra
     * @return list<int> the newly queued delivery ids
     */
    public function enqueue(Monitor $monitor, string $event, string $subject, array $lines, string $url, bool $bad, string $actionLabel, array $extra = [], ?string $anchor = null): array
    {
        return $this->enqueueMonitor($monitor, $event, $subject, $lines, $url, $bad, $actionLabel, $extra, $anchor);
    }

    /**
     * @param  list<string>  $lines
     * @param  array<string, mixed>  $extra
     * @return list<int> the newly queued delivery ids
     */
    public function enqueueMonitor(Monitor $monitor, string $event, string $subject, array $lines, string $url, bool $bad, string $actionLabel, array $extra = [], ?string $anchor = null): array
    {
        $monitor->loadMissing(['workspace', 'machine']);
        $workspace = $monitor->workspace;

        if (! $monitor->alerts || $monitor->muted()) {
            return [];
        }
        if (! AlertKinds::allows($workspace, $event)) {
            return [];
        }

        $anchor ??= $this->anchor($monitor, $event);
        $severity = AlertRouter::severityFor($event, $bad);
        $target = AlertRouter::primaryTarget($event, $extra, $monitor, $workspace);
        $channels = AlertRouter::channelsFor($workspace, $event, $severity, $extra, $monitor);
        $base = [
            'event' => $event,
            'severity' => $severity,
            'subject' => $subject,
            'lines' => $lines,
            'url' => $url,
            'bad' => $bad,
            'actionLabel' => $actionLabel,
            'extra' => $extra,
        ];
        $rows = [];

        if (in_array('mail', $channels, true) && ($workspace->alert_email ?? true) === true) {
            foreach ($this->recipients($workspace, $bad) as $user) {
                $email = trim((string) $user->email);
                if ($email === '') {
                    continue;
                }
                $rows[] = ['channel' => 'mail', 'target' => $email, 'payload' => $base, 'variant' => 'mail'];
            }
        }

        $webhook = $workspace->alert_webhook_url;
        if (in_array('webhook', $channels, true) && is_string($webhook) && trim($webhook) !== '') {
            $rows[] = ['channel' => 'webhook', 'target' => trim($webhook), 'payload' => $base, 'variant' => 'webhook'];
        }

        if (in_array('chat', $channels, true)) {
            $chatAlert = new ChatAlert($workspace, $event, $subject, $lines, $url, $bad, $actionLabel, $extra);
            foreach ($this->chatEndpoints($chatAlert) as $endpoint) {
                $payload = $base + [
                    'chat' => $endpoint['chat'],
                    'integrationId' => $endpoint['integration'],
                    'customOnly' => $endpoint['customOnly'],
                ];
                $rows[] = [
                    'channel' => 'chat',
                    'target' => $endpoint['destination'],
                    'payload' => $payload,
                    'variant' => 'chat:'.($endpoint['chat'] ?? 'custom').':'.($endpoint['integration'] ?? '-'),
                ];
            }
        }

        $created = [];
        foreach ($rows as $row) {
            $key = $this->dedupeKey($workspace->id, $monitor->id, $anchor, $event, $row['channel'], $row['target'], $row['variant']);
            $delivery = $this->firstOrCreateDelivery($key, [
                'workspace_id' => $workspace->id,
                'monitor_id' => $monitor->id,
                'event' => $event,
                'severity' => $severity,
                'channel' => $row['channel'],
                'target' => $row['target'],
                'target_type' => $target['type'],
                'target_key' => $target['key'],
                'payload' => $row['payload'],
                'state' => AlertDelivery::QUEUED,
                'attempts' => 0,
                'next_attempt_at' => null,
            ]);
            if ($delivery->wasRecentlyCreated) {
                $created[] = $delivery;
            }
        }

        if ($created !== []) {
            $escalation = AlertPolicy::escalation($workspace);
            if ($escalation['enabled'] && $bad
                && ($escalation['severity'] === 'any' || $escalation['severity'] === $severity)) {
                foreach ($created as $delivery) {
                    if (! in_array($delivery->channel, $escalation['channels'], true)) {
                        continue;
                    }
                    $delivery->forceFill([
                        'escalate_at' => now()->addSeconds($escalation['after_seconds']),
                    ])->save();
                }
            }
        }

        foreach ($created as $delivery) {
            DeliverAlert::dispatch($delivery->id);
        }

        return array_map(fn (AlertDelivery $delivery): int => $delivery->id, $created);
    }

    /**
     * One bounded follow-up delivery for an unacknowledged alert. Escalation
     * never chains: the follow-up has escalation_level 1 and no escalate_at.
     *
     * @param  array{enabled: bool, after_seconds: int, severity: string, channels: list<string>}  $policy
     */
    public function escalate(AlertDelivery $original, array $policy): ?AlertDelivery
    {
        if (! $policy['enabled'] || ! in_array($original->channel, $policy['channels'], true)) {
            return null;
        }
        $workspace = $original->workspace()->first();
        if (! $workspace instanceof Workspace) {
            return null;
        }

        $payload = $original->payload;
        $subject = (string) ($payload['subject'] ?? $original->event);
        if (! str_starts_with($subject, 'Escalation: ')) {
            $payload['subject'] = 'Escalation: '.$subject;
        }
        $payload['escalation'] = [
            'from' => $original->id,
            'level' => 1,
        ];

        $key = $this->dedupeKey(
            $workspace->id,
            $original->monitor_id,
            'escalate:'.$original->id,
            $original->event,
            $original->channel,
            (string) $original->target,
            'escalation',
        );
        $delivery = $this->firstOrCreateDelivery($key, [
            'workspace_id' => $workspace->id,
            'monitor_id' => $original->monitor_id,
            'event' => $original->event,
            'severity' => $original->severity,
            'channel' => $original->channel,
            'target' => $original->target,
            'target_type' => $original->target_type,
            'target_key' => $original->target_key,
            'payload' => $payload,
            'state' => AlertDelivery::QUEUED,
            'attempts' => 0,
            'next_attempt_at' => null,
            'escalated_at' => now(),
            'escalation_level' => 1,
            'escalate_at' => null,
        ]);

        if ($delivery->wasRecentlyCreated) {
            DeliverAlert::dispatch($delivery->id);
        }

        return $delivery;
    }

    public function deliver(int $deliveryId): void
    {
        $delivery = AlertDelivery::claim($deliveryId);
        if ($delivery === null) {
            return;
        }

        try {
            $result = $this->attempt($delivery);
        } catch (Throwable) {
            $result = AlertSendResult::transient('delivery_failed', 'The alert couldn’t be delivered.');
        }

        $this->finish($delivery, $result);
    }

    public function deliverDue(int $limit = 100): int
    {
        $now = now();
        $ids = AlertDelivery::query()
            ->where('attempts', '<', AlertDelivery::MAX_ATTEMPTS)
            ->where(function ($query) use ($now): void {
                $query->where(function ($query) use ($now): void {
                    $query->where('state', AlertDelivery::QUEUED)
                        ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now));
                })->orWhere(function ($query) use ($now): void {
                    $query->where('state', AlertDelivery::SENDING)
                        ->whereNotNull('lease_expires_at')
                        ->where('lease_expires_at', '<=', $now);
                });
            })
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->pluck('id');

        $delivered = 0;
        foreach ($ids as $id) {
            if (is_int($id) || is_string($id)) {
                $before = AlertDelivery::query()->find((int) $id);
                if ($before === null) {
                    continue;
                }
                $claimed = AlertDelivery::claim((int) $id);
                if ($claimed !== null) {
                    try {
                        $result = $this->attempt($claimed);
                    } catch (Throwable) {
                        $result = AlertSendResult::transient('delivery_failed', 'The alert couldn’t be delivered.');
                    }
                    $this->finish($claimed, $result);
                    $delivered++;
                }
            }
        }

        return $delivered;
    }

    private function finish(AlertDelivery $delivery, AlertSendResult $result): void
    {
        $now = now();

        if ($result->isAccepted()) {
            $delivery->forceFill([
                'state' => AlertDelivery::ACCEPTED,
                'accepted_at' => $now,
                'next_attempt_at' => null,
                'lease_expires_at' => null,
                'reason_code' => null,
                'reason' => null,
            ])->save();

            return;
        }

        if ($result->isSkipped()) {
            $delivery->forceFill([
                'state' => AlertDelivery::SKIPPED,
                'accepted_at' => null,
                'next_attempt_at' => null,
                'lease_expires_at' => null,
                'reason_code' => $result->code,
                'reason' => $this->reason($result->reason),
            ])->save();

            return;
        }

        if ($result->isPermanent() || $delivery->attempts >= AlertDelivery::MAX_ATTEMPTS) {
            $delivery->forceFill([
                'state' => AlertDelivery::FAILED,
                'accepted_at' => null,
                'next_attempt_at' => null,
                'lease_expires_at' => null,
                'reason_code' => $result->code,
                'reason' => $this->reason($result->reason),
            ])->save();

            return;
        }

        $index = max(0, min(count(AlertDelivery::BACKOFF) - 1, $delivery->attempts - 1));
        $delay = AlertDelivery::BACKOFF[$index];
        $delivery->forceFill([
            'state' => AlertDelivery::QUEUED,
            'accepted_at' => null,
            'next_attempt_at' => $now->copy()->addSeconds($delay),
            'lease_expires_at' => null,
            'reason_code' => $result->code,
            'reason' => $this->reason($result->reason),
        ])->save();

        $queue = app('queue');
        $faked = class_exists(QueueFake::class)
            && $queue instanceof QueueFake;
        if ($faked || config('queue.default') !== 'sync') {
            DeliverAlert::dispatch($delivery->id)->delay($delay);
        }
    }

    private function attempt(AlertDelivery $delivery): AlertSendResult
    {
        $workspace = $delivery->workspace()->first();
        if (! $workspace instanceof Workspace) {
            return AlertSendResult::skipped('workspace_missing', 'The workspace no longer exists.');
        }

        $event = $delivery->event;
        $payload = $delivery->payload;

        if (in_array($event, ['monitor.down', 'monitor.up', 'certificate.expiring'], true)) {
            $monitor = $delivery->monitor()->with('machine')->first();
            if (! $monitor instanceof Monitor) {
                return AlertSendResult::skipped('monitor_missing', 'The monitor no longer exists.');
            }
            if (! $monitor->alerts) {
                return AlertSendResult::skipped('alerts_disabled', 'Alerts are off for this monitor.');
            }
            if ($monitor->muted()) {
                return AlertSendResult::skipped('muted', 'Alerts for this monitor are muted.');
            }
        }

        if (! AlertKinds::allows($workspace, $event)) {
            return AlertSendResult::skipped('kind_muted', 'This kind of alert is turned off.');
        }

        return match ($delivery->channel) {
            'mail' => $this->sendMail($workspace, $delivery, $payload),
            'webhook' => $this->sendWebhook($workspace, $delivery, $payload),
            default => $this->sendChat($workspace, $delivery, $payload),
        };
    }

    /** @param  array<string, mixed>  $payload */
    private function sendMail(Workspace $workspace, AlertDelivery $delivery, array $payload): AlertSendResult
    {
        if (($workspace->alert_email ?? true) === false) {
            return AlertSendResult::skipped('mail_disabled', 'Email alerts are turned off.');
        }
        if (! MailHealth::delivers()) {
            return AlertSendResult::skipped('mail_not_delivering', 'Email delivery isn’t set up; this route only logs or discards messages.');
        }

        $bad = (bool) ($payload['bad'] ?? true);
        $email = trim((string) $delivery->target);
        $recipient = $this->recipients($workspace, $bad)
            ->first(fn (User $user): bool => strcasecmp((string) $user->email, $email) === 0);
        if (! $recipient instanceof User) {
            return AlertSendResult::skipped('recipient_unavailable', 'That email is no longer receiving alerts.');
        }

        try {
            Notification::send($recipient, new MonitorAlert(
                (string) ($payload['subject'] ?? ''),
                $this->lines($payload),
                (string) ($payload['url'] ?? ''),
                $bad,
                (string) ($payload['actionLabel'] ?? 'Open the monitor'),
                $workspace->id,
            ));

            return AlertSendResult::accepted();
        } catch (Throwable) {
            return AlertSendResult::transient('mail_failed', 'The alert email couldn’t be sent.');
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function sendWebhook(Workspace $workspace, AlertDelivery $delivery, array $payload): AlertSendResult
    {
        $current = $workspace->alert_webhook_url;
        if (! is_string($current) || trim($current) === '') {
            return AlertSendResult::skipped('webhook_disabled', 'The workspace webhook is turned off.');
        }
        if (trim($current) !== (string) $delivery->target) {
            return AlertSendResult::skipped('webhook_changed', 'The workspace webhook has changed.');
        }

        $url = (string) $delivery->target;
        if (! str_starts_with(strtolower($url), 'https://')) {
            return AlertSendResult::permanent('webhook_invalid', 'The webhook needs an https:// address.');
        }

        try {
            $destination = $this->destinations->resolve(DestinationFeature::MonitorWebhook, $url);
        } catch (DestinationDenied) {
            return AlertSendResult::permanent('webhook_denied', 'That address can’t be reached from the panel.');
        }

        $lines = $this->lines($payload);
        $subject = (string) ($payload['subject'] ?? '');
        $text = $subject.': '.implode(' ', $lines).' '.$url;
        $body = [
            'event' => $delivery->event,
            'text' => $text,
            'content' => $text,
            'url' => $url,
            ...$this->extra($payload),
        ];

        try {
            $response = Http::timeout(8)
                ->withOptions(['allow_redirects' => false, ...$destination->curlOptions()])
                ->withHeaders(['User-Agent' => MonitorProbe::USER_AGENT])
                ->post($url, $body);
        } catch (Throwable) {
            return AlertSendResult::transient('webhook_failed', 'Couldn’t reach the webhook.');
        }

        if ($response->successful()) {
            return AlertSendResult::accepted();
        }

        $status = $response->status();
        if ($status === 408 || $status === 429 || $status >= 500) {
            return AlertSendResult::transient('webhook_transient', "The webhook answered {$status}.");
        }

        return AlertSendResult::permanent('webhook_rejected', "The webhook answered {$status}.");
    }

    /** @param  array<string, mixed>  $payload */
    private function sendChat(Workspace $workspace, AlertDelivery $delivery, array $payload): AlertSendResult
    {
        $extra = $this->extra($payload);
        $chat = is_string($payload['chat'] ?? null) && $payload['chat'] !== '' ? $payload['chat'] : null;
        if ($chat === null && in_array($delivery->channel, ['telegram', 'discord', 'slack', 'teams'], true)) {
            $chat = $delivery->channel;
        }
        $integration = is_int($payload['integrationId'] ?? null) ? $payload['integrationId'] : null;
        $customOnly = (bool) ($payload['customOnly'] ?? false);

        $alert = new ChatAlert(
            $workspace,
            $delivery->event,
            (string) ($payload['subject'] ?? $delivery->event),
            $this->lines($payload),
            (string) ($payload['url'] ?? ''),
            (bool) ($payload['bad'] ?? true),
            (string) ($payload['actionLabel'] ?? 'Open it'),
            $extra,
        );

        if ($chat !== null) {
            $target = $this->chatTarget($chat);
            if (! $target instanceof ThreadedChat) {
                return AlertSendResult::skipped('chat_unknown', 'That chat isn’t available.');
            }
            if (! $target->hasDestination($alert, (string) $delivery->target, $integration)) {
                return AlertSendResult::skipped('chat_disabled', 'That chat is no longer set up for alerts.');
            }
        }

        $reported = false;
        $error = null;
        $report = function (?string $failure = null) use (&$reported, &$error): void {
            $reported = true;
            if (is_string($failure) && $failure !== '') {
                $error = $failure;
            }
        };

        $deliveryExtra = [...$extra, '_alert_delivery_report' => $report];
        if ($chat !== null) {
            $deliveryExtra['_alert_delivery_filter'] = [
                'chat' => $chat,
                'destination' => (string) $delivery->target,
                'integration' => $integration,
            ];
        } elseif ($customOnly) {
            $deliveryExtra['_alert_delivery_filter'] = [
                'chat' => '__custom__',
                'destination' => null,
                'integration' => null,
            ];
        }

        app(ChatTargets::class)->deliver(new ChatAlert(
            $workspace,
            $delivery->event,
            (string) ($payload['subject'] ?? $delivery->event),
            $this->lines($payload),
            (string) ($payload['url'] ?? ''),
            (bool) ($payload['bad'] ?? true),
            (string) ($payload['actionLabel'] ?? 'Open it'),
            $deliveryExtra,
        ));

        if (is_string($error)) {
            return $this->chatFailure($error);
        }
        if (! $reported && $chat !== null) {
            return AlertSendResult::transient('chat_failed', 'The chat alert couldn’t be sent.');
        }

        return AlertSendResult::accepted();
    }

    private function chatFailure(string $error): AlertSendResult
    {
        $error = mb_strtolower($error);
        $permanent = false;
        foreach ([
            'token', 'find that chat', 'can’t post', 'can\'t post', 'link on a button',
            'can’t be edited', 'can\'t be edited', 'gone', 'not allowed', 'no access',
            'permission', 'doesn’t work', 'unauthorized', 'forbidden', 'isn’t allowed',
        ] as $hint) {
            if (str_contains($error, $hint)) {
                $permanent = true;
                break;
            }
        }

        return $permanent
            ? AlertSendResult::permanent('chat_rejected', 'The chat didn’t accept the alert.')
            : AlertSendResult::transient('chat_failed', 'The chat alert couldn’t be sent.');
    }

    private function chatTarget(string $chat): ?ThreadedChat
    {
        foreach ($this->registeredChatTargets() as $target) {
            $instance = is_string($target) ? app($target) : $target;
            if ($instance instanceof ThreadedChat && $instance->chat() === $chat) {
                return $instance;
            }
        }

        return null;
    }

    /**
     * @return list<array{chat: string|null, destination: string, integration: int|null, customOnly: bool}>
     */
    private function chatEndpoints(ChatAlert $alert): array
    {
        $endpoints = [];
        $custom = false;

        foreach ($this->registeredChatTargets() as $key => $target) {
            $instance = is_string($target) ? app($target) : $target;
            if ($instance instanceof ThreadedChat) {
                foreach ($instance->destinationsFor($alert) as $to) {
                    $destination = $to['destination'];
                    if ($destination === '') {
                        continue;
                    }
                    $integration = $to['integration'] ?? null;
                    $endpoints[] = [
                        'chat' => $instance->chat(),
                        'destination' => $destination,
                        'integration' => is_int($integration) ? $integration : null,
                        'customOnly' => false,
                    ];
                }
            } elseif ($instance instanceof ChatTarget) {
                $custom = true;
            }
        }

        if ($custom) {
            $endpoints[] = ['chat' => null, 'destination' => 'workspace', 'integration' => null, 'customOnly' => true];
        }

        return array_values(array_unique($endpoints, SORT_REGULAR));
    }

    /** @return array<string, class-string<ChatTarget>|ChatTarget> */
    private function registeredChatTargets(): array
    {
        try {
            $property = (new ReflectionObject($this->chats))->getProperty('targets');
            $targets = $property->getValue($this->chats);

            return is_array($targets) ? $targets : [];
        } catch (Throwable) {
            return [];
        }
    }

    /** @return Collection<int, User> */
    private function recipients(Workspace $workspace, bool $bad = true): Collection
    {
        return $workspace->members()
            ->withPivot(['role', 'alert_emails'])
            ->wherePivotIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])
            ->get()
            ->filter(fn (User $user): bool => match ($user->pivot->alert_emails ?? 'all') {
                'none' => false,
                'problems' => $bad,
                default => true,
            })
            ->unique('id')
            ->values();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function lines(array $payload): array
    {
        $lines = $payload['lines'] ?? [];
        if (! is_array($lines)) {
            return [];
        }

        return array_values(array_map(fn (mixed $line): string => (string) $line, array_filter($lines, fn (mixed $line): bool => is_scalar($line))));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function extra(array $payload): array
    {
        $extra = $payload['extra'] ?? [];

        return is_array($extra) ? $extra : [];
    }

    private function anchor(Monitor $monitor, string $event): string
    {
        return match ($event) {
            'certificate.expiring' => 'expiry:'.($monitor->ssl_expires_at?->toIso8601String() ?? 'none'),
            'monitor.down' => 'incident:'.($monitor->openIncident()->value('id') ?? 'none'),
            'monitor.up' => 'incident:'.($monitor->incidents()->whereNotNull('resolved_at')->latest('id')->value('id') ?? 'none'),
            default => 'event',
        };
    }

    private function dedupeKey(int $workspaceId, ?int $monitorId, string $anchor, string $event, string $channel, string $target, string $variant): string
    {
        return hash('sha256', implode("\0", [
            'alert-delivery-v1',
            (string) $workspaceId,
            (string) ($monitorId ?? 0),
            $anchor,
            $event,
            $channel,
            $variant,
            $target,
        ]));
    }

    /** @param  array<string, mixed>  $attributes */
    private function firstOrCreateDelivery(string $key, array $attributes): AlertDelivery
    {
        try {
            return AlertDelivery::query()->firstOrCreate(['dedupe_key' => $key], $attributes);
        } catch (QueryException) {
            return AlertDelivery::query()->where('dedupe_key', $key)->firstOrFail();
        }
    }

    private function reason(?string $reason): ?string
    {
        return is_string($reason) ? Str::limit($reason, 200, '') : null;
    }
}
