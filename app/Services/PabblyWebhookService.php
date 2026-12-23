<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\GlobalSuppression;
use App\Models\RecipientClick;
use App\Models\RecipientLog;
use App\Models\RecipientOpen;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PabblyWebhookService
{
    public function __construct(
        protected SalesforceService $sfService,
        protected EmailSuppressionService $suppressionService,
        protected ?ReportingResetService $resetService = null
    ) {}

    protected function reportingResetService(): ReportingResetService
    {
        return $this->resetService ?: ($this->resetService = app(ReportingResetService::class));
    }

    /**
     * Process incoming Pabbly Webhook Payload.
     */
    public function processPayload(array $payload): array
    {
        // Normalize Event Type
        $eventType = strtolower(trim(
            $payload['event_type']
            ?? $payload['event']
            ?? $payload['type']
            ?? $payload['action']
            ?? 'unknown'
        ));

        // Normalize Recipient Email
        $rawEmail = $payload['data']['subscriber']['email']
            ?? $payload['data']['email']
            ?? $payload['email']
            ?? $payload['recipient_email']
            ?? null;

        $email = $rawEmail ? strtolower(trim((string) $rawEmail)) : null;
        $campaignId = $payload['data']['campaign_id'] ?? $payload['campaign_id'] ?? null;
        $messageId = $payload['data']['message_id'] ?? $payload['message_id'] ?? null;
        $externalEventId = $payload['event_id'] ?? $payload['id'] ?? ($payload['data']['event_id'] ?? null);

        if (!empty($externalEventId) && $eventType !== 'unknown') {
            $dedupKey = 'pabbly:webhook:event:' . sha1($eventType . '|' . (string) $externalEventId);
            if (!Cache::add($dedupKey, true, now()->addDays(7))) {
                Log::info("[PABBLY WEBHOOK] Duplicate event '{$eventType}' ignored (event_id: {$externalEventId}).");
                return [
                    'success' => true,
                    'duplicate' => true,
                    'event' => $eventType,
                    'email' => $email,
                    'message' => 'Duplicate webhook event ignored.',
                ];
            }
        }

        return match ($eventType) {
            'email_unsubscribed', 'unsubscribed', 'unsubscribe', 'subscriber_unsubscribed' =>
                $this->handleUnsubscribe($email, $campaignId, $messageId, $payload),

            'spam_complaint', 'complaint', 'abuse' =>
                $this->handleComplaint($email, $campaignId, $messageId, $payload),

            'email_delivered', 'delivered', 'delivery' =>
                $this->handleDelivered($email, $campaignId, $messageId, $payload),

            'email_opened', 'opened', 'open' =>
                $this->handleOpened($email, $campaignId, $messageId, $payload),

            'link_clicked', 'email_clicked', 'clicked', 'click' =>
                $this->handleClicked($email, $campaignId, $messageId, $payload),

            'email_bounced', 'bounced', 'bounce',
            'hard_bounce', 'hard_bounced', 'email_hard_bounced', 'email_hard_bounce', 'bounce_hard',
            'soft_bounce', 'soft_bounced', 'email_soft_bounced', 'email_soft_bounce', 'bounce_soft' =>
                $this->handleBounce($email, $campaignId, $messageId, $payload, $eventType),

            default => [
                'success' => true,
                'message' => "Event '{$eventType}' ignored or unhandled.",
                'event_type' => $eventType,
            ]
        };
    }

    /**
     * Resolve whether a webhook targets an active post-reset RecipientLog or represents a delayed historical event.
     *
     * @return array{log: ?RecipientLog, is_historical: bool}
     */
    protected function resolveTargetLog(?string $email, ?string $campaignId, ?string $messageId, array $payload): array
    {
        $resetService = $this->reportingResetService();
        $eventTime = $payload['timestamp']
            ?? $payload['occurred_at']
            ?? $payload['event_time']
            ?? $payload['created_at']
            ?? ($payload['data']['timestamp'] ?? $payload['data']['occurred_at'] ?? $payload['data']['created_at'] ?? null);

        if ($resetService->isHistoricalTimestamp($eventTime)) {
            return ['log' => null, 'is_historical' => true];
        }

        if (!empty($messageId)) {
            $log = RecipientLog::where('provider_message_id', $messageId)->first();
            if (!$log) {
                return ['log' => null, 'is_historical' => $resetService->getResetTimestampUtc() !== null];
            }
            if ($resetService->isHistoricalTimestamp($log->created_at)) {
                return ['log' => null, 'is_historical' => true];
            }
            return ['log' => $log, 'is_historical' => false];
        }

        if (!empty($campaignId)) {
            $query = RecipientLog::where('campaign_id', $campaignId);
            if (!empty($email)) {
                $query->where('email', $email);
            }
            $log = $query->first();
            if (!$log) {
                $campaignExists = Campaign::where('id', $campaignId)->exists();
                return ['log' => null, 'is_historical' => !$campaignExists];
            }
            if ($resetService->isHistoricalTimestamp($log->created_at)) {
                return ['log' => null, 'is_historical' => true];
            }
            return ['log' => $log, 'is_historical' => false];
        }

        if (!empty($email)) {
            $log = RecipientLog::where('email', $email)->latest()->first();
            if ($log && $resetService->isHistoricalTimestamp($log->created_at)) {
                return ['log' => null, 'is_historical' => true];
            }
            return ['log' => $log, 'is_historical' => false];
        }

        return ['log' => null, 'is_historical' => false];
    }

    /**
     * Extract country, region, and city from webhook payload with local CRM location fallback.
     */
    protected function resolvePayloadGeolocation(RecipientLog $log, array $payload): array
    {
        $country = $payload['data']['country'] ?? ($payload['data']['subscriber']['country'] ?? ($payload['country'] ?? null));
        $region = $payload['data']['region'] ?? ($payload['data']['state'] ?? ($payload['data']['subscriber']['state'] ?? ($payload['region'] ?? ($payload['state'] ?? null))));
        $city = $payload['data']['city'] ?? ($payload['data']['subscriber']['city'] ?? ($payload['city'] ?? null));

        if (!$country) {
            $webhookIp = $payload['data']['ip'] ?? ($payload['ip'] ?? null);
            $ipGeo = $this->sfService->geolocateIpAddress($webhookIp);
            if (!empty($ipGeo['country'])) {
                $country = $ipGeo['country'];
                $region = $region ?: ($ipGeo['region'] ?? null);
                $city = $city ?: ($ipGeo['city'] ?? null);
            }
        }

        if (!$country || !$city) {
            $resolved = $this->resolveRecipientLocation($log);
            $country = $country ?: ($resolved['country'] ?? null);
            $region = $region ?: ($resolved['region'] ?? null);
            $city = $city ?: ($resolved['city'] ?? null);
        }

        return ['country' => $country, 'region' => $region, 'city' => $city];
    }

    /**
     * Idempotent Unsubscribe Handler.
     */
    protected function handleUnsubscribe(?string $email, ?string $campaignId, ?string $messageId, array $payload): array
    {
        if (empty($email)) {
            Log::warning('[PABBLY WEBHOOK] Unsubscribe received without email address.');
            return [
                'success' => false,
                'error' => 'Email address missing from payload.',
            ];
        }

        $externalEventId = $payload['event_id'] ?? $payload['id'] ?? null;
        $resolved = $this->resolveTargetLog($email, $campaignId, $messageId, $payload);

        DB::transaction(function () use ($email, $campaignId, $messageId, $externalEventId, $payload, $resolved) {
            // 1. Always enforce global suppression even if the webhook came from a deleted historical campaign.
            $suppressionCampaignId = $resolved['log']?->campaign_id ?: (!$resolved['is_historical'] ? $campaignId : null);

            $this->suppressionService->suppress(
                email: $email,
                reason: 'Unsubscribed via Pabbly Webhook',
                source: 'pabbly_webhook',
                campaignId: $suppressionCampaignId,
                messageId: $messageId,
                externalEventId: $externalEventId,
                metadata: $payload
            );

            // 2. Only update matching active post-reset RecipientLog (never fall back onto newer unrelated campaigns).
            $log = $resolved['log'];
            if ($log) {
                $log->update(['delivery_status' => 'unsubscribed']);

                if ($log->salesforce_record_id && $log->salesforce_record_id !== 'N/A' && !str_starts_with($log->salesforce_record_id, 'RAW_')) {
                    $this->sfService->updateSalesforceRecord(
                        $log->salesforce_record_id,
                        ['opted_out' => true]
                    );
                }
            } elseif ($resolved['is_historical']) {
                $crmRecord = $this->sfService->getSalesforceRecordByEmail($email);
                if ($crmRecord && !empty($crmRecord['id'])) {
                    $this->sfService->updateSalesforceRecord((string) $crmRecord['id'], ['opted_out' => true]);
                }
            }
        });

        Log::info("[PABBLY WEBHOOK] Unsubscribed: {$email}", [
            'campaign_id' => $campaignId,
            'message_id' => $messageId,
            'historical' => $resolved['is_historical'],
        ]);

        return [
            'success' => true,
            'event' => 'unsubscribed',
            'email' => strtolower(trim($email)),
            'historical_suppression_only' => $resolved['is_historical'] && !$resolved['log'],
            'message' => "Recipient {$email} permanently added to suppression list.",
        ];
    }

    /**
     * Complaint / Spam Abuse Handler.
     */
    protected function handleComplaint(?string $email, ?string $campaignId, ?string $messageId, array $payload): array
    {
        if (empty($email)) {
            Log::warning('[PABBLY WEBHOOK] Complaint received without email address.');
            return ['success' => false, 'error' => 'Email address missing from payload.'];
        }

        $externalEventId = $payload['event_id'] ?? $payload['id'] ?? null;
        $resolved = $this->resolveTargetLog($email, $campaignId, $messageId, $payload);

        DB::transaction(function () use ($email, $campaignId, $messageId, $externalEventId, $payload, $resolved) {
            $suppressionCampaignId = $resolved['log']?->campaign_id ?: (!$resolved['is_historical'] ? $campaignId : null);

            $this->suppressionService->suppress(
                email: $email,
                reason: 'Spam Complaint via Pabbly Webhook',
                source: 'pabbly_webhook',
                campaignId: $suppressionCampaignId,
                messageId: $messageId,
                externalEventId: $externalEventId,
                metadata: $payload
            );

            if ($resolved['log']) {
                $resolved['log']->update([
                    'delivery_status' => 'spam_complaint',
                    'decision' => 'blocked',
                    'decision_reason' => 'COMPLIANCE_RULE',
                ]);
            }
        });

        Log::warning("[PABBLY WEBHOOK] Spam Complaint: {$email}", [
            'campaign_id' => $campaignId,
            'message_id' => $messageId,
            'historical' => $resolved['is_historical'],
        ]);

        return [
            'success' => true,
            'event' => 'complaint',
            'email' => strtolower(trim($email)),
            'historical_suppression_only' => $resolved['is_historical'] && !$resolved['log'],
            'message' => "Recipient {$email} suppressed due to spam complaint.",
        ];
    }

    /**
     * Delivery Handler.
     */
    protected function handleDelivered(?string $email, ?string $campaignId, ?string $messageId, array $payload): array
    {
        $resolved = $this->resolveTargetLog($email, $campaignId, $messageId, $payload);
        $log = $resolved['log'];

        if (!$log) {
            return [
                'success' => true,
                'event' => 'delivered',
                'email' => $email,
                'ignored_historical' => $resolved['is_historical'],
            ];
        }

        $geo = $this->resolvePayloadGeolocation($log, $payload);
        $updates = [];

        if (in_array($log->delivery_status, ['sent', 'queued'])) {
            $updates['delivery_status'] = 'delivered';
        }
        if ($geo['country'] && empty($log->country)) {
            $updates['country'] = $geo['country'];
        }
        if ($geo['region'] && empty($log->region)) {
            $updates['region'] = $geo['region'];
        }
        if ($geo['city'] && empty($log->city)) {
            $updates['city'] = $geo['city'];
        }

        if (!empty($updates)) {
            $log->update($updates);
        }

        Log::info("[PABBLY WEBHOOK] Delivered: {$email}");

        return ['success' => true, 'event' => 'delivered', 'email' => $email];
    }

    /**
     * Open Handler.
     */
    protected function handleOpened(?string $email, ?string $campaignId, ?string $messageId, array $payload): array
    {
        $resolved = $this->resolveTargetLog($email, $campaignId, $messageId, $payload);
        $log = $resolved['log'];

        if (!$log) {
            return [
                'success' => true,
                'event' => 'opened',
                'email' => $email,
                'ignored_historical' => $resolved['is_historical'],
            ];
        }

        $geo = $this->resolvePayloadGeolocation($log, $payload);

        $logUpdates = [];
        if (in_array($log->delivery_status, ['sent', 'delivered'])) {
            $logUpdates['delivery_status'] = 'opened';
        }
        if ($geo['country'] && empty($log->country)) {
            $logUpdates['country'] = $geo['country'];
        }
        if ($geo['region'] && empty($log->region)) {
            $logUpdates['region'] = $geo['region'];
        }
        if ($geo['city'] && empty($log->city)) {
            $logUpdates['city'] = $geo['city'];
        }

        if (!empty($logUpdates)) {
            $log->update($logUpdates);
        }

        // Prevent duplicate retry bursts from inserting multiple identical open rows.
        $openFingerprint = 'pabbly:webhook:open:' . $log->id . ':' . floor(time() / 60);
        if (Cache::add($openFingerprint, true, 120) || !RecipientOpen::where('recipient_log_id', $log->id)->exists()) {
            RecipientOpen::create([
                'recipient_log_id' => $log->id,
                'opened_at' => Carbon::now(),
                'ip_address' => request()->ip() ?? ($payload['data']['ip'] ?? ($payload['ip'] ?? 'Pabbly-Webhook')),
                'user_agent' => $payload['data']['user_agent'] ?? ($payload['user_agent'] ?? 'Pabbly Webhook'),
                'country' => $geo['country'],
                'region' => $geo['region'],
                'city' => $geo['city'],
            ]);
        }

        Log::info("[PABBLY WEBHOOK] Opened: {$email}");

        return ['success' => true, 'event' => 'opened', 'email' => $email];
    }

    /**
     * Link Click Handler.
     */
    protected function handleClicked(?string $email, ?string $campaignId, ?string $messageId, array $payload): array
    {
        $resolved = $this->resolveTargetLog($email, $campaignId, $messageId, $payload);
        $log = $resolved['log'];

        if (!$log) {
            return [
                'success' => true,
                'event' => 'clicked',
                'email' => $email,
                'ignored_historical' => $resolved['is_historical'],
            ];
        }

        $geo = $this->resolvePayloadGeolocation($log, $payload);
        $url = trim((string) ($payload['data']['url'] ?? $payload['data']['link'] ?? $payload['url'] ?? $payload['link'] ?? ''));

        $logUpdates = [];
        if (in_array($log->delivery_status, ['sent', 'delivered'])) {
            $logUpdates['delivery_status'] = 'opened';
        }
        if ($geo['country'] && empty($log->country)) {
            $logUpdates['country'] = $geo['country'];
        }
        if ($geo['region'] && empty($log->region)) {
            $logUpdates['region'] = $geo['region'];
        }
        if ($geo['city'] && empty($log->city)) {
            $logUpdates['city'] = $geo['city'];
        }
        if (!empty($logUpdates)) {
            $log->update($logUpdates);
        }

        if ($url !== '') {
            $clickFingerprint = 'pabbly:webhook:click:' . $log->id . ':' . sha1($url) . ':' . floor(time() / 60);
            if (Cache::add($clickFingerprint, true, 120) || !RecipientClick::where('recipient_log_id', $log->id)->where('url', $url)->exists()) {
                RecipientClick::create([
                    'recipient_log_id' => $log->id,
                    'clicked_at' => Carbon::now(),
                    'url' => $url,
                    'ip_address' => request()->ip() ?? ($payload['data']['ip'] ?? ($payload['ip'] ?? 'Pabbly-Webhook')),
                    'user_agent' => $payload['data']['user_agent'] ?? ($payload['user_agent'] ?? 'Pabbly Webhook'),
                ]);
            }
        }

        Log::info("[PABBLY WEBHOOK] Clicked: {$email}");

        return ['success' => true, 'event' => 'clicked', 'email' => $email];
    }

    /**
     * Resolve recipient location from Salesforce contact, lead, or mock record.
     */
    protected function resolveRecipientLocation(RecipientLog $log): array
    {
        // 1. If log already has location
        if (!empty($log->country)) {
            return [
                'country' => $log->country,
                'region' => $log->region,
                'city' => $log->city,
            ];
        }

        // 2. Lookup Contact
        if ($log->salesforce_record_id && $log->salesforce_object === 'Contact' && Schema::hasTable('salesforce_contacts')) {
            $contact = DB::table('salesforce_contacts')
                ->where('salesforce_id', $log->salesforce_record_id)
                ->first();
            if ($contact && (!empty($contact->mailing_country) || !empty($contact->mailing_city))) {
                return [
                    'country' => $contact->mailing_country ?: '',
                    'region' => $contact->mailing_state ?: '',
                    'city' => $contact->mailing_city ?: '',
                ];
            }
        }

        // 3. Lookup Lead
        if ($log->salesforce_record_id && $log->salesforce_object === 'Lead' && Schema::hasTable('salesforce_leads')) {
            $lead = DB::table('salesforce_leads')
                ->where('salesforce_id', $log->salesforce_record_id)
                ->first();
            if ($lead && (!empty($lead->country) || !empty($lead->city))) {
                return [
                    'country' => $lead->country ?: '',
                    'region' => $lead->state ?: '',
                    'city' => $lead->city ?: '',
                ];
            }
        }

        // 4. Lookup by email across contacts / leads / mock
        if (!empty($log->email)) {
            if (Schema::hasTable('salesforce_contacts')) {
                $contactByEmail = DB::table('salesforce_contacts')
                    ->where('email', $log->email)
                    ->first();
                if ($contactByEmail && (!empty($contactByEmail->mailing_country) || !empty($contactByEmail->mailing_city))) {
                    return [
                        'country' => $contactByEmail->mailing_country ?: '',
                        'region' => $contactByEmail->mailing_state ?: '',
                        'city' => $contactByEmail->mailing_city ?: '',
                    ];
                }
            }

            if (Schema::hasTable('salesforce_leads')) {
                $leadByEmail = DB::table('salesforce_leads')
                    ->where('email', $log->email)
                    ->first();
                if ($leadByEmail && (!empty($leadByEmail->country) || !empty($leadByEmail->city))) {
                    return [
                        'country' => $leadByEmail->country ?: '',
                        'region' => $leadByEmail->state ?: '',
                        'city' => $leadByEmail->city ?: '',
                    ];
                }
            }

            if (Schema::hasTable('salesforce_mock_records')) {
                $mockByEmail = DB::table('salesforce_mock_records')
                    ->where('email', $log->email)
                    ->first();
                if ($mockByEmail && !empty($mockByEmail->country)) {
                    return [
                        'country' => $mockByEmail->country ?: '',
                        'region' => $mockByEmail->region ?: '',
                        'city' => '',
                    ];
                }
            }
        }

        // 5. Lookup mock by record ID
        if ($log->salesforce_record_id && Schema::hasTable('salesforce_mock_records')) {
            $mock = DB::table('salesforce_mock_records')
                ->where('id', $log->salesforce_record_id)
                ->first();
            if ($mock && !empty($mock->country)) {
                return [
                    'country' => $mock->country ?: '',
                    'region' => $mock->region ?: '',
                    'city' => '',
                ];
            }
        }

        return ['country' => null, 'region' => null, 'city' => null];
    }

    /**
     * Bounce Handler (supports hard_bounce, soft_bounce, and generic bounce payloads).
     */
    protected function handleBounce(?string $email, ?string $campaignId, ?string $messageId, array $payload, string $eventType = 'bounce'): array
    {
        $resolved = $this->resolveTargetLog($email, $campaignId, $messageId, $payload);
        $log = $resolved['log'];

        $reason = (string) (
            $payload['data']['reason']
            ?? $payload['reason']
            ?? $payload['data']['bounce_reason']
            ?? $payload['bounce_reason']
            ?? (is_array($payload['data']['bounceReasonStats'] ?? null) ? ($payload['data']['bounceReasonStats'][0]['reason'] ?? null) : null)
            ?? $payload['data']['description']
            ?? 'Bounced via Pabbly'
        );

        $bounceType = $this->resolveWebhookBounceType($eventType, $payload, $reason);
        $externalEventId = $payload['event_id'] ?? $payload['id'] ?? null;
        $hasBounceType = Schema::hasColumn('recipient_logs', 'bounce_type');
        $hasBouncedAt = Schema::hasColumn('recipient_logs', 'bounced_at');

        $eventTime = $payload['timestamp']
            ?? $payload['occurred_at']
            ?? $payload['event_time']
            ?? ($payload['data']['timestamp'] ?? $payload['data']['occurred_at'] ?? null);
        $bouncedAt = Carbon::now('UTC');
        if (!empty($eventTime)) {
            try {
                $bouncedAt = Carbon::parse((string) $eventTime)->setTimezone('UTC');
            } catch (\Throwable) {
                $bouncedAt = Carbon::now('UTC');
            }
        }

        if ($log && !in_array($log->delivery_status, ['unsubscribed', 'spam_complaint'], true)) {
            $updates = [];

            if ($log->delivery_status !== 'bounce') {
                $updates['delivery_status'] = 'bounce';
                $updates['error_message'] = $reason;
                if ($hasBounceType) {
                    $updates['bounce_type'] = $bounceType;
                }
                if ($hasBouncedAt) {
                    $updates['bounced_at'] = $bouncedAt;
                }
            } else {
                // Allow backfilling bounce_type or upgrading soft_bounce -> hard_bounce.
                if ($hasBounceType && ($log->bounce_type === null || ($log->bounce_type === 'soft_bounce' && $bounceType === 'hard_bounce'))) {
                    $updates['bounce_type'] = $bounceType;
                }
                if ($hasBouncedAt && $log->bounced_at === null) {
                    $updates['bounced_at'] = $bouncedAt;
                }
                if ($reason !== 'Bounced via Pabbly' && (empty($log->error_message) || str_contains((string) $log->error_message, '(Pabbly API)'))) {
                    $updates['error_message'] = $reason;
                }
            }

            if (!empty($updates)) {
                $log->update($updates);
            }
        }

        // Enforce bounce suppression for hard bounces and delayed historical bounce events without recreating reporting rows.
        if (!empty($email) && ($resolved['is_historical'] || $bounceType !== 'soft_bounce')) {
            $suppressionCampaignId = $log?->campaign_id ?: (!$resolved['is_historical'] ? $campaignId : null);
            $suppressionReason = $bounceType === 'hard_bounce'
                ? 'Hard Bounce: ' . $reason
                : 'Bounced: ' . $reason;

            $this->suppressionService->suppress(
                email: $email,
                reason: $suppressionReason,
                source: 'pabbly_webhook',
                campaignId: $suppressionCampaignId,
                messageId: $messageId,
                externalEventId: $externalEventId,
                metadata: $payload
            );
        }

        Log::warning("[PABBLY WEBHOOK] Bounced ({$bounceType}): {$email}", [
            'campaign_id' => $campaignId,
            'message_id' => $messageId,
            'bounce_type' => $bounceType,
            'historical' => $resolved['is_historical'],
        ]);

        return [
            'success' => true,
            'event' => 'bounce',
            'bounce_type' => $bounceType,
            'email' => $email,
            'historical_suppression_only' => $resolved['is_historical'] && !$log,
        ];
    }

    /**
     * Resolve webhook bounce classification into 'hard_bounce' or 'soft_bounce'.
     */
    protected function resolveWebhookBounceType(string $eventType, array $payload, string $reason): string
    {
        $pabblyService = app(PabblyService::class);

        if (str_contains($eventType, 'soft')) {
            return 'soft_bounce';
        }
        if (str_contains($eventType, 'hard')) {
            return 'hard_bounce';
        }

        $totalStats = $payload['data']['totalStats'] ?? $payload['totalStats'] ?? null;
        if (is_array($totalStats)) {
            if ((int) ($totalStats['hardBounced'] ?? $totalStats['hard_bounced'] ?? 0) > 0) {
                return 'hard_bounce';
            }
            if ((int) ($totalStats['softBounced'] ?? $totalStats['soft_bounced'] ?? 0) > 0) {
                return 'soft_bounce';
            }
        }

        $rawType = $payload['data']['bounce_type']
            ?? $payload['data']['bounceType']
            ?? $payload['data']['subscriber']['bounceType']
            ?? $payload['data']['subscriber']['bounce_type']
            ?? $payload['bounce_type']
            ?? $payload['bounceType']
            ?? $payload['data']['bounce_category']
            ?? $payload['bounce_category']
            ?? $payload['data']['type']
            ?? null;

        return $pabblyService->normalizeBounceType(
            is_string($rawType) ? $rawType : null,
            $reason,
            'hard_bounce'
        ) ?? 'hard_bounce';
    }
}
