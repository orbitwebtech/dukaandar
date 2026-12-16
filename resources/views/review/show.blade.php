{{-- Review suggestion (2026-12-16): the page a customer opens from the review request - copy the suggested review, then
     post it on the shop's Google review page. Plain Blade (fast on a phone, no login). --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $available ? 'Review ' . $shop : 'Link not available' }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css'])
</head>
<body class="font-sans antialiased bg-gradient-to-br from-amber-50 via-white to-emerald-50 text-gray-700">
    <main class="mx-auto max-w-lg px-4 py-10 sm:py-16">
        @if ($available)
            <div class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm sm:p-8">
                <p class="text-3xl" aria-hidden="true">⭐</p>
                <h1 class="mt-2 text-xl font-bold text-gray-900">Thank you for shopping at {{ $shop }}!</h1>
                <p class="mt-2 text-sm text-gray-600">
                    Would you share your experience on Google? Here is a short review to help you start.
                    <strong class="font-semibold text-gray-800">Change it to describe your own experience</strong> before you post it.
                </p>

                <label for="review-text" class="mt-5 block text-xs font-medium uppercase tracking-wider text-gray-400">Your review</label>
                <textarea id="review-text" rows="6" maxlength="{{ \App\Models\ReviewDraft::MAX_LENGTH }}"
                    class="mt-1.5 w-full rounded-lg border border-gray-300 p-3 text-sm leading-relaxed text-gray-800 focus:border-emerald-500 focus:outline-none focus:ring-2 focus:ring-emerald-200">{{ $text }}</textarea>

                <div class="mt-4 flex flex-col gap-2">
                    <a id="copy-open" href="{{ $googleLink }}" target="_blank" rel="noopener noreferrer"
                        class="inline-flex items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-3 text-sm font-semibold text-white hover:bg-emerald-700 transition">
                        Copy &amp; open Google Reviews
                    </a>
                    <button id="copy" type="button"
                        class="inline-flex items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 py-3 text-sm font-medium text-gray-700 hover:bg-gray-50 transition">
                        Copy review
                    </button>
                </div>
                <p id="copied" class="mt-3 hidden text-center text-sm font-medium text-emerald-700" role="status">
                    Copied! On Google, tap the review box and paste it.
                </p>

                <ol class="mt-6 list-decimal space-y-1 pl-5 text-xs text-gray-500">
                    <li>Change the review above if you like.</li>
                    <li>Tap <span class="font-medium text-gray-700">Copy &amp; open Google Reviews</span>.</li>
                    <li>Choose your stars, then paste the review (long-press → Paste) and post it.</li>
                </ol>
            </div>
            <p class="mt-6 text-center text-xs text-gray-400">Sent to you by {{ $shop }}.</p>

            <script>
                (function () {
                    var box = document.getElementById('review-text');
                    var done = document.getElementById('copied');
                    function copy() {
                        var text = box.value;
                        var shown = function () { done.classList.remove('hidden'); };
                        if (navigator.clipboard && window.isSecureContext) {
                            navigator.clipboard.writeText(text).then(shown, function () { fallback(); });
                        } else {
                            fallback();
                        }
                        function fallback() {
                            box.focus();
                            box.select();
                            try { if (document.execCommand('copy')) shown(); } catch (e) {}
                        }
                    }
                    document.getElementById('copy').addEventListener('click', copy);
                    // copies, then the link opens Google's review page as usual
                    document.getElementById('copy-open').addEventListener('click', copy);
                })();
            </script>
        @else
            <div class="rounded-2xl border border-gray-200 bg-white p-6 text-center shadow-sm sm:p-8">
                <h1 class="text-lg font-semibold text-gray-900">This link is no longer available</h1>
                <p class="mt-2 text-sm text-gray-500">Thank you for visiting. Please contact the shop if you need help.</p>
            </div>
        @endif
    </main>
</body>
</html>
