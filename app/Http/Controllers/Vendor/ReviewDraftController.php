<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\ReviewDraft;
use App\Models\Store;
use App\Services\Review\ReviewSuggester;
use App\Services\Review\ReviewWriterFailed;
use App\Services\WhatsApp\WhatsappSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Review suggestion (approved 2026-12-16): the order page's review box - "Suggest a review" / "Try another" write a new text
 * (Google Gemini, ReviewSuggester), and the shop's edited text is saved before a wa.me message opens (a connected store's Send saves it
 * itself: WhatsappMessageController::sendReview). Same permission as sending the review request (customers.update).
 * JSON answers: the page keeps the box open and what was typed.
 */
class ReviewDraftController extends Controller
{
    /**
     * Gemini writes the text (2026-12-16). When it can't (not set up, failed a moment ago, the shop's daily limit, or it
     * fails now) nothing is saved and the answer carries suggest_unavailable: the page disables the button with the reason.
     */
    public function suggest(Request $request, Store $store, Order $order, ReviewSuggester $suggester): JsonResponse
    {
        if ($refusal = ReviewDraft::refusal($store, $order)) return response()->json(['message' => $refusal], 422);

        $current = ReviewDraft::where('order_id', $order->id)->value('text');
        try {
            $text = $suggester->suggest($store, $order, $current);
        } catch (ReviewWriterFailed $e) {
            return response()->json(['message' => $e->getMessage(), 'suggest_unavailable' => true]
                // a failure just now: the page enables the button again when the pause is over
                + ($e->getPrevious() ? ['retry_after' => ReviewSuggester::PAUSE_SECONDS] : []), 422);
        }
        $draft = ReviewDraft::saveFor($store, $order, $text, $request->user());

        return response()->json($this->payload($store, $order, $draft));
    }

    public function update(Request $request, Store $store, Order $order): JsonResponse
    {
        $text = self::validatedText($request);
        if ($refusal = ReviewDraft::refusal($store, $order)) return response()->json(['message' => $refusal], 422);

        return response()->json($this->payload($store, $order, ReviewDraft::saveFor($store, $order, $text, $request->user())));
    }

    /** The text the shop sends (trimmed, at most ReviewDraft::MAX_LENGTH characters). */
    public static function validatedText(Request $request): string
    {
        $text = $request->validate([
            'review_text' => ['required', 'string', 'max:' . ReviewDraft::MAX_LENGTH],
        ], [
            'review_text.required' => 'Write the review first, or remove it.',
        ])['review_text'];

        return trim(str_replace("\r\n", "\n", $text));
    }

    /**
     * The draft and, for a connected store's box, the message the customer will get (TemplateCatalog::REVIEW_TEXT) with its
     * page link and "{{4}}" where the review goes - the page fills in the text as it is typed.
     */
    private function payload(Store $store, Order $order, ReviewDraft $draft): array
    {
        return $draft->summary() + ['preview' => WhatsappSender::reviewTextPreview($store, $order, $draft->url())];
    }
}
