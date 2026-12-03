<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\BusinessTime;
use App\Support\OfferReport;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Offers P6: the Offer Report (reports.read): the report, the orders page of one offer and the CSV. Read-only; the queries and
 * the rules are in App\Support\OfferReport. The other reports (ReportController) are not touched.
 */
class OfferReportController extends Controller
{
    public function __construct(private readonly OfferReport $report)
    {
    }

    public function index(Request $request, Store $store)
    {
        [$period, $start, $end] = $this->period($request);

        return Inertia::render('Vendor/Reports/Offers', [
            'summary' => $this->report->summary($store, $start, $end),
            'breakdown' => $this->report->breakdown($store, $start, $end),
            'rows' => $this->report->rows($store, $start, $end),
            'period' => $period,
            'dateRange' => ['from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d')],
        ]);
    }

    public function orders(Request $request, Store $store, string $offerId)
    {
        [$period, $start, $end] = $this->period($request);
        $page = $this->report->offerOrders($store, (int) $offerId, $start, $end);
        abort_if($page === null, 404);

        return Inertia::render('Vendor/Reports/OfferOrders', $page + [
            'period' => $period,
            'dateRange' => ['from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d')],
        ]);
    }

    public function export(Request $request, Store $store): StreamedResponse
    {
        [, $start, $end] = $this->period($request);
        $rows = OfferReport::csvRows($this->report->rows($store, $start, $end));

        return response()->streamDownload(function () use ($rows) {
            $handle = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($handle, $row, ',', '"', '');
            }
            fclose($handle);
        }, 'offers-' . BusinessTime::today() . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** [period, start, end]: the period asked for (this month by default), on the shop's calendar. */
    private function period(Request $request): array
    {
        $period = (string) $request->input('period', 'this_month');

        return [$period, ...OfferReport::range($period, $request)];
    }
}
