<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * WhatsApp W1: the calls to Meta's Graph API (WhatsApp Cloud API) the app makes. Dukaandar is a Tech Provider: every
 * call about a store's number is made with that store's own business token (from Embedded Signup); the app secret is
 * used only for the one-time code exchange, the sample-file upload and (W2) webhook signatures.
 * Adapted from the origin/staging branch, without number registration: a coexistence number is already registered on
 * the WhatsApp Business app, and registering it again would take it off the app.
 */
class CloudApi
{
    /** The integration is shown only when Dukaandar's Meta app is configured (config/services.php 'meta'). */
    public static function isConfigured(): bool
    {
        return filled(config('services.meta.app_id')) && filled(config('services.meta.app_secret'))
            && filled(config('services.meta.config_id'));
    }

    public static function graphUrl(string $path): string
    {
        return 'https://graph.facebook.com/' . config('services.meta.graph_version') . '/' . ltrim($path, '/');
    }

    /** The code from Embedded Signup (valid 5 minutes, once) for the store's business token. No redirect_uri. */
    public static function exchangeCode(string $code): string
    {
        $token = Http::acceptJson()->timeout(20)
            ->get(self::graphUrl('oauth/access_token'), [
                'client_id' => config('services.meta.app_id'),
                'client_secret' => config('services.meta.app_secret'),
                'code' => $code,
            ])
            ->throw()
            ->json('access_token');

        if (!is_string($token) || $token === '') throw new RuntimeException('Meta did not return an access token for this code.');

        return $token;
    }

    /** Subscribe Dukaandar's app to the store's WhatsApp Business account, so its webhooks reach us (W2). */
    public static function subscribeApp(string $wabaId, string $token): void
    {
        self::client($token)->post(self::graphUrl("{$wabaId}/subscribed_apps"))->throw();
    }

    public static function unsubscribeApp(string $wabaId, string $token): void
    {
        self::client($token)->delete(self::graphUrl("{$wabaId}/subscribed_apps"))->throw();
    }

    /** The phone numbers of a WhatsApp Business account (a coexistence signup may not post the number's id). */
    public static function phoneNumbers(string $wabaId, string $token): array
    {
        return self::client($token)
            ->get(self::graphUrl("{$wabaId}/phone_numbers"), ['fields' => 'id,display_phone_number,verified_name,status'])
            ->throw()
            ->json('data') ?: [];
    }

    public static function phoneNumberDetails(string $phoneNumberId, string $token): array
    {
        return self::client($token)
            ->get(self::graphUrl($phoneNumberId), ['fields' => 'display_phone_number,verified_name,status,quality_rating'])
            ->throw()
            ->json() ?: [];
    }

    /**
     * Coexistence: ask Meta to sync the WhatsApp Business app's contacts ('smb_app_state_sync') or chat history
     * ('history'). Meta requires both within 24 hours of the signup and accepts each only once.
     */
    public static function requestSync(string $phoneNumberId, string $token, string $syncType): void
    {
        self::client($token)
            ->post(self::graphUrl("{$phoneNumberId}/smb_app_data"), ['messaging_product' => 'whatsapp', 'sync_type' => $syncType])
            ->throw();
    }

    /** Every message template on the WhatsApp Business account (all pages). */
    public static function listTemplates(string $wabaId, string $token): array
    {
        $templates = [];
        $url = self::graphUrl("{$wabaId}/message_templates");
        $query = ['fields' => 'id,name,language,status,category,rejected_reason', 'limit' => 100];
        for ($page = 0; $url && $page < 20; $page++) {
            $response = self::client($token)->get($url, $query)->throw();
            array_push($templates, ...($response->json('data') ?: []));
            $url = $response->json('paging.next');
            $query = []; // the next-page link carries its own query
        }

        return $templates;
    }

    /** Submit a template for Meta's review. Returns Meta's answer: id, status, category. */
    public static function createTemplate(string $wabaId, string $token, array $template): array
    {
        return self::client($token)->post(self::graphUrl("{$wabaId}/message_templates"), $template)->throw()->json() ?: [];
    }

    /**
     * Upload a sample file (Resumable Upload API, with the app's own token) and return its handle: a template with a
     * document header can't be submitted without an example document for Meta's reviewers.
     */
    public static function uploadSampleFile(string $contents, string $filename, string $mime = 'application/pdf'): string
    {
        $appId = config('services.meta.app_id');
        $appToken = $appId . '|' . config('services.meta.app_secret');

        $sessionId = Http::acceptJson()->timeout(20)
            ->post(self::graphUrl("{$appId}/uploads") . '?' . http_build_query([
                'file_name' => $filename, 'file_length' => strlen($contents), 'file_type' => $mime, 'access_token' => $appToken,
            ]))
            ->throw()
            ->json('id');
        if (!$sessionId) throw new RuntimeException('Meta did not start an upload session for the sample file.');

        $handle = Http::acceptJson()->timeout(60)
            ->withHeaders(['Authorization' => 'OAuth ' . $appToken, 'file_offset' => '0'])
            ->withBody($contents, $mime)
            ->post(self::graphUrl($sessionId))
            ->throw()
            ->json('h');
        if (!$handle) throw new RuntimeException('Meta did not return a file handle for the sample file.');

        return $handle;
    }

