<?php

namespace Tests\Concerns;

use App\Models\Store;
use App\Models\WhatsappAccount;
use App\Models\WhatsappTemplate;
use App\Services\WhatsApp\TemplateCatalog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp tests: a fake of Meta's Graph API (no real request ever leaves a test - preventStrayRequests) and a connected
 * store. Answers are keyed "METHOD path" (path without the version); fakeMeta() again swaps the answers and starts counting
 * requests afresh (Http::fake() itself only adds a stub behind the first one).
 */
trait FakesWhatsappCloudApi
{
    protected const WABA = '1111';
    protected const PHONE = '2222';

    private array $metaAnswers = [];
    private bool $metaFaked = false;
    private int $recordedFrom = 0;

    protected function configureMeta(): void
    {
        config([
            'services.meta.app_id' => 'app-1',
            'services.meta.app_secret' => 'test-app-secret',
            'services.meta.config_id' => 'config-1',
            'services.meta.graph_version' => 'v27.0',
            'services.meta.webhook_verify_token' => 'verify-me',
            'services.meta.use_queue' => false,
        ]);
    }

    protected function fakeMeta(array $over = []): void
    {
        $this->metaAnswers = $over;
        $this->recordedFrom = $this->metaFaked ? count(Http::recorded()) : 0;
        if ($this->metaFaked) return;
        $this->metaFaked = true;

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $over = $this->metaAnswers;
            $path = preg_replace('#^/v27\.0/#', '', (string) parse_url($request->url(), PHP_URL_PATH));
            $key = $request->method() . ' ' . $path;
            if (array_key_exists($key, $over)) return is_callable($over[$key]) ? $over[$key]($request) : $over[$key];

            return match ($key) {
                'GET oauth/access_token' => Http::response(['access_token' => 'store-token-123']),
                'GET ' . self::WABA . '/phone_numbers' => Http::response(['data' => [['id' => self::PHONE, 'display_phone_number' => '+91 99999 00000']]]),
                'POST ' . self::WABA . '/subscribed_apps', 'DELETE ' . self::WABA . '/subscribed_apps' => Http::response(['success' => true]),
                'GET ' . self::PHONE => Http::response(['display_phone_number' => '+91 99999 00000', 'verified_name' => 'Ledger Store', 'status' => 'CONNECTED']),
                'POST ' . self::PHONE . '/smb_app_data' => Http::response(['request_id' => 'req-1']),
                'GET ' . self::WABA . '/message_templates' => Http::response(['data' => []]),
                'POST ' . self::WABA . '/message_templates' => Http::response(['id' => 'tpl-' . $request['name'], 'status' => 'PENDING', 'category' => $request['category']]),
                'POST app-1/uploads' => Http::response(['id' => 'upload:abc']),
                'POST upload:abc' => Http::response(['h' => 'sample-handle']),
                'POST ' . self::PHONE . '/media' => Http::response(['id' => 'media-1']),
                'POST ' . self::PHONE . '/messages' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.' . count(Http::recorded())]]]),
                default => Http::response(['error' => ['message' => "Unexpected request {$key}"]], 500),
            };
        });
    }

    /** The requests made since the last fakeMeta() to METHOD .../$path. */
    protected function sent(string $method, string $path): Collection
    {
        return collect(Http::recorded())->slice($this->recordedFrom)->filter(fn ($pair) => $pair[0]->method() === $method
            && str_ends_with((string) parse_url($pair[0]->url(), PHP_URL_PATH), '/' . $path))->map(fn ($pair) => $pair[0])->values();
    }

    protected function connectedAccount(Store $store, array $over = []): WhatsappAccount
    {
        return WhatsappAccount::create($over + ['store_id' => $store->id, 'waba_id' => self::WABA, 'phone_number_id' => self::PHONE,
            'display_phone_number' => '+91 99999 00000', 'access_token' => 'store-token-123', 'status' => 'connected',
            'is_coexistence' => true, 'connected_at' => now()]);
    }

    /** The store's three templates, each with the given status (APPROVED by default). */
    protected function templates(Store $store, array $statuses = []): void
    {
        foreach (TemplateCatalog::all() as $purpose => $definition) {
            WhatsappTemplate::updateOrCreate(['store_id' => $store->id, 'purpose' => $purpose, 'language' => TemplateCatalog::LANGUAGE],
                ['name' => $definition['name'], 'category' => $definition['category'], 'status' => $statuses[$purpose] ?? 'APPROVED']);
        }
    }
}
