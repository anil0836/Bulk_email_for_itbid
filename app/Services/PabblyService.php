<?php

namespace App\Services;

use App\Exceptions\PabblyApiException;
use App\Exceptions\PabblyRateLimitException;
use App\Services\PabblyRateLimiterService;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class PabblyService
{
    protected string $apiKey;
    protected string $baseUrl;
    protected string $deliveryServerId;
    protected string $fromEmail;
    protected string $fromName;
    protected string $replyTo;
    protected PabblyRateLimiterService $rateLimiter;
    protected static array $generatedCampaignNames = [];

    public function __construct(?PabblyRateLimiterService $rateLimiter = null)
    {
        $this->rateLimiter = $rateLimiter ?: app(PabblyRateLimiterService::class);
        $this->apiKey = config('pabbly.api_key', '');
        $rawUrl = (string) config('pabbly.base_url', 'https://emails.pabbly.com/api/v2');
        $cleanUrl = trim(rtrim(trim($rawUrl), ';/ '));
        $cleanUrl = preg_replace('#/campaigns(/send-to-individual)?/?$#i', '', $cleanUrl);
        $this->baseUrl = !empty($cleanUrl) ? $cleanUrl : 'https://emails.pabbly.com/api/v2';
        $this->deliveryServerId = config('pabbly.delivery_server_id', 'send-with-us');
        $this->fromEmail = config('pabbly.from_email', 'contact@mailer-b2bexportsllc.com');
        $this->fromName = config('pabbly.from_name', 'anil patel');
        $this->replyTo = config('pabbly.reply_to', 'support@b2bexportsllc.com');
    }

    /**
     * Send an email to a single recipient through Pabbly Email Marketing API.
     */
    public function sendEmail(
        string $recipientEmail,
        string $recipientName,
        string $subject,
        string $htmlBody,
        ?string $fromEmail = null,
        ?string $fromName = null,
        ?string $deliveryServerId = null,
        ?string $replyTo = null,
        ?string $campaignName = null,
        ?string $existingPabblyCampaignId = null,
        bool $exactCampaignName = false
    ): array {
        return $this->sendBulk(
            [$recipientEmail],
            $subject,
            $htmlBody,
            $fromEmail,
            $fromName,
            $deliveryServerId,
            $replyTo,
            $campaignName,
            $existingPabblyCampaignId,
            $exactCampaignName
        );
    }

    /**
     * Build a guaranteed-unique Pabbly campaign name using a deterministic seed plus random entropy.
     * Prevents collisions across processes and whitespace-normalizing checks on Pabbly.
     */
    public function buildGuaranteedUniqueCampaignName(string $subject, string|int|null $uniqueSeed = null): string
    {
        $clean = preg_replace('/\s+/u', ' ', trim($subject)) ?: 'Campaign';
        $base = Str::limit($clean, 65, '');

        for ($i = 0; $i < 20; $i++) {
            $entropy = bin2hex(random_bytes(3));
            $tag = ($uniqueSeed !== null && $uniqueSeed !== '')
                ? "{$uniqueSeed}-{$entropy}"
                : $entropy;
            $candidate = "{$base} [{$tag}]";

            if (!isset(self::$generatedCampaignNames[$candidate])) {
                self::$generatedCampaignNames[$candidate] = true;
                return $candidate;
            }
        }

        $fallback = "{$base} [" . Str::uuid()->toString() . ']';
        self::$generatedCampaignNames[$fallback] = true;

        return $fallback;
    }

    /**
     * Generate a campaign name by inserting randomized spacing between words and letters
     * of the subject to ensure uniqueness within Pabbly while maintaining a natural appearance.
     *
     * Example:
     * 1) "this is product of sale"
     * 2) "this  is product   of sale "
     */
    public function generateUniqueCampaignName(string $subject, ?string $customCampaignName = null, int $attempt = 1): string
    {
        $base = !empty($customCampaignName) ? trim($customCampaignName) : trim($subject);
        if (empty($base)) {
            $base = 'Campaign';
        }

        // Limit the base text to 60 characters so spacing does not exceed Pabbly limits
        $clean = preg_replace('/\s+/u', ' ', $base);
        $clean = Str::limit($clean, 60, '');
        $words = explode(' ', $clean);

        for ($try = 0; $try < 100; $try++) {
            if (count($words) > 1) {
                $parts = [];
                $maxSpaces = min(4 + $attempt, 7);
                foreach ($words as $idx => $word) {
                    // On retries or for long words, optionally insert space inside letters
                    if ($attempt > 1 && mb_strlen($word) > 4 && rand(0, 1) === 1) {
                        $pos = rand(1, mb_strlen($word) - 1);
                        $word = mb_substr($word, 0, $pos) . str_repeat(' ', rand(1, 2)) . mb_substr($word, $pos);
                    }
                    $parts[] = $word;
                    if ($idx < count($words) - 1) {
                        $parts[] = str_repeat(' ', rand(1, $maxSpaces));
                    }
                }
                $candidate = implode('', $parts);
                if ($candidate === $clean) {
                    $gapIdx = 1 + (2 * random_int(0, count($words) - 2));
                    $parts[$gapIdx] = str_repeat(' ', random_int(2, max(2, $maxSpaces)));
                    $candidate = implode('', $parts);
                }
            } else {
                // Single word: inject spaces between letters
                $letters = preg_split('//u', $clean, -1, PREG_SPLIT_NO_EMPTY);
                $parts = [];
                foreach ($letters as $idx => $char) {
                    $parts[] = $char;
                    if ($idx < count($letters) - 1) {
                        $spaces = rand(0, 10) > 4 ? rand(1, 2 + $attempt) : (rand(0, 1) ? 1 : 0);
                        if ($spaces > 0) {
                            $parts[] = str_repeat(' ', $spaces);
                        }
                    }
                }
                $candidate = implode('', $parts);
                if ($candidate === $clean) {
                    $pos = rand(1, max(1, count($letters) - 1));
                    $candidate = mb_substr($clean, 0, $pos) . str_repeat(' ', rand(1, 3)) . mb_substr($clean, $pos);
                }
            }

            if (!isset(self::$generatedCampaignNames[$candidate])) {
                self::$generatedCampaignNames[$candidate] = true;
                return $candidate;
            }
        }

        $fallback = $clean . str_repeat(' ', rand(1, 4 + $attempt));
        self::$generatedCampaignNames[$fallback] = true;
        return $fallback;
    }

    /**
     * Create a campaign in Pabbly and dispatch to one or more recipient emails.
     */
    public function sendBulk(
        array $recipientEmails,
        string $subject,
        string $htmlBody,
        ?string $fromEmail = null,
        ?string $fromName = null,
        ?string $deliveryServerId = null,
        ?string $replyTo = null,
        ?string $campaignName = null,
        ?string $existingPabblyCampaignId = null,
        bool $exactCampaignName = false
    ): array {
        if (empty($this->apiKey)) {
            throw new RuntimeException('PABBLY_API_KEY is not configured in .env');
        }

        $senderEmail = $fromEmail ?: $this->fromEmail;
        $senderName = $fromName ?: $this->fromName;
        $serverId = $deliveryServerId ?: $this->deliveryServerId;
        $replyToEmail = $replyTo ?: $this->replyTo;

        $pabblyCampaignId = $existingPabblyCampaignId;
        $usedCampaignName = $campaignName;

        // 1. Create Campaign in Pabbly with uniqueness protection & retry on name collision (skip if already created)
        if (empty($pabblyCampaignId)) {
            $maxAttempts = 6;

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                if ($exactCampaignName && !empty($campaignName) && $attempt === 1) {
                    $generatedCampaignName = trim($campaignName);
                    self::$generatedCampaignNames[$generatedCampaignName] = true;
                } elseif ($exactCampaignName || $attempt >= 3) {
                    // Guaranteed unique fallback avoids repeated whitespace-only collisions on Pabbly
                    $generatedCampaignName = $this->buildGuaranteedUniqueCampaignName($subject, 'r' . $attempt);
                } else {
                    $generatedCampaignName = $this->generateUniqueCampaignName($subject, $campaignName, $attempt);
                }

                $usedCampaignName = $generatedCampaignName;

                $campaignPayload = [
                    'campaignDetails' => [
                        'campaignName' => $generatedCampaignName,
                        'senderName' => $senderName,
                        'subject' => $subject,
                        'replyToEmail' => $replyToEmail,
                        'replyTo' => $replyToEmail,
                        'preheaderText' => substr(strip_tags($htmlBody), 0, 100),
                    ],
                    'builderType' => 'HTML',
                    'content' => $htmlBody,
                ];

                $createResponse = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])->timeout(60)->post("{$this->baseUrl}/campaigns", $campaignPayload);

                if ($createResponse->successful()) {
                    $createData = $createResponse->json();
                    $pabblyCampaignId = $createData['data']['_id'] ?? $createData['data']['id'] ?? null;
                    if ($pabblyCampaignId) {
                        break;
                    }
                }

                $status = $createResponse->status();
                $err = $createResponse->json('message') ?? $createResponse->json('error') ?? $createResponse->body();

                // Explicit rate limit detection on campaign creation
                if ($status === 429 || stripos((string)$err, 'Too many requests') !== false || stripos((string)$err, 'rate limit') !== false) {
                    $retryAfter = (int) $createResponse->header('Retry-After');
                    Log::warning("[PabblyService] Rate limited during campaign creation: {$err}");
                    throw new PabblyRateLimitException("Pabbly campaign creation failed: {$err}", 429, $retryAfter ?: null);
                }

                // Self-healing: if campaign name collides within business, regenerate and retry
                $errLower = strtolower((string) $err);
                $isDuplicateName = str_contains($errLower, 'campaign name must be unique')
                    || str_contains($errLower, 'unique campaign name')
                    || str_contains($errLower, 'already exists')
                    || (str_contains($errLower, 'campaign') && str_contains($errLower, 'unique'));

                if ($attempt < $maxAttempts && $isDuplicateName) {
                    Log::warning("[PabblyService] Duplicate campaign name collision on attempt {$attempt} ('{$generatedCampaignName}'): {$err}. Retrying with fresh unique name...");
                    usleep(100000); // 100ms jitter
                    continue;
                }

                Log::error("[PabblyService] Failed to create campaign: {$err}");
                if ($status >= 500) {
                    throw new PabblyApiException("Pabbly campaign creation server error: {$err}", $status, isRetryable: true);
                }
                throw new PabblyApiException("Pabbly campaign creation failed: {$err}", $status, isRetryable: false);
            }

            if (!$pabblyCampaignId) {
                throw new RuntimeException('Pabbly created campaign but returned no campaign ID.');
            }
        }

        // 2. Await dispatch slot (enforcing shared minimum interval across campaigns/workers)
        $slotAcquired = $this->rateLimiter->awaitDispatchSlot($this->apiKey);
        if (!$slotAcquired) {
            $rem = $this->rateLimiter->getCooldownRemainingSeconds($this->apiKey);
            throw new PabblyRateLimitException(
                "Pabbly dispatch deferred: Rate limit cooldown active or slot queue congested ({$rem}s remaining).",
                429,
                $rem ?: null,
                $pabblyCampaignId
            );
        }

        // 3. Dispatch to recipients via send-to-individual
        $sendPayload = [
            'campaignId' => $pabblyCampaignId,
            'emails' => array_values($recipientEmails),
            'senderEmail' => $senderEmail,
            'fromName' => $senderName,
            'replyToEmail' => $replyToEmail,
            'replyTo' => $replyToEmail,
            'subject' => $subject,
        ];

        if (!empty($serverId)) {
            $sendPayload['deliveryServerId'] = $serverId;
        }

        $sendResponse = Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->timeout(60)->post("{$this->baseUrl}/campaigns/send-to-individual", $sendPayload);

        // Record dispatch timestamp in rate limiter
        $this->rateLimiter->recordDispatch($this->apiKey);

        if (!$sendResponse->successful()) {
            $status = $sendResponse->status();
            $err = $sendResponse->json('message') ?? $sendResponse->json('error') ?? $sendResponse->body();
            Log::error("[PabblyService] Failed to send campaign {$pabblyCampaignId} (status {$status}): {$err}");

            if ($status === 429 || stripos((string)$err, 'Too many requests') !== false || stripos((string)$err, 'rate limit') !== false) {
                $retryAfter = (int) $sendResponse->header('Retry-After');
                throw new PabblyRateLimitException("Pabbly dispatch failed: {$err}", 429, $retryAfter ?: null, $pabblyCampaignId);
            }

            if ($status >= 500) {
                throw new PabblyApiException("Pabbly dispatch server error: {$err}", $status, isRetryable: true, pabblyCampaignId: $pabblyCampaignId);
            }

            throw new PabblyApiException("Pabbly dispatch failed: {$err}", $status, isRetryable: false, pabblyCampaignId: $pabblyCampaignId);
        }

        $sendData = $sendResponse->json();

        Log::info("[PabblyService] Dispatched campaign {$pabblyCampaignId} to " . count($recipientEmails) . " recipient(s).");

        return [
            'success' => true,
            'pabbly_campaign_id' => $pabblyCampaignId,
            'pabbly_campaign_name' => $usedCampaignName,
            'queued' => $sendData['data']['queued'] ?? count($recipientEmails),
            'response' => $sendData,
        ];
    }

    /**
     * Determine whether an identifier looks like a real Pabbly MongoDB campaign ID (24 hex chars).
     */
    public function isRealPabblyCampaignId(?string $id): bool
    {
        $clean = trim((string) $id);
        return $clean !== '' && (bool) preg_match('/^[a-f0-9]{24}$/i', $clean);
    }

    /**
     * Normalize a Pabbly bounce type string or reason into 'hard_bounce' or 'soft_bounce'.
     */
    public function normalizeBounceType(?string $rawType, ?string $reason = null, ?string $fallback = null): ?string
    {
        $type = strtolower(trim((string) $rawType));
        if ($type !== '') {
            if (str_contains($type, 'soft') || in_array($type, ['transient', 'temporary', 'temp', 'deferred'], true)) {
                return 'soft_bounce';
            }
            if (str_contains($type, 'hard') || in_array($type, ['permanent', 'perm'], true)) {
                return 'hard_bounce';
            }
        }

        $reasonLower = strtolower(trim((string) $reason));
        if ($reasonLower !== '') {
            $softIndicators = [
                'quota', 'mailbox full', 'over quota', 'soft', 'temporary', 'temp',
                'greylist', 'rate limit', 'throttl', 'ip-blacklist', 'blacklist',
                'try again', 'policy', 'deferred', '450', '451', '452', '421',
            ];
            foreach ($softIndicators as $indicator) {
                if (str_contains($reasonLower, $indicator)) {
                    return 'soft_bounce';
                }
            }

            $hardIndicators = [
                'bad-mailbox', 'bad mailbox', 'bad-domain', 'bad domain', 'invalid',
                'user unknown', 'unknown user', 'no such user', 'does not exist',
                'recipient rejected', 'address rejected', 'inactive', 'disabled',
                'hard', '550', '551', '552', '553', '554', '5.1.1', '5.1.2',
            ];
            foreach ($hardIndicators as $indicator) {
                if (str_contains($reasonLower, $indicator)) {
                    return 'hard_bounce';
                }
            }
        }

        return $fallback;
    }

    /**
     * Extract structured bounce metrics and reason details from a GET /campaigns/{id} API response.
     *
     * Note: Pabbly API v2 commonly returns totalStats.bounced = 0 even when
     * totalStats.hardBounced or totalStats.softBounced is >= 1.
     */
    public function extractCampaignBounceInfo(?array $campaignResponse): ?array
    {
        if (!is_array($campaignResponse)) {
            return null;
        }

        $data = $campaignResponse['data'] ?? $campaignResponse;
        if (!is_array($data)) {
            return null;
        }

        $stats = is_array($data['totalStats'] ?? null) ? $data['totalStats'] : [];
        $hardBounced = (int) ($stats['hardBounced'] ?? $stats['hard_bounced'] ?? 0);
        $softBounced = (int) ($stats['softBounced'] ?? $stats['soft_bounced'] ?? 0);
        $genericBounced = (int) ($stats['bounced'] ?? 0);
        $totalBounced = max($genericBounced, $hardBounced + $softBounced);

        $reasonParts = [];
        $reasonStats = $data['bounceReasonStats'] ?? [];
        if (is_array($reasonStats)) {
            foreach ($reasonStats as $entry) {
                if (is_array($entry) && !empty($entry['reason'])) {
                    $reasonParts[] = trim((string) $entry['reason']);
                } elseif (is_string($entry) && trim($entry) !== '') {
                    $reasonParts[] = trim($entry);
                }
            }
        }
        $reason = !empty($reasonParts) ? implode(', ', array_unique($reasonParts)) : null;

        $bounceType = null;
        if ($hardBounced > 0) {
            $bounceType = 'hard_bounce';
        } elseif ($softBounced > 0) {
            $bounceType = 'soft_bounce';
        } elseif ($genericBounced > 0) {
            $bounceType = $this->normalizeBounceType(null, $reason);
        }

        return [
            'is_bounced' => $totalBounced > 0,
            'total_bounced' => $totalBounced,
            'hard_bounced' => $hardBounced,
            'soft_bounced' => $softBounced,
            'bounce_type' => $bounceType,
            'reason' => $reason,
            'delivered' => (int) ($stats['delivered'] ?? 0),
            'failed' => (int) ($stats['failed'] ?? 0),
            'opened' => (int) ($stats['opened'] ?? 0),
            'spam_complaints' => (int) ($stats['spamComplaints'] ?? $stats['spam_complaints'] ?? 0),
            'unsubscribed' => (int) ($stats['unsubscribed'] ?? 0),
            'updated_at' => $data['updatedAt'] ?? null,
        ];
    }

    /**
     * Get campaign details and delivery statistics from Pabbly API.
     */
    public function getCampaignDetails(string $pabblyCampaignId): ?array
    {
        if (empty($this->apiKey)) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Accept' => 'application/json',
            ])->connectTimeout(10)->timeout(15)->get("{$this->baseUrl}/campaigns/{$pabblyCampaignId}");

            if ($response->successful()) {
                return $response->json();
            }

            Log::warning("[PabblyService] getCampaignDetails returned status {$response->status()}: " . $response->body());
            return null;
        } catch (Exception $e) {
            Log::error("[PabblyService] getCampaignDetails exception: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Get subscriber overview statistics (subscribed, unsubscribed, bounced, spam) from Pabbly API v2.
     */
    public function getSubscriberOverviewStats(): ?array
    {
        if (empty($this->apiKey)) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Accept' => 'application/json',
            ])->connectTimeout(10)->timeout(15)->get("{$this->baseUrl}/subscribers/stats");

            if ($response->successful()) {
                return $response->json();
            }

            Log::warning("[PabblyService] getSubscriberOverviewStats returned status {$response->status()}: " . $response->body());
            return null;
        } catch (Exception $e) {
            Log::error("[PabblyService] getSubscriberOverviewStats exception: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Fetch a single page of bounced subscribers (including bounceType: hard_bounce | soft_bounce).
     */
    public function getBouncedSubscribersPage(int $page = 1, int $limit = 100): ?array
    {
        if (empty($this->apiKey)) {
            return null;
        }

        $safePage = max(1, $page);
        $safeLimit = max(1, min(100, $limit));

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Accept' => 'application/json',
            ])->connectTimeout(10)->timeout(20)->get("{$this->baseUrl}/subscribers", [
                'status' => 'bounced',
                'page' => $safePage,
                'limit' => $safeLimit,
            ]);

            if ($response->successful()) {
                return $response->json();
            }

            Log::warning("[PabblyService] getBouncedSubscribersPage({$safePage}) returned status {$response->status()}: " . $response->body());
            return null;
        } catch (Exception $e) {
            Log::error("[PabblyService] getBouncedSubscribersPage({$safePage}) exception: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Fetch all bounced subscribers across paginated responses from Pabbly API v2.
     *
     * @return array{subscribers: array<string, array>, complete: bool, pages_fetched: int, total_items: int, hard_count: int, soft_count: int, unknown_count: int}
     */
    public function getAllBouncedSubscribers(int $maxPages = 50, int $limit = 100): array
    {
        $byEmail = [];
        $pagesFetched = 0;
        $totalItems = 0;
        $complete = true;

        $maxPages = max(1, $maxPages);

        for ($page = 1; $page <= $maxPages; $page++) {
            $response = $this->getBouncedSubscribersPage($page, $limit);
            if (!is_array($response) || !isset($response['data'])) {
                $complete = false;
                break;
            }

            $pagesFetched++;
            $data = $response['data'];
            $subscribers = is_array($data['subscribers'] ?? null) ? $data['subscribers'] : [];
            $pagination = is_array($data['pagination'] ?? null) ? $data['pagination'] : [];

            if (isset($pagination['totalItems'])) {
                $totalItems = (int) $pagination['totalItems'];
            }

            foreach ($subscribers as $sub) {
                if (!is_array($sub)) {
                    continue;
                }
                $email = strtolower(trim((string) ($sub['email'] ?? '')));
                if ($email === '') {
                    continue;
                }

                $rawBounceType = $sub['bounceType'] ?? $sub['bounce_type'] ?? null;
                $rawReason = is_array($sub['suppressionDetail'] ?? null)
                    ? ($sub['suppressionDetail']['reason'] ?? null)
                    : null;
                $normalizedType = $this->normalizeBounceType($rawBounceType, $rawReason);
                $updatedAt = (is_array($sub['suppressionDetail'] ?? null) ? ($sub['suppressionDetail']['updatedAt'] ?? null) : null)
                    ?? ($sub['updatedAt'] ?? null)
                    ?? ($sub['createdAt'] ?? null);

                $candidate = [
                    'subscriber_id' => $sub['_id'] ?? $sub['id'] ?? null,
                    'email' => $email,
                    'status' => strtolower(trim((string) ($sub['status'] ?? 'bounced'))),
                    'bounce_type' => $normalizedType,
                    'raw_bounce_type' => $rawBounceType,
                    'is_suppressed' => (bool) ($sub['isSuppressed'] ?? true),
                    'suppression_detail' => is_array($sub['suppressionDetail'] ?? null) ? $sub['suppressionDetail'] : null,
                    'updated_at' => $updatedAt,
                    'total_sent' => (int) ($sub['totalSent'] ?? 0),
                    'total_delivered' => (int) ($sub['totalDelivered'] ?? 0),
                    'total_opens' => (int) ($sub['totalOpens'] ?? 0),
                ];

                // If duplicate email appears, keep hard_bounce over soft_bounce or newer updated_at
                if (!isset($byEmail[$email])) {
                    $byEmail[$email] = $candidate;
                } else {
                    $existing = $byEmail[$email];
                    if ($existing['bounce_type'] !== 'hard_bounce' && $candidate['bounce_type'] === 'hard_bounce') {
                        $byEmail[$email] = $candidate;
                    }
                }
            }

            $hasNext = (bool) ($pagination['hasNextPage'] ?? false);
            $totalPages = (int) ($pagination['totalPages'] ?? 0);

            if (empty($subscribers)) {
                break;
            }
            if (!$hasNext && ($totalPages === 0 || $page >= $totalPages)) {
                break;
            }
            if ($page === $maxPages) {
                $complete = false;
            }
        }

        $hardCount = 0;
        $softCount = 0;
        $unknownCount = 0;
        foreach ($byEmail as $row) {
            if ($row['bounce_type'] === 'hard_bounce') {
                $hardCount++;
            } elseif ($row['bounce_type'] === 'soft_bounce') {
                $softCount++;
            } else {
                $unknownCount++;
            }
        }

        return [
            'subscribers' => $byEmail,
            'complete' => $complete,
            'pages_fetched' => $pagesFetched,
            'total_items' => max($totalItems, count($byEmail)),
            'hard_count' => $hardCount,
            'soft_count' => $softCount,
            'unknown_count' => $unknownCount,
        ];
    }

    /**
     * Get subscriber statistics and engagement from Pabbly API.
     */
    public function getSubscriberStats(string $subscriberIdOrEmail): ?array
    {
        if (empty($this->apiKey)) {
            return null;
        }

        try {
            $encoded = rawurlencode(trim($subscriberIdOrEmail));
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Accept' => 'application/json',
            ])->connectTimeout(10)->timeout(15)->get("{$this->baseUrl}/subscribers/{$encoded}");

            if ($response->successful()) {
                return $response->json();
            }

            return null;
        } catch (Exception $e) {
            Log::error("[PabblyService] getSubscriberStats exception: " . $e->getMessage());
            return null;
        }
    }
}

