<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\CourierManager;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    private CourierManager $couriers;

    public function __construct(CourierManager $couriers)
    {
        $this->couriers = $couriers;
    }

    // GET /api/settings
    // Returns current business settings
    public function index(Request $request)
    {
        $user     = $request->user();
        $business = $user->business;

        return response()->json([
            'user'     => [
                'name'  => $user->name,
                'email' => $user->email,
            ],
            'business' => [
                'id'               => $business->id,
                'name'             => $business->name,
                'whatsapp_number'  => $business->whatsapp_number,
                'facebook_page_id' => $business->facebook_page_id,
                'instagram_id'     => $business->instagram_id,
            ],
            // Never return actual API keys — only whether each is set
            'integrations' => [
                'couriers'             => $this->couriersPayload($business),
                // Older frontend builds read these two; keep until none are live
                'steadfast_configured' => CourierManager::isComplete('steadfast', $business->courierConfig('steadfast')),
                'steadfast_test_mode'  => (bool) ($business->courierConfig('steadfast')['test_mode'] ?? false),
                'mail_configured'      => !empty(config('mail.from.address')),
                'mail_from'            => config('mail.from.address'),
                // Facebook page connection — true if both the page ID and
                // token are saved. We never send the token itself back.
                // Checks the raw column, not the decrypted value, so this page
                // still loads (and the seller can re-enter the token) even if
                // a stored token can no longer be decrypted.
                'facebook_configured'  => !empty($business->facebook_page_id)
                    && filled($business->getRawOriginal('facebook_page_token')),
                'facebook_page_id'     => $business->facebook_page_id,
            ],
        ]);
    }

    // PUT /api/settings/business
    // Updates business profile
    public function updateBusiness(Request $request)
    {
        $request->validate([
            'name'             => 'required|string|max:255',
            'whatsapp_number'  => 'nullable|string|max:20',
            'facebook_page_id' => 'nullable|string|max:255',
            'instagram_id'     => 'nullable|string|max:255',
        ]);

        $business = $request->user()->business;
        $business->update([
            'name'             => $request->name,
            'whatsapp_number'  => $request->whatsapp_number,
            'facebook_page_id' => $request->facebook_page_id,
            'instagram_id'     => $request->instagram_id,
        ]);

        return response()->json([
            'message'  => 'Business updated successfully',
            'business' => $business,
        ]);
    }

    // PUT /api/settings/facebook
    // Saves the Facebook Page connection (page ID + Page Access Token).
    // The token is stored but never returned to the frontend.
    public function updateFacebook(Request $request)
    {
        $request->validate([
            'facebook_page_id'    => 'required|string|max:255',
            'facebook_page_token' => 'required|string',
        ]);

        $business = $request->user()->business;
        $business->update([
            'facebook_page_id'    => $request->facebook_page_id,
            'facebook_page_token' => $request->facebook_page_token,
        ]);

        return response()->json([
            'message'             => 'Facebook page connected successfully',
            'facebook_configured' => true,
            'facebook_page_id'    => $business->facebook_page_id,
        ]);
    }

    // PUT /api/settings/profile
    // Updates seller name
    public function updateProfile(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $request->user()->update(['name' => $request->name]);

        return response()->json([
            'message' => 'Profile updated successfully',
            'user'    => $request->user(),
        ]);
    }

    // ── COURIERS ────────────────────────────────────────────────────────────
    // Each seller keeps their OWN courier credentials, encrypted on their
    // business row. Secrets go in, are never sent back: the API only reports
    // which secrets are set.

    // What the Settings form needs for each courier: status, the non-secret
    // values to pre-fill, and which secrets are already saved.
    private function couriersPayload(Business $business): array
    {
        $payload = [];

        foreach (CourierManager::FIELDS as $name => $def) {
            $config = $business->courierConfig($name);

            $payload[$name] = [
                'label'       => $def['label'],
                'configured'  => CourierManager::isComplete($name, $config),
                'test_mode'   => (bool) ($config['test_mode'] ?? false),
                'secrets_set' => collect($def['secret'])
                    ->mapWithKeys(fn($f) => [$f => filled($config[$f] ?? null)])
                    ->all(),
                'values'      => collect($def['plain'])
                    ->mapWithKeys(fn($f) => [$f => $config[$f] ?? ''])
                    ->all(),
            ];
        }

        return $payload;
    }

    private function knownCourierOrFail(string $courier): void
    {
        abort_unless(CourierManager::isKnown($courier), 404, 'Unknown courier.');
    }

    // PUT /api/settings/couriers/{courier}
    // Saves one courier's settings. A secret left blank keeps its saved
    // value, so the seller only retypes what they want to change.
    public function updateCourier(Request $request, string $courier)
    {
        $this->knownCourierOrFail($courier);

        $def   = CourierManager::FIELDS[$courier];
        $rules = ['test_mode' => 'sometimes|boolean'];
        foreach (array_merge($def['secret'], $def['plain']) as $field) {
            $rules[$field] = 'nullable|string|max:255';
        }
        $request->validate($rules);

        $business    = $request->user()->business;
        $all         = $business->courier_credentials ?? [];
        $config      = $all[$courier] ?? [];

        foreach ($def['secret'] as $field) {
            $value = trim((string) $request->input($field, ''));
            if ($value !== '') {
                $config[$field] = $value; // blank = keep what's saved
            }
        }

        foreach ($def['plain'] as $field) {
            if ($request->exists($field)) {
                $value = trim((string) $request->input($field, ''));
                if ($value === '') {
                    unset($config[$field]);
                } else {
                    $config[$field] = $value;
                }
            }
        }

        if ($request->has('test_mode')) {
            $config['test_mode'] = $request->boolean('test_mode');
        }

        $all[$courier] = $config;
        $business->courier_credentials = $all;
        $business->save();

        return response()->json([
            'message' => $def['label'] . ' settings saved',
            'courier' => $this->couriersPayload($business)[$courier],
        ]);
    }

    // DELETE /api/settings/couriers/{courier}
    // Removes all of one courier's saved settings
    public function deleteCourier(Request $request, string $courier)
    {
        $this->knownCourierOrFail($courier);

        $business = $request->user()->business;
        $all      = $business->courier_credentials ?? [];
        unset($all[$courier]);

        $business->courier_credentials = $all ?: null;
        $business->save();

        return response()->json([
            'message' => CourierManager::FIELDS[$courier]['label'] . ' settings removed',
            'courier' => $this->couriersPayload($business)[$courier],
        ]);
    }

    // POST /api/settings/couriers/{courier}/test
    // Checks the seller's saved credentials against the courier
    public function testCourier(Request $request, string $courier)
    {
        $this->knownCourierOrFail($courier);

        $result = $this->couriers
            ->for($request->user()->business, $courier)
            ->testConnection();

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    // POST /api/settings/test-steadfast
    // Older route, kept so a not-yet-updated frontend keeps working
    public function testSteadFast(Request $request)
    {
        return $this->testCourier($request, 'steadfast');
    }
}
