<?php

namespace App\Services\WhatsApp;

use App\Models\Store;
use App\Models\WhatsappAccount;
use App\Models\WhatsappTemplate;
use App\Services\InvoicePdf;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WhatsApp W1: keeps a store's three templates (TemplateCatalog) in step with its WhatsApp Business account.
 * Meta is read first: a template that is already there (connected before, or submitted by an earlier attempt) only has
 * its status copied, so nothing is submitted twice. A missing one is submitted; one that can't be submitted is saved as
 * FAILED with Meta's reason and submitted again by the next Refresh. A failure never stops the other templates.
 */
class TemplateService
{
    /** @return int how many templates could not be submitted or read */
    public static function sync(Store $store, WhatsappAccount $account): int
    {
        try {
            $remote = collect(CloudApi::listTemplates($account->waba_id, $account->access_token))
                ->keyBy(fn ($t) => ($t['name'] ?? '') . '|' . ($t['language'] ?? ''));
        } catch (Throwable $e) {
            Log::warning('WhatsApp templates could not be read', ['store_id' => $store->id, 'error' => CloudApi::errorMessage($e)]);
            throw $e;
        }

        $failed = 0;
        $headerHandle = null;
        foreach (TemplateCatalog::all() as $purpose => $definition) {
            $found = $remote->get($definition['name'] . '|' . TemplateCatalog::LANGUAGE);
            if ($found) {
                self::save($store, $purpose, [
                    'status' => strtoupper((string) ($found['status'] ?? 'PENDING')),
                    'category' => $found['category'] ?? null,
                    'meta_template_id' => $found['id'] ?? null,
                    'rejected_reason' => strtoupper((string) ($found['status'] ?? '')) === 'REJECTED'
                        ? self::reason($found['rejected_reason'] ?? null) : null,
                ]);
                continue;
            }

            try {
                if ($definition['document_header'] && $headerHandle === null) {
                    @set_time_limit(120); // rendering + uploading the sample document is the slow part
                    $headerHandle = CloudApi::uploadSampleFile(InvoicePdf::sample($store), 'sample-invoice.pdf');
                }
                $created = CloudApi::createTemplate($account->waba_id, $account->access_token,
                    TemplateCatalog::payload($purpose, $definition['document_header'] ? $headerHandle : null));
                self::save($store, $purpose, [
                    'status' => strtoupper((string) ($created['status'] ?? 'PENDING')),
                    'category' => $created['category'] ?? $definition['category'],
                    'meta_template_id' => $created['id'] ?? null,
                    'rejected_reason' => null,
                ]);
            } catch (Throwable $e) {
                $failed++;
                Log::warning('WhatsApp template could not be submitted', [
                    'store_id' => $store->id, 'template' => $definition['name'], 'error' => CloudApi::errorMessage($e),
                ]);
                self::save($store, $purpose, [
                    'status' => WhatsappTemplate::STATUS_FAILED,
                    'category' => $definition['category'],
                    'meta_template_id' => null,
                    'rejected_reason' => mb_substr(CloudApi::errorMessage($e), 0, 500),
                ]);
            }
        }

        return $failed;
    }

    private static function save(Store $store, string $purpose, array $values): void
    {
        WhatsappTemplate::updateOrCreate(
            ['store_id' => $store->id, 'purpose' => $purpose, 'language' => TemplateCatalog::LANGUAGE],
            ['name' => TemplateCatalog::all()[$purpose]['name']] + $values,
        );
    }

    /** Meta reports "NONE" when it gives no reason. */
    private static function reason($reason): ?string
    {
        $reason = is_string($reason) ? trim($reason) : '';

        return $reason === '' || strtoupper($reason) === 'NONE' ? null : mb_substr($reason, 0, 500);
    }
}
