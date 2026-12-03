<?php

namespace App\Http\Controllers;

use App\Models\GlobalSuppression;
use App\Models\RecipientClick;
use App\Models\RecipientLog;
use App\Models\RecipientOpen;
use App\Services\SalesforceService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class TrackingController extends Controller
{
    public function __construct(
        protected SalesforceService $sfService
    ) {}

    /**
     * 1x1 Transparent Open Tracking Pixel.
     */
    public function trackOpen(string $token, Request $request)
    {
        $ipAddr = $this->resolveClientIp($request);
        $userAgent = $request->userAgent();
        $simCountry = $request->input('country');
        $simRegion = $request->input('region');
        $simCity = $request->input('city');

        $log = RecipientLog::where('tracking_token', $token)->first();

        if ($log) {
            $logUpdates = [];
            if (in_array($log->delivery_status, ['sent', 'delivered'])) {
                $logUpdates['delivery_status'] = 'opened';
            }

            $country = $simCountry;
            $region = $simRegion;
            $city = $simCity;

            if (!$country) {
                $ipGeo = $this->sfService->geolocateIpAddress($ipAddr);
                if (!empty($ipGeo['country'])) {
                    $country = $ipGeo['country'];
                    $region = $region ?: ($ipGeo['region'] ?? '');
                    $city = $city ?: ($ipGeo['city'] ?? '');
                }
            }

            if (!$country) {
                $country = $log->country;
                $region = $region ?: $log->region;
                $city = $city ?: $log->city;
            }

            if (!$country) {
                $crmRecord = (!empty($log->salesforce_record_id) && !str_starts_with($log->salesforce_record_id, 'RAW_') && $log->salesforce_record_id !== 'N/A')
                    ? $this->sfService->getSalesforceRecord($log->salesforce_record_id)
                    : null;
                if (!$crmRecord && !empty($log->email)) {
                    $crmRecord = $this->sfService->getSalesforceRecordByEmail($log->email);
                }
                if (!empty($crmRecord['country'])) {
                    $country = $crmRecord['country'];
                    $region = $region ?: ($crmRecord['region'] ?? '');
                    $city = $city ?: ($crmRecord['city'] ?? '');
                }
            }

            if (!$country && !empty($log->email)) {
                $inferred = $this->sfService->inferLocationFromEmailDomain($log->email);
                if (!empty($inferred['country'])) {
                    $country = $inferred['country'];
                    $region = $region ?: ($inferred['region'] ?? '');
                    $city = $city ?: ($inferred['city'] ?? '');
                }
            }

            if (!$country && in_array($ipAddr, ['127.0.0.1', '::1'])) {
                $country = $this->sfService->resolveDefaultDispatchCountry();
            }

            $country = $country ?: $this->sfService->resolveDefaultDispatchCountry();
            $region = $region ?: '';
            $city = $city ?: '';

            if (empty($log->country) && !empty($country)) {
                $logUpdates['country'] = $country;
            }
            if (empty($log->region) && !empty($region)) {
                $logUpdates['region'] = $region;
            }
            if (empty($log->city) && !empty($city)) {
                $logUpdates['city'] = $city;
            }
            if (!empty($logUpdates)) {
                $log->update($logUpdates);
            }

            RecipientOpen::create([
                'recipient_log_id' => $log->id,
                'opened_at' => Carbon::now(),
                'ip_address' => $ipAddr,
                'user_agent' => $userAgent,
                'country' => $country,
                'region' => $region,
                'city' => $city,
            ]);
        }

        // 1x1 blank transparent GIF pixel binary data
        $gifData = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');

        return response($gifData, 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /**
     * Tracked Link Click Redirection.
     */
    public function trackClick(string $token, Request $request)
    {
        $url = $request->input('url');
        if (!$url) {
            return response('Missing destination URL', 400);
        }

        $ipAddr = $request->ip();
        $userAgent = $request->userAgent();

        $log = RecipientLog::where('tracking_token', $token)->first();

        if ($log) {
            RecipientClick::create([
                'recipient_log_id' => $log->id,
                'clicked_at' => Carbon::now(),
                'url' => $url,
                'ip_address' => $ipAddr,
                'user_agent' => $userAgent,
            ]);

            if (in_array($log->delivery_status, ['sent', 'delivered'])) {
                $log->update(['delivery_status' => 'opened']);
            }
        }

        return redirect()->away($url);
    }

    /**
     * Unsubscribe Handling & Salesforce Status Sync.
     */
    public function trackUnsubscribe(string $token, Request $request)
    {
        $log = RecipientLog::where('tracking_token', $token)->first();

        if (!$log) {
            return response('Invalid link.', 400);
        }

        $email = $log->email;
        $sfId = $log->salesforce_record_id;

        if ($request->isMethod('post') || $request->input('confirm') === '1') {
            // Add to global suppression list
            GlobalSuppression::firstOrCreate(
                ['email' => $email],
                ['reason' => 'Unsubscribe Link Click', 'added_at' => Carbon::now()]
            );

            // Update delivery_status
            $log->update(['delivery_status' => 'unsubscribed']);

            // Synchronize status back to Salesforce Mock
            $this->sfService->updateSalesforceRecord($sfId, ['opted_out' => true]);

            return view('tracking.unsubscribed', ['email' => $email, 'success' => true]);
        }

        return view('tracking.unsubscribed', ['email' => $email, 'success' => false, 'token' => $token]);
    }

    /**
     * Resolve client IP address respecting proxy forwarding headers (e.g. ngrok/Cloudflare).
     */
    protected function resolveClientIp(Request $request): string
    {
        $candidates = [];
        if ($cfIp = $request->header('CF-Connecting-IP')) {
            $candidates[] = trim((string) $cfIp);
        }
        if ($xff = $request->header('X-Forwarded-For')) {
            foreach (explode(',', (string) $xff) as $part) {
                $candidates[] = trim($part);
            }
        }
        if ($realIp = $request->header('X-Real-IP')) {
            $candidates[] = trim((string) $realIp);
        }

        foreach ($candidates as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
        }

        return (string) ($request->ip() ?: '127.0.0.1');
    }
}
