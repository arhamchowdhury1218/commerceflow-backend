<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MessengerService
{
    private string $graphUrl;

    public function __construct()
    {
        // Facebook Graph API base. Version can be bumped in .env if needed.
        $version        = config('services.facebook.graph_version', 'v21.0');
        $this->graphUrl = "https://graph.facebook.com/{$version}";
    }

    /**
     * Send a text message back to a customer on Messenger.
     *
     * @param  string $pageToken  The Page Access Token for the seller's page
     * @param  string $psid       The customer's page-scoped ID
     * @param  string $text       The reply text
     * @return array { success, message }
     */
    public function sendMessage(string $pageToken, string $psid, string $text): array
    {
        try {
            $response = Http::withToken($pageToken)
                ->post("{$this->graphUrl}/me/messages", [
                    'recipient'      => ['id' => $psid],
                    'messaging_type' => 'RESPONSE',
                    'message'        => ['text' => $text],
                ]);

            if ($response->successful()) {
                return ['success' => true, 'message' => 'Sent'];
            }

            Log::error('Messenger send failed', [
                'psid'     => $psid,
                'response' => $response->body(),
                'status'   => $response->status(),
            ]);

            return [
                'success' => false,
                'message' => $response->json('error.message') ?? 'Send failed',
            ];
        } catch (\Exception $e) {
            Log::error('Messenger send exception', [
                'psid'  => $psid,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Fetch a customer's display name from their PSID.
     * Best-effort — returns null if the call fails or isn't permitted
     * (some name access requires additional permissions/approval).
     *
     * @param  string $pageToken
     * @param  string $psid
     * @return string|null
     */
    public function fetchProfileName(string $pageToken, string $psid): ?string
    {
        try {
            $response = Http::withToken($pageToken)
                ->get("{$this->graphUrl}/{$psid}", [
                    'fields' => 'first_name,last_name',
                ]);

            if ($response->successful()) {
                $data = $response->json();
                $name = trim(
                    ($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')
                );
                return $name !== '' ? $name : null;
            }

            return null;
        } catch (\Exception $e) {
            // Name fetch is non-critical — just log and move on
            Log::info('Messenger profile fetch failed', [
                'psid'  => $psid,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }
}
<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MessengerService
{
    private string $graphUrl;

    public function __construct()
    {
        // Facebook Graph API base. Version can be bumped in .env if needed.
        $version        = config('services.facebook.graph_version', 'v21.0');
        $this->graphUrl = "https://graph.facebook.com/{$version}";
    }

    /**
     * Send a text message back to a customer on Messenger.
     *
     * @param  string $pageToken  The Page Access Token for the seller's page
     * @param  string $psid       The customer's page-scoped ID
     * @param  string $text       The reply text
     * @return array { success, message }
     */
    public function sendMessage(string $pageToken, string $psid, string $text): array
    {
        try {
            $response = Http::withToken($pageToken)
                ->post("{$this->graphUrl}/me/messages", [
                    'recipient'      => ['id' => $psid],
                    'messaging_type' => 'RESPONSE',
                    'message'        => ['text' => $text],
                ]);

            if ($response->successful()) {
                return ['success' => true, 'message' => 'Sent'];
            }

            Log::error('Messenger send failed', [
                'psid'     => $psid,
                'response' => $response->body(),
                'status'   => $response->status(),
            ]);

            return [
                'success' => false,
                'message' => $response->json('error.message') ?? 'Send failed',
            ];
        } catch (\Exception $e) {
            Log::error('Messenger send exception', [
                'psid'  => $psid,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Fetch a customer's display name from their PSID.
     * Best-effort — returns null if the call fails or isn't permitted
     * (some name access requires additional permissions/approval).
     *
     * @param  string $pageToken
     * @param  string $psid
     * @return string|null
     */
    public function fetchProfileName(string $pageToken, string $psid): ?string
    {
        try {
            $response = Http::withToken($pageToken)
                ->get("{$this->graphUrl}/{$psid}", [
                    'fields' => 'first_name,last_name',
                ]);

            if ($response->successful()) {
                $data = $response->json();
                $name = trim(
                    ($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')
                );
                return $name !== '' ? $name : null;
            }

            return null;
        } catch (\Exception $e) {
            // Name fetch is non-critical — just log and move on
            Log::info('Messenger profile fetch failed', [
                'psid'  => $psid,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }
}
