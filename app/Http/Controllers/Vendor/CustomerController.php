<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use App\Services\CouponService;
use App\Support\BusinessTime;
use App\Support\ProductCsvExport;
use App\Support\StoreLock;
use App\Support\WhatsappNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerController extends Controller
{
    /** The customers form's duplicate-number message (unchanged wording; H4 also uses it for a simultaneous save). */
    private const DUPLICATE_WHATSAPP = 'A customer with this WhatsApp number already exists.';

    /** CU-M4: customer list page size used when `per_page` is missing or invalid. */
    private const PER_PAGE_DEFAULT = 10;

    /** CU-M4: largest page size the list accepts (the list's largest "per page" choice); bigger values are capped. */
    private const PER_PAGE_MAX = 100;

    /** CU-M2: the customer list columns that can be sorted on (the table's sortable column keys). */
    private const SORTABLE = ['name', 'whatsapp', 'city', 'type', 'total_orders', 'total_spent', 'last_order_date'];

    /** CU-M2: sortable columns that may be blank - blanks are listed last in both directions. */
    private const SORTABLE_NULLABLE = ['city', 'last_order_date'];

    /** CU-M5: an open order - not finished yet. A customer with one in this store can't be deleted (option B). */
    private const OPEN_ORDER_STATUSES = ['draft', 'confirmed'];

    /** Phase A (FA-L1): the customer types - the only values of the list's type filter. */
    private const TYPES = ['new', 'regular', 'vip'];

    public function index(Request $request, Store $store)
    {
        $query = $store->customers();

        // Phase A (FA-L1): only text is a search / city, and only a customer type is a type - anything else (an array,
        // another value) is ignored, as if not given (an array search used to end in a server error)
        $search = $this->textFilter($request, 'search');
        $type = $request->input('type');
        $type = is_string($type) && in_array($type, self::TYPES, true) ? $type : null;
        $city = $this->textFilter($request, 'city');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('whatsapp', 'like', "%{$search}%")
                  ->orWhere('city', 'like', "%{$search}%");
            });
        }

        if ($type) $query->where('type', $type);
        if ($city) $query->where('city', $city);

        // CU-M5: what deleting each customer leaves behind, for the list's delete confirmation (informational only -
        // deleting is unchanged): their orders in this store, those still open (draft or confirmed), and their active
        // coupons (issued by this store, unused, not expired - "Active" on the profile). Counted in the same query.
        $query->withCount([
            'orders as orders_count' => fn ($q) => $q->where('store_id', $store->id),
            'orders as open_orders_count' => fn ($q) => $q->where('store_id', $store->id)->whereIn('status', self::OPEN_ORDER_STATUSES),
            'couponIssuances as active_coupons_count' => fn ($q) => $q->whereNull('used_at')->where('expires_at', '>', now())
                ->whereHas('coupon', fn ($c) => $c->where('store_id', $store->id)),
        ]);

        // CU-M2: sorted by the server across every customer (the table used to re-order only the rows on screen)
        $sort = $this->sorting($request);
        if (in_array($sort['sort'], self::SORTABLE_NULLABLE, true)) {
            $query->orderByRaw("customers.{$sort['sort']} is null"); // blanks last in both directions (column from the allow-list)
        }
        $query->orderBy("customers.{$sort['sort']}", $sort['direction'])
            ->orderBy('customers.id', $sort['direction']); // ties: every customer exactly once across the pages

        $customers = $query->paginate($this->perPage($request))->withQueryString();

        $cities = $store->customers()
            ->whereNotNull('city')
            ->where('city', '!=', '')
            ->distinct()
            ->pluck('city');

        return Inertia::render('Vendor/Customers/Index', [
            'customers' => $customers,
            // CU-M2: the sort is sent back only when it is one the list applies, so the table shows it and keeps it
            // FA-L1: only the filters applied (an ignored one is not sent back)
            'filters' => array_filter(['search' => $search, 'type' => $type, 'city' => $city], fn ($value) => $value !== null)
                + ($sort['requested'] ? ['sort' => $sort['sort'], 'direction' => $sort['direction']] : []),
            'cities' => $cities,
        ]);
    }

    /** Phase A (FA-L1): a text filter of the list (search, city) - the text given, or null when missing or not text. */
    private function textFilter(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : null;
    }

    /**
     * CU-M2: the list order from `sort` + `direction`. Only the table's sortable columns are accepted; anything else
     * (another column, an array, nothing) gives the usual order - newest first. A direction other than "desc" is
     * ascending. `requested` tells whether a valid sort was asked for.
     *
     * @return array{sort: string, direction: string, requested: bool}
     */
    private function sorting(Request $request): array
    {
        $sort = $request->input('sort');
        if (!is_string($sort) || !in_array($sort, self::SORTABLE, true)) {
            return ['sort' => 'created_at', 'direction' => 'desc', 'requested' => false];
        }

        return ['sort' => $sort, 'direction' => $request->input('direction') === 'desc' ? 'desc' : 'asc', 'requested' => true];
    }

    /**
     * CU-M4: page size from the `per_page` query parameter, the same rule as the Admin Organizations list
     * (OrganizationController::perPage). Only a whole number of 1 or more is accepted; anything else (missing, empty,
     * zero, negative, decimal, text, an array) uses the default - it used to end in a server error - and large values
     * are capped.
     */
    private function perPage(Request $request): int
    {
        $perPage = filter_var($request->input('per_page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $perPage === false ? self::PER_PAGE_DEFAULT : min($perPage, self::PER_PAGE_MAX);
    }

    public function create(Store $store)
    {
        return Inertia::render('Vendor/Customers/Form', ['today' => BusinessTime::today()]);
    }

    /**
     * The customers form's rules - add and edit alike (Phase A: one copy instead of two).
     *  - FA-L2: size preferences are a list of the form's sizes (Customer::SIZES), each once - at most all 6;
     *  - FA-L3: birthdate / anniversary are a real 'Y-m-d' day from 1900-01-01 to the shop's today (BusinessTime, IST - the
     *    app's own "today" is UTC, still yesterday from 00:00 to 05:30 IST);
     *  - CU-L4: notes up to Customer::NOTES_MAX_LENGTH characters (the column is TEXT: a longer note was a database error).
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>} the rules and their messages
     */
    private function customerRules(): array
    {
        $today = BusinessTime::today();
        $date = ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:' . Customer::EARLIEST_DATE, 'before_or_equal:' . $today];

        $rules = [
            'name' => 'required|string|max:255',
            'whatsapp' => 'required|string|max:20',
            'city' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:1000',
            'birthdate' => $date,
            'anniversary' => $date,
            'size_pref' => ['nullable', 'list', 'max:' . count(Customer::SIZES)],
            'size_pref.*' => ['bail', 'string', 'distinct', Rule::in(Customer::SIZES)],
            'notes' => 'nullable|string|max:' . Customer::NOTES_MAX_LENGTH,
        ];

        $messages = [];
        foreach (['birthdate' => 'birthdate', 'anniversary' => 'anniversary'] as $field => $label) {
            $messages["{$field}.date_format"] = "Enter the {$label} as a valid date.";
            $messages["{$field}.after_or_equal"] = "The {$label} can't be before 1 January 1900.";
            $messages["{$field}.before_or_equal"] = "The {$label} can't be in the future.";
        }
        $messages['size_pref.list'] = 'Choose sizes from the list.';
        $messages['size_pref.max'] = 'Choose sizes from the list.';
        $messages['size_pref.*'] = 'Choose sizes from the list, each once.';
        $messages['notes.max'] = 'Notes can be at most ' . number_format(Customer::NOTES_MAX_LENGTH) . ' characters.';

        return [$rules, $messages];
    }

    public function store(Request $request, Store $store)
    {
        $validated = $request->validate(...$this->customerRules());

        $validated['whatsapp'] = Customer::normalizeWhatsapp($validated['whatsapp']);

        // H4: "+" and 8-15 digits once normalised (a value with no digits used to be saved as an empty number)
        if (!WhatsappNumber::isValid($validated['whatsapp'])) {
            return back()->withErrors(['whatsapp' => WhatsappNumber::INVALID]);
        }
        // NEW-1: "+" and 10 digits read as an old Indian number - the duplicate check would miss its +91 customer
        if (WhatsappNumber::lacksCountryCode($validated['whatsapp'])) {
            return back()->withErrors(['whatsapp' => WhatsappNumber::NEEDS_COUNTRY_CODE]);
        }

        // CU-H1: also a customer saved with a wrong form of this number before the fix
        if ($store->customers()->whereIn('whatsapp', Customer::whatsappLookupValues($validated['whatsapp']))->exists()) {
            return back()->withErrors(['whatsapp' => self::DUPLICATE_WHATSAPP]);
        }

        try {
            $store->customers()->create($validated);
        } catch (UniqueConstraintViolationException) {
            // H4: saved by a simultaneous request since the check above - the same answer, not a database error
            return back()->withErrors(['whatsapp' => self::DUPLICATE_WHATSAPP]);
        }

        // F1: without customers.read the customer list is closed to this user - back to a new customer form, with the confirmation
        return redirect()->route($request->user()->hasPermission($store, 'customers.read') ? 'customers.index' : 'customers.create')
            ->with('success', 'Customer added successfully.');
    }

    public function show(Store $store, Customer $customer)
    {
        // Orders audit C1: only this store's orders (an order of another store saved before C1 may point at this customer)
        $customer->load(['orders' => fn ($q) => $q->where('store_id', $store->id)->with('items.product:id,name')->orderBy('order_date', 'desc')]);

        $issuances = CouponIssuance::with('coupon:id,name,code,discount_type,discount_value,min_order_value')
            ->where('customer_id', $customer->id)
            ->whereHas('coupon', fn ($q) => $q->where('store_id', $store->id))
            ->orderByDesc('issued_at')
            ->get()
            ->map(fn ($i) => [
                'id' => $i->id,
                'coupon' => $i->coupon,
                'issued_at' => $i->issued_at,
                'expires_at' => $i->expires_at,
                'used_at' => $i->used_at,
                'used_order_id' => $i->used_order_id,
                'state' => $i->used_at
                    ? 'used'
                    : ($i->expires_at->isPast() ? 'expired' : 'active'),
            ]);

        $availableCoupons = Coupon::where('store_id', $store->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'discount_type', 'discount_value', 'min_order_value', 'valid_days']);

        return Inertia::render('Vendor/Customers/Show', [
            'customer' => $customer,
            'issuances' => $issuances,
            'availableCoupons' => $availableCoupons,
            // WhatsApp W4: null unless the store has connected WhatsApp (the page then keeps its wa.me button)
            'whatsapp' => \App\Services\WhatsApp\WhatsappSender::customerPanel($store, $customer),
        ]);
    }

    public function issueCoupon(Request $request, Store $store, Customer $customer, CouponService $coupons)
    {
        // Customers review NR-2: 'integer' - an array (coupon_id[]=...) passed 'exists' and Coupon::find() then returned a
        // Collection, a server error (500); it is now refused like any other invalid coupon
        $validated = $request->validate([
            'coupon_id' => ['bail', 'required', 'integer', Rule::exists('coupons', 'id')->where('store_id', $store->id)->where('active', true)],
        ]);

        $coupon = Coupon::find($validated['coupon_id']);

        // Customers review FA-L11: the "already has an active issuance" check and the issue are one transaction, behind a
        // row lock on the customer - two submissions at the same moment (two tabs, two staff) used to both pass the
        // check and issue the coupon twice. The order saves' automatic coupons are issued under the same customer lock,
        // so they are serialised with this too. 3 attempts, like the order transactions: a deadlock victim is rolled
        // back and run again from the start. A customer deleted since the page was opened gets 404, as when deleted
        // before.
        $issued = DB::transaction(function () use ($store, $customer, $coupon, $coupons) {
            if ($store->customers()->whereKey($customer->id)->lockForUpdate()->first(['id']) === null) {
                abort(404);
            }
            if ($coupons->customerHasActiveIssuance($customer, $coupon)) {
                return false;
            }
            // WhatsApp W5: sent from the connected number when the coupon switch is on (after the commit)
            \App\Services\WhatsApp\AutoSend::couponsIssued($store, $customer, [$coupons->issue($coupon, $customer)]);

            return true;
        }, 3);

        if (!$issued) {
            return back()->withErrors(['coupon_id' => 'This customer already has an active issuance for that coupon.']);
        }

        return back()->with('success', "Coupon {$coupon->code} issued to {$customer->name}.");
    }

    public function edit(Store $store, Customer $customer)
    {
        return Inertia::render('Vendor/Customers/Form', ['customer' => $customer, 'today' => BusinessTime::today()]);
    }

    public function update(Request $request, Store $store, Customer $customer)
    {
        $validated = $request->validate(...$this->customerRules());

        $sent = trim((string) $validated['whatsapp']);
        $validated['whatsapp'] = Customer::normalizeWhatsapp($sent);
        $stored = (string) $customer->whatsapp;

        // CU-H1: another customer already has this number, in any of its stored forms
        $takenByAnother = fn (): bool => $store->customers()
            ->whereIn('whatsapp', Customer::whatsappLookupValues($validated['whatsapp'])) // CU-H1: incl. wrong forms saved before the fix
            ->where('id', '!=', $customer->id)
            ->exists();

        // Customers review F1 / NR-1: the customer's OWN number, unchanged - sent exactly as stored, normalised to the
        // stored value, or to the stored value's normalised form (the edit form shows and sends that). An empty number
        // is never "unchanged". It never blocks editing the customer's other details:
        //  - F1: a number saved before CU-H1 that today's rule refuses (e.g. "+9123456789", an Indian 91234 56789 saved
        //    without +91) is not checked;
        //  - NR-1: no duplicate check - one person saved twice before CU-H1 in different forms ("+919876543210" and
        //    "+9109876543210") made BOTH customers uneditable;
        //  - the stored number is kept exactly as it is when its CU-H1 / FA-L6 correction would collide with another
        //    customer or is not a valid number; otherwise the correction is saved, as before (CU-H1).
        // A changed number is checked as before: valid (H4), and not another customer's in any form.
        $sameNumber = $stored !== '' && $validated['whatsapp'] !== ''
            && ($sent === $stored || $validated['whatsapp'] === $stored || $validated['whatsapp'] === Customer::normalizeWhatsapp($stored));

        if ($sameNumber) {
            if ($validated['whatsapp'] !== $stored && (!WhatsappNumber::isValid($validated['whatsapp']) || $takenByAnother())) {
                $validated['whatsapp'] = $stored;
            }
        } else {
            // H4: "+" and 8-15 digits once normalised
            if (!WhatsappNumber::isValid($validated['whatsapp'])) {
                return back()->withErrors(['whatsapp' => WhatsappNumber::INVALID]);
            }
            // NEW-1: a changed number only - the customer's own unchanged old number is kept above (F1 / NR-1)
            if (WhatsappNumber::lacksCountryCode($validated['whatsapp'])) {
                return back()->withErrors(['whatsapp' => WhatsappNumber::NEEDS_COUNTRY_CODE]);
            }
            if ($takenByAnother()) {
                return back()->withErrors(['whatsapp' => self::DUPLICATE_WHATSAPP]);
            }
        }

        try {
            $customer->update($validated);
        } catch (UniqueConstraintViolationException) {
            // H4: saved by a simultaneous request since the check above - the same answer, not a database error
            return back()->withErrors(['whatsapp' => self::DUPLICATE_WHATSAPP]);
        }

        return redirect()->route('customers.index')->with('success', 'Customer updated successfully.');
    }

    public function destroy(Store $store, Customer $customer)
    {
        // CU-M5 option B (approved 2026-12-07): a customer with an open order (Draft or Confirmed) in this store can't be
        // deleted - refused here, whatever the page shows, with nothing written. One transaction, locks in this order:
        //  1. the store's order lock - the first lock of every order create / duplicate (Store Lock A2; the store row
        //     when its lock row is missing, as there) - so an order being created for this customer is waited for;
        //  2. this customer's orders in this store, under a row lock (any status), so an order being edited or re-opened
        //     at the same moment is waited for and its committed status is the one counted;
        //  3. the soft delete (unchanged), only when none is open.
        // Orders before the customer row: an order edit locks its order, then the customer (stats) - same direction.
        // R4 (approved 2026-12-08): 3 attempts, like the order transactions - a deadlock victim is rolled back and run
        // again from the start (the lock, a fresh look at the orders, the delete), never half-applied.
        $open = DB::transaction(function () use ($store, $customer) {
            StoreLock::tryHold($store, StoreLock::ORDER_NUMBERS) || Store::whereKey($store->id)->lockForUpdate()->first();

            $open = Order::where('store_id', $store->id)->where('customer_id', $customer->id)
                ->orderBy('id')->lockForUpdate()->get(['id', 'status'])
                ->whereIn('status', self::OPEN_ORDER_STATUSES)->count();

            if ($open === 0) {
                $customer->delete();
            }

            return $open;
        }, 3);

        if ($open > 0) {
            return back(302, [], route('customers.index'))->with('error', $this->openOrdersMessage($customer->name, $open));
        }

        return redirect()->route('customers.index')->with('success', 'Customer deleted.');
    }

    /** CU-M5 option B: why a customer with open orders can't be deleted (the list's delete dialog says the same). */
    private function openOrdersMessage(string $name, int $open): string
    {
        return $open === 1
            ? "{$name} can't be deleted because they have 1 open order (draft or confirmed). Deliver, cancel or delete it first: draft and confirmed orders must be resolved before a customer can be deleted."
            : "{$name} can't be deleted because they have {$open} open orders (draft or confirmed). Deliver, cancel or delete them first: draft and confirmed orders must be resolved before a customer can be deleted.";
    }

    /**
     * Customers review FA-L8 (Option A, approved 2026-12-10): SETS the review status the page asks for instead of
     * toggling it - a double-click, a second tab or a page opened before someone else marked the customer used to clear
     * the mark. `reviewed` true marks (an existing review date is kept), false clears; repeating a request changes
     * nothing. A request without `reviewed` (a page loaded before this change) marks - it never clears.
     */
    public function toggleReviewed(Request $request, Store $store, Customer $customer)
    {
        $reviewed = $request->validate(['reviewed' => ['sometimes', 'boolean']])['reviewed'] ?? true;
        $reviewed = filter_var($reviewed, FILTER_VALIDATE_BOOLEAN);

        if ($reviewed === ($customer->reviewed_at !== null)) {
            return back()->with('success', $reviewed
                ? "{$customer->name} is already marked as reviewed."
                : "{$customer->name} is not marked as reviewed."
            );
        }

        $customer->reviewed_at = $reviewed ? now() : null;
        $customer->save();

        return back()->with('success', $reviewed
            ? "Marked {$customer->name} as reviewed."
            : "Cleared review status for {$customer->name}."
        );
    }

    public function printLabel(Store $store, Customer $customer)
    {
        return response()->view('customers.label', [
            'customer' => $customer,
            'store' => $store,
        ]);
    }

    public function export(Store $store): StreamedResponse
    {
        $customers = $store->customers()->orderBy('name')->get();

        return response()->streamDownload(function () use ($customers) {
            $handle = fopen('php://output', 'w');
            // CU-M3: the Products export's rules (ProductCsvExport) - the UTF-8 BOM, so spreadsheets read Gujarati /
            // Hindi names, and formula protection on the text cells (name, WhatsApp, city): a leading apostrophe when
            // one starts with = + - @ tab or carriage return. Every WhatsApp number starts with "+", so it stays text
            // (no formula, no 9.19877E+11). Numbers and dates are never changed.
            fwrite($handle, ProductCsvExport::BOM);
            $this->csvLine($handle, ['Name', 'WhatsApp', 'City', 'Birthdate', 'Anniversary', 'Type', 'Total Orders', 'Total Spent', 'Last Order', 'Added On']);

            foreach ($customers as $c) {
                $this->csvLine($handle, [
                    ProductCsvExport::protect((string) $c->name),
                    ProductCsvExport::protect((string) $c->whatsapp),
                    ProductCsvExport::protect((string) $c->city),
                    $c->birthdate?->format('Y-m-d'),
                    $c->anniversary?->format('Y-m-d'),
                    $c->type,
                    $c->total_orders, $c->total_spent,
                    $c->last_order_date?->format('Y-m-d'),
                    $c->created_at->format('Y-m-d'),
                ]);
            }

            fclose($handle);
        }, 'customers-' . BusinessTime::today() . '.csv');
    }

    /**
     * CU-M3: one CSV line as RFC 4180 (a quote inside a cell is doubled, no escape character) - what spreadsheets read,
     * so a name with a backslash before a quote comes out exactly.
     */
    private function csvLine($handle, array $cells): void
    {
        fputcsv($handle, $cells, ',', '"', '');
    }
}
