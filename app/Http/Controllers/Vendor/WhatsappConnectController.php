<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\AutoSend;
use App\Services\WhatsApp\CloudApi;
use App\Services\WhatsApp\TemplateService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * WhatsApp W1: connects a store's WhatsApp Business app number to the Cloud API in coexistence mode (Meta Embedded
 * Signup), so the website can send from the number the shop keeps using on the app. Settings -> WhatsApp.
 * The browser sends only the one-time code and the ids Meta posted to it; the token exchange happens here, so no token
 * ever reaches the browser. The number is never registered (POST /register): a coexistence number is already registered
 * on the app, and registering it again would take it off the app.
 */
class WhatsappConnectController extends Controller
{
    private const SYNCS = [
        'contacts_sync_requested_at' => 'smb_app_state_sync',
        'history_sync_requested_at' => 'history',
    ];

    public function store(Request $request, Store $store)
    {
        abort_unless(CloudApi::isConfigured(), 404);

        $validated = $request->validate([
            'code' => 'required|string|max:2048',
            'waba_id' => ['required', 'string', 'regex:/^\d{1,64}$/'],
            'phone_number_id' => ['nullable', 'string', 'regex:/^\d{1,64}$/'],
            'coexistence' => 'boolean',
        ]);

        @set_time_limit(120); // about ten calls to Meta, and the sample upload for the invoice template

        try {
            $token = CloudApi::exchangeCode($validated['code']);
            $phoneNumberId = $validated['phone_number_id'] ?? null;
            if (!$phoneNumberId) {
                // A WhatsApp Business app number moved over by coexistence is the account's only number
                $numbers = CloudApi::phoneNumbers($validated['waba_id'], $token);
                if (count($numbers) !== 1 || empty($numbers[0]['id'])) {
                    throw new RuntimeException(count($numbers)
                        ? 'This WhatsApp Business account has ' . count($numbers) . ' numbers. Connect again and choose one number.'
                        : 'Meta did not return a phone number for this WhatsApp Business account. Please connect again.');
                }
                $phoneNumberId = (string) $numbers[0]['id'];
            }
        } catch (Throwable $e) {
            Log::warning('WhatsApp connect failed', ['store_id' => $store->id, 'error' => CloudApi::errorMessage($e)]);

            return back()->with('error', 'Could not complete the connection with Meta: ' . CloudApi::errorMessage($e));
        }

        $takenElsewhere = WhatsappAccount::where('phone_number_id', $phoneNumberId)->where('store_id', '!=', $store->id)->exists();
        if ($takenElsewhere) {
            return back()->with('error', 'This WhatsApp number is already connected to another store. Disconnect it there first.');
        }

        try {
            // Every signup is a new onboarding: its two syncs are due again (Meta: once each, within 24 hours)
            $account = DB::transaction(function () use ($store, $validated, $phoneNumberId, $token) {
                $account = WhatsappAccount::updateOrCreate(['store_id' => $store->id], [
                    'waba_id' => $validated['waba_id'],
                    'phone_number_id' => $phoneNumberId,
                    'access_token' => $token,
                    'status' => WhatsappAccount::STATUS_PENDING,
                    'is_coexistence' => (bool) ($validated['coexistence'] ?? false),
                    'contacts_sync_requested_at' => null,
                    'history_sync_requested_at' => null,
                    'last_error' => null,
                    'connected_at' => null,
                ]);
                // A NEW connection (the first one, or after Disconnect) turns automatic sending on (user decision
                // 2026-12-15); a signup over an existing connection keeps the shop's choice
                if ($account->wasRecentlyCreated) {
                    foreach (AutoSend::SETTINGS as $key) $store->setSetting($key, '1');
                }

                return $account;
            });
        } catch (UniqueConstraintViolationException) {
            return back()->with('error', 'This WhatsApp number is already connected to another store. Disconnect it there first.');
        }

        return $this->finishSetup($store, $account);
    }

    /** Runs the setup steps that have not finished yet, with the saved token (no new signup). */
    public function retry(Store $store)
    {
        $account = $store->whatsappAccount;
        if (!$account) return back()->with('error', 'Connect WhatsApp first.');
        if ($account->isConnected()) return back()->with('success', 'WhatsApp is already connected.');

        @set_time_limit(120);

        return $this->finishSetup($store, $account);
    }

    /** Re-reads the templates' Meta review status and submits any that are missing or could not be submitted. */
    public function syncTemplates(Store $store)
    {
        $account = $store->whatsappAccount;
        if (!$account?->isConnected()) return back()->with('error', 'Connect WhatsApp first.');

        @set_time_limit(120);
        try {
            $failed = TemplateService::sync($store, $account);
        } catch (Throwable $e) {
            return back()->with('error', $this->explain($e));
        }

        return $failed
            ? back()->with('error', 'Some message templates could not be sent to Meta. The reason is shown next to each one.')
            : back()->with('success', 'Template status refreshed.');
    }