    /**
     * WhatsApp W2: upload a file to the store's number; returns the media id (valid 30 days, usable only by this number),
     * so the invoice is never put on a public link for Meta to fetch.
     */
    public static function uploadMedia(string $phoneNumberId, string $token, string $contents, string $filename, string $mime = 'application/pdf'): string
    {
        $id = Http::withToken($token)->acceptJson()->timeout(60)
            ->attach('file', $contents, $filename, ['Content-Type' => $mime])
            ->post(self::graphUrl("{$phoneNumberId}/media"), ['messaging_product' => 'whatsapp', 'type' => $mime])
            ->throw()
            ->json('id');
        if (!$id) throw new RuntimeException('Meta accepted the file but returned no media id.');

        return (string) $id;
    }

    /**
     * WhatsApp W2: send an approved template; $document (['id' => media id, 'filename' => ...]) fills a document header.
     * Returns Meta's message id (wamid) - "accepted", the delivery status follows by webhook.
     */
    public static function sendTemplate(string $phoneNumberId, string $token, string $to, string $name, string $language,
        array $bodyParams, ?array $document = null): string
    {
        $components = [];
        if ($document) {
            $components[] = ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => $document]]];
        }
        if ($bodyParams) {
            $components[] = ['type' => 'body', 'parameters' => array_map(
                fn ($value) => ['type' => 'text', 'text' => (string) $value], array_values($bodyParams))];
        }

        $wamid = self::client($token)
            ->post(self::graphUrl("{$phoneNumberId}/messages"), [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $to,
                'type' => 'template',
                'template' => ['name' => $name, 'language' => ['code' => $language], 'components' => $components],
            ])
            ->throw()
            ->json('messages.0.id');
        if (!$wamid) throw new RuntimeException('Meta accepted the message but returned no message id.');

        return (string) $wamid;
    }

    /**
     * WhatsApp W2: a sending error (from the API or a delivery webhook) in words a shop owner can act on; Meta's own text
     * for the rest. https://developers.facebook.com/docs/whatsapp/cloud-api/support/error-codes
     */
    public static function explainSendError(?int $code, string $metaText): string
    {
        return match ($code) {
            190 => 'Meta no longer accepts this WhatsApp connection. Disconnect and connect WhatsApp again in Settings.',
            131026 => 'This number can\'t receive the message (it may not be on WhatsApp, or uses an old WhatsApp version).',
            131049 => 'Meta held back this message to keep the customer\'s experience good (limit on marketing messages per person). Try again later.',
            131050 => 'The customer has stopped marketing messages from your business.',
            131047 => 'More than 24 hours have passed since the customer\'s last reply.',
            131056 => 'Too many messages to this customer in a short time. Wait a minute and try again.',
            132000, 132001, 132005, 132007, 132012, 132015, 132016 => 'The WhatsApp template is not usable right now (' . $metaText . '). Check its status in Settings → WhatsApp.',
            131042 => 'Meta could not charge your WhatsApp Business account. Check the payment method in WhatsApp Manager.',
            368, 131031 => 'Meta has restricted this WhatsApp Business account. Check WhatsApp Manager.',
            130429, 131048 => 'Meta\'s sending limit was reached. Try again in a few minutes.',
            default => $metaText,
        };
    }

    /** Meta's error code of a failed call (e.g. 190 = the token is no longer valid), or null. */
    public static function errorCode(Throwable $e): ?int
    {
        $code = $e instanceof RequestException ? $e->response->json('error.code') : null;

        return is_numeric($code) ? (int) $code : null;
    }

    /**
     * The most helpful text Meta gave for a failed call (its user message first), for logs and for the shop owner.
     * Never the exception's own message for a network error: it contains the request URL, and the code exchange and the
     * sample upload carry the app secret in their query string.
     */
    public static function errorMessage(Throwable $e): string
    {
        if ($e instanceof RequestException) {
            $error = $e->response->json('error') ?: [];
            $text = $error['error_user_msg'] ?? $error['error_user_title'] ?? $error['message'] ?? null;
            if (is_string($text) && $text !== '') return $text;

            return 'Meta answered with HTTP ' . $e->response->status() . '.';
        }
        if ($e instanceof ConnectionException) return 'Could not reach Meta. Check the internet connection and try again.';
        if ($e instanceof RuntimeException) return $e->getMessage(); // our own messages (CloudApi, the connect steps)

        return 'Unexpected error (' . class_basename($e) . ').';
    }

    private static function client(string $token): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->asJson()->timeout(20);
    }
}
