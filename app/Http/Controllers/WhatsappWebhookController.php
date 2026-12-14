<?php

namespace App\Http\Controllers;

use App\Models\WhatsappAccount;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use App\Services\WhatsApp\CloudApi;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp W2: Meta's webhook for every connected store (public: /webhooks/whatsapp, no session, no CSRF token).
 * GET answers Meta's verification with the configured verify token. POST is accepted only with a valid
 * X-Hub-Signature-256 (HMAC-SHA256 of the raw body with the app secret). It handles:
 *  - messages.statuses: delivery status of the messages the website sent (sent / delivered / read / failed), found by
 *    wamid within the store whose number the update is for; a status never moves back (webhooks arrive at least once
 *    and out of order); "failed" wins over sent / delivered, never over read;
 *  - message_template_status_update / template_category_update: Meta's review of the store's templates;
 *  - account_update PARTNER_REMOVED: the number was disconnected from Dukaandar in the WhatsApp Business app.
 * Everything else (the coexistence history / contact syncs, messages typed on the phone, incoming messages) is
 * acknowledged and ignored - the conversation itself stays on the phone (no inbox, decision A8).
 * Always 200 once the signature is valid, so Meta does not retry what the app chose to ignore.
 */
class WhatsappWebhookController extends Controller
{
    public function verify(Request $request)
    {
        $token = config('services.meta.webhook_verify_token');
        if (!filled($token) || $request->query('hub_mode') !== 'subscribe'
            || !hash_equals((string) $token, (string) $request->query('hub_verify_token'))) {
            abort(403);
        }

        return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
    }

    public function handle(Request $request)
    {
        $secret = (string) config('services.meta.app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');
        if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            abort(403);
        }

        foreach ((array) $request->input('entry', []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                match ($change['field'] ?? null) {
                    'messages' => $this->statuses($value),
                    'message_template_status_update' => $this->templateStatus((string) ($entry['id'] ?? ''), $value),
                    'template_category_update' => $this->templateCategory((string) ($entry['id'] ?? ''), $value),
                    'account_update' => $this->accountUpdate((string) ($entry['id'] ?? ''), $value),
                    default => null,
                };
            }
        }

        return response()->json(['ok' => true]);
    }

    private function statuses(array $value): void
    {
        $account = WhatsappAccount::where('phone_number_id', (string) data_get($value, 'metadata.phone_number_id'))->first();
        if (!$account) return;

        foreach ((array) ($value['statuses'] ?? []) as $status) {
            $message = WhatsappMessage::where('store_id', $account->store_id)->where('wamid', (string) ($status['id'] ?? ''))->first();
            $new = (string) ($status['status'] ?? '');
            if (!$message || $new === '') continue;
            $at = is_numeric($status['timestamp'] ?? null) ? Carbon::createFromTimestamp((int) $status['timestamp']) : now();

            if ($new === WhatsappMessage::STATUS_FAILED) {
                if ($message->status === WhatsappMessage::STATUS_READ) continue;
                $error = (array) ($status['errors'][0] ?? []);
                $code = is_numeric($error['code'] ?? null) ? (int) $error['code'] : null;
                $text = (string) (data_get($error, 'error_data.details') ?: ($error['message'] ?? $error['title'] ?? 'Meta could not deliver the message.'));
                $message->markFailed($code === null ? null : (string) $code, CloudApi::explainSendError($code, $text));
                continue;
            }

            $rank = WhatsappMessage::STATUS_RANK[$new] ?? null;
            $current = WhatsappMessage::STATUS_RANK[$message->status] ?? null; // null = failed: a later "delivered" does not undo it
            if ($rank === null || $current === null || $rank <= $current) continue;

            $message->update(array_filter([
                'status' => $new,
                'sent_at' => $message->sent_at ?? $at,
                'delivered_at' => in_array($new, [WhatsappMessage::STATUS_DELIVERED, WhatsappMessage::STATUS_READ], true) ? ($message->delivered_at ?? $at) : null,
                'read_at' => $new === WhatsappMessage::STATUS_READ ? $at : null,
            ]));
        }
    }

    private function templateStatus(string $wabaId, array $value): void
    {
        $status = strtoupper((string) ($value['event'] ?? ''));
        if ($status === '') return;

        $reason = trim((string) ($value['reason'] ?? ''));
        $this->templates($wabaId, $value)->update([
            'status' => mb_substr($status, 0, 20),
            'rejected_reason' => $status === 'REJECTED' && $reason !== '' && strtoupper($reason) !== 'NONE' ? mb_substr($reason, 0, 500) : null,
            'updated_at' => now(),
        ]);
    }

    private function templateCategory(string $wabaId, array $value): void
    {
        $category = strtoupper((string) ($value['new_category'] ?? ''));
        if ($category !== '') $this->templates($wabaId, $value)->update(['category' => mb_substr($category, 0, 20), 'updated_at' => now()]);
    }

    /** The template rows of the stores connected through this WhatsApp Business account (templates belong to the account). */
    private function templates(string $wabaId, array $value)
    {
        return WhatsappTemplate::whereIn('store_id', WhatsappAccount::where('waba_id', $wabaId)->select('store_id'))
            ->where('name', (string) ($value['message_template_name'] ?? ''))
            ->where('language', (string) ($value['message_template_language'] ?? ''));
    }

    private function accountUpdate(string $wabaId, array $value): void
    {
        if (($value['event'] ?? null) !== 'PARTNER_REMOVED') return;

        $stores = WhatsappAccount::where('waba_id', $wabaId)->pluck('store_id');
        WhatsappAccount::where('waba_id', $wabaId)->update([
            'status' => WhatsappAccount::STATUS_PENDING,
            'last_error' => 'This number was disconnected from Dukaandar in the WhatsApp Business app. Disconnect here and connect again to send from the website.',
            'updated_at' => now(),
        ]);
        if ($stores->isNotEmpty()) Log::info('WhatsApp number disconnected in the app', ['store_ids' => $stores->all()]);
    }
}
