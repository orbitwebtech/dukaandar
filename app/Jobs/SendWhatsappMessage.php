<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\WhatsappAccount;
use App\Models\WhatsappMessage;
use App\Services\InvoicePdf;
use App\Services\WhatsApp\CloudApi;
use App\Services\WhatsApp\TemplateCatalog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WhatsApp W2: makes the Graph API call for one saved message (WhatsappSender wrote it "queued").
 * The row is claimed first (queued -> sending, one UPDATE): a message is never sent twice, even if this job runs twice.
 * Any failure marks the message failed with the reason, and is never retried by itself - a call that timed out may still
 * have reached the customer, so the user decides whether to send again (the order page shows the reason).
 * The invoice PDF is rendered and uploaded here, not in the web request.
 */
class SendWhatsappMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $messageId)
    {
    }

    public function handle(): void
    {
        $claimed = WhatsappMessage::whereKey($this->messageId)->where('status', WhatsappMessage::STATUS_QUEUED)
            ->update(['status' => WhatsappMessage::STATUS_SENDING, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
        if (!$claimed) return;

        $message = WhatsappMessage::find($this->messageId);
        $account = WhatsappAccount::where('store_id', $message->store_id)->first();
        if (!$account?->isConnected()) {
            $message->markFailed(null, 'WhatsApp is no longer connected for this store. Connect it again in Settings → WhatsApp.');

            return;
        }

        try {
            $document = null;
            if ($message->purpose === TemplateCatalog::INVOICE) {
                $order = Order::withTrashed()->where('store_id', $message->store_id)->find($message->order_id);
                if (!$order) {
                    $message->markFailed(null, 'The order no longer exists.');

                    return;
                }
                @set_time_limit(120); // rendering the PDF and uploading it are the slow part
                $filename = preg_replace('/[^A-Za-z0-9._-]/', '-', InvoicePdf::filename($order));
                $mediaId = CloudApi::uploadMedia($account->phone_number_id, $account->access_token, InvoicePdf::make($order)->output(), $filename);
                $document = ['id' => $mediaId, 'filename' => $filename];
            }

            $wamid = CloudApi::sendTemplate($account->phone_number_id, $account->access_token, $message->to_wa_id,
                $message->template_name, $message->language, $message->params ?? [], $document);

            $message->update([
                'wamid' => $wamid,
                'status' => WhatsappMessage::STATUS_SENT,
                'sent_at' => now(),
                'error_code' => null,
                'error_message' => null,
            ]);
        } catch (Throwable $e) {
            $code = CloudApi::errorCode($e);
            Log::warning('WhatsApp message failed', ['message_id' => $message->id, 'store_id' => $message->store_id,
                'code' => $code, 'error' => CloudApi::errorMessage($e)]);
            $message->markFailed($code === null ? null : (string) $code, CloudApi::explainSendError($code, CloudApi::errorMessage($e)));
        }
    }
}
