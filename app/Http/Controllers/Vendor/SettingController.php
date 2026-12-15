<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\WhatsApp\CloudApi;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SettingController extends Controller
{
    public function index(Store $store)
    {
        $settings = $store->settings->pluck('value', 'key')->toArray();

        return Inertia::render('Vendor/Settings/Index', [
            'settings' => $settings,
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'slug' => $store->slug,
            ],
            'organization' => [
                'id' => $store->organization->id,
                'name' => $store->organization->name,
            ],
            'whatsapp' => $this->whatsapp($store),
        ]);
    }

    /**
     * WhatsApp W1: the Settings -> WhatsApp tab. Null while Dukaandar's Meta app is not configured (the tab is hidden).
     * Only public values: the app id / configuration id open Meta's signup in the browser; the token is never sent.
     */
    private function whatsapp(Store $store): ?array
    {
        if (!CloudApi::isConfigured()) return null;

        $account = $store->whatsappAccount;

        return [
            'meta' => [
                'app_id' => (string) config('services.meta.app_id'),
                'config_id' => (string) config('services.meta.config_id'),
                'graph_version' => (string) config('services.meta.graph_version'),
            ],
            'account' => $account ? [
                'status' => $account->status,
                'display_phone_number' => $account->display_phone_number,
                'verified_name' => $account->verified_name,
                'is_coexistence' => $account->is_coexistence,
                'last_error' => $account->last_error,
                'connected_at' => $account->connected_at?->toIso8601String(),
            ] : null,
            'templates' => $account
                ? $store->whatsappTemplates()->orderBy('id')->get(['purpose', 'name', 'status', 'category', 'rejected_reason'])->toArray()
                : [],
            // W5: the automatic-sending switches (turned on by a new connection)
            'auto' => \App\Services\WhatsApp\AutoSend::switches($store),
        ];
    }

    public function update(Request $request, Store $store)
    {
        $allowed = [
            'shop_name', 'owner_name', 'whatsapp_number', 'address', 'city',
            'gst_number', 'prices_include_tax', 'google_review_link', 'instagram_handle',
            'invoice_prefix', 'invoice_footer', 'whatsapp_template', 'show_cost_price',
            'review_text', 'review_reprompt_interval',
            'slow_moving_days', 'primary_color',
        ];

        foreach ($request->only($allowed) as $key => $value) {
            if ($key === 'primary_color') {
                $value = \App\Support\ThemePalette::normalize($value);
            } elseif (is_array($value)) {
                $value = json_encode($value);
            } elseif (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            $store->setSetting($key, $value);
        }

        return back()->with('success', 'Settings saved successfully.');
    }

    public function uploadLogo(Request $request, Store $store)
    {
        $request->validate(['logo' => 'required|image|max:2048']);

        $path = $request->file('logo')->store('logos', 'public');
        $store->setSetting('logo', $path);

        return back()->with('success', 'Logo uploaded successfully.');
    }
}