    /** W5: the automatic-sending switches (Settings -> WhatsApp); both are turned on by a new connection (store()). */
    public function autoSend(Request $request, Store $store)
    {
        abort_unless(CloudApi::isConfigured(), 404);

        $validated = $request->validate(array_fill_keys(array_keys(AutoSend::SETTINGS), 'required|boolean'));
        foreach (AutoSend::SETTINGS as $purpose => $key) {
            $store->setSetting($key, $validated[$purpose] ? '1' : '0');
        }

        return back()->with('success', 'Automatic sending saved.');
    }

    /**
     * Forgets the number and its token here, turns the automatic-sending switches off (a later connect turns them on
     * again) and stops Meta's webhooks for it (best effort). Nothing can be sent from the website until the store connects
     * again; the wa.me buttons keep working. Meta has no API to revoke the token: the shop removes Dukaandar in its
     * Business Settings (and, for a WhatsApp Business app number, in the app). The message log is kept.
     */
    public function destroy(Store $store)
    {
        $account = $store->whatsappAccount;
        if (!$account) return back()->with('success', 'WhatsApp is not connected.');

        try {
            CloudApi::unsubscribeApp($account->waba_id, $account->access_token);
        } catch (Throwable $e) {
            Log::warning('WhatsApp unsubscribe failed on disconnect', ['store_id' => $store->id, 'error' => CloudApi::errorMessage($e)]);
        }

        DB::transaction(function () use ($store, $account) {
            $store->whatsappTemplates()->delete();
            $store->settings()->whereIn('key', AutoSend::SETTINGS)->delete();
            $account->delete();
        });

        return back()->with('success', 'WhatsApp disconnected.'); // short by user decision 2026-12-15 (the Meta-side steps are in the README)
    }

    /**
     * The setup steps after the token exchange. A failure of a required step (subscribing the app, reading the number)
     * leaves the account "pending" with the step and the reason, for Retry setup.
     * The two coexistence syncs are OPTIONAL (user decision 2026-12-16): Dukaandar never uses the synced contacts or chats,
     * and Meta accepts each sync only once, for the number's FIRST onboarding, within 24 hours - so a number another app
     * onboarded first (or a second signup) is refused (#135000 "Generic user error"). Each sync is asked at most once
     * (its column is set when tried, success or not); a refusal is logged and the setup goes on.
     */
    private function finishSetup(Store $store, WhatsappAccount $account)
    {
        $step = 'subscribing Dukaandar to your WhatsApp account';
        try {
            CloudApi::subscribeApp($account->waba_id, $account->access_token);
            $step = 'reading the WhatsApp number';
            $details = CloudApi::phoneNumberDetails($account->phone_number_id, $account->access_token);

            if (!$account->is_coexistence && strtoupper((string) ($details['status'] ?? '')) !== 'CONNECTED') {
                throw new RuntimeException('This number is not set up for sending yet. Connect again and choose the number you use '
                    . 'on the WhatsApp Business app.');
            }
            if ($account->is_coexistence) {
                foreach (self::SYNCS as $column => $syncType) {
                    if ($account->{$column}) continue;
                    try {
                        CloudApi::requestSync($account->phone_number_id, $account->access_token, $syncType);
                    } catch (Throwable $e) {
                        Log::info('WhatsApp coexistence sync not accepted by Meta; setup continues', [
                            'store_id' => $store->id, 'sync_type' => $syncType, 'error' => CloudApi::errorMessage($e),
                        ]);
                    }
                    $account->update([$column => now()]); // tried: never asked again
                }
            }

            $step = 'saving the connection';
            $account->update([
                'display_phone_number' => $details['display_phone_number'] ?? null,
                'verified_name' => $details['verified_name'] ?? null,
                'status' => WhatsappAccount::STATUS_CONNECTED,
                'connected_at' => now(),
                'last_error' => null,
            ]);
        } catch (Throwable $e) {
            $reason = $this->explain($e, $step);
            $account->update(['status' => WhatsappAccount::STATUS_PENDING, 'last_error' => mb_substr($reason, 0, 500)]);
            Log::warning('WhatsApp setup incomplete', ['store_id' => $store->id, 'step' => $step, 'error' => CloudApi::errorMessage($e)]);

            return back()->with('error', $reason);
        }

        try {
            $failed = TemplateService::sync($store, $account);
        } catch (Throwable) {
            $failed = 1; // the templates are read again by Refresh
        }

        return back()->with('success', $failed
            ? 'WhatsApp connected. Some message templates could not be sent to Meta yet: press Refresh in the templates list.'
            : 'WhatsApp connected. The message templates were sent to Meta for approval.');
    }

    /** Meta's error, in words a shop owner can act on; $step names the setup step that failed. */
    private function explain(Throwable $e, ?string $step = null): string
    {
        return match (CloudApi::errorCode($e)) {
            190 => 'Meta no longer accepts this connection (the access was removed or expired). Disconnect and connect WhatsApp again.',
            default => 'WhatsApp setup did not finish' . ($step ? " ({$step})" : '') . ': ' . CloudApi::errorMessage($e),
        };
    }
}
