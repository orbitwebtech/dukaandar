<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\SelectStoreController;
use App\Http\Controllers\Vendor\DashboardController;
use App\Http\Controllers\Vendor\CustomerController;
use App\Http\Controllers\Vendor\ProductController;
use App\Http\Controllers\Vendor\ProductExportController;
use App\Http\Controllers\Vendor\CategoryController;
use App\Http\Controllers\Vendor\OrderController;
use App\Http\Controllers\Vendor\OrderOfferPreviewController;
use App\Http\Controllers\Vendor\CouponController;
use App\Http\Controllers\Vendor\OfferController;
use App\Http\Controllers\Vendor\OfferReportController;
use App\Http\Controllers\Vendor\PurchaseController;
use App\Http\Controllers\Vendor\SettingController;
use App\Http\Controllers\Vendor\ReportController;
use App\Http\Controllers\Vendor\WhatsappConnectController;
use App\Http\Controllers\Vendor\WhatsappMessageController;
use App\Http\Controllers\WhatsappWebhookController;
use App\Http\Controllers\Org\ExpenseController as OrgExpenseController;
use App\Http\Controllers\Org\StoreController as OrgStoreController;
use App\Http\Controllers\Org\TeamController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\OrganizationController;
use App\Http\Controllers\PublicInvoiceController;
use App\Http\Controllers\PublicReviewController;
use App\Http\Controllers\Vendor\ReviewDraftController;

Route::get('/', function () {
    if (!auth()->check()) return redirect('/login');
    if (auth()->user()->isSuperAdmin()) return redirect('/admin/dashboard');
    return redirect('/select-store');
});

// Guest auth
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);
    Route::get('/invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
    Route::post('/invitations/{token}', [InvitationController::class, 'accept'])->name('invitations.accept');
});

// Email verification (accessible to guests so emailed link works pre-login)
Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');
Route::post('/email/verify/resend', [EmailVerificationController::class, 'resend'])
    ->middleware('throttle:3,1')
    ->name('verification.resend');

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/account/password', [AuthController::class, 'showChangePassword'])->name('password.edit');
    Route::post('/account/password', [AuthController::class, 'updatePassword'])->name('password.update');
});

// Public legal pages (Meta App Review / App settings -> Basic): plain Blade, so the text is in the HTML without
// JavaScript; open to everyone, logged in or not. The business details come from config/legal.php (.env).
Route::view('/privacy-policy', 'legal.privacy')->name('legal.privacy');
Route::view('/terms', 'legal.terms')->name('legal.terms');
Route::view('/data-deletion', 'legal.data-deletion')->name('legal.data-deletion');

// Public signed invoice URL — for sharing with customers via WhatsApp/SMS
Route::get('/i/{order}', [PublicInvoiceController::class, 'show'])
    ->middleware('signed')
    ->name('public.invoice');

// Review suggestion (2026-12-16): the page the review request links to (copy the suggested review, open the shop's
// Google review link). Public - the long random token is the key; rate-limited.
Route::get('/r/{token}', [PublicReviewController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware('throttle:60,1')
    ->name('public.review');

// WhatsApp W2: Meta's webhook for every connected store - public by necessity; POST is authenticated by Meta's
// X-Hub-Signature-256 header (not a session), GET by the verify token. Exempt from CSRF in bootstrap/app.php.
Route::get('/webhooks/whatsapp', [WhatsappWebhookController::class, 'verify'])->name('webhooks.whatsapp.verify');
Route::post('/webhooks/whatsapp', [WhatsappWebhookController::class, 'handle'])->name('webhooks.whatsapp');

// Authenticated, non-admin
Route::middleware(['auth', 'verified', 'system_role:member'])->group(function () {
    Route::get('/select-store', [SelectStoreController::class, 'index'])->name('select-store');

    // Org-level (owner / manager surface)
    Route::prefix('org')->name('org.')->group(function () {
        Route::get('/stores', [OrgStoreController::class, 'index'])->name('stores.index');
        Route::get('/stores/create', [OrgStoreController::class, 'create'])->name('stores.create');
        Route::post('/stores', [OrgStoreController::class, 'store'])->name('stores.store');
        Route::get('/stores/{store}/edit', [OrgStoreController::class, 'edit'])
            ->scopeBindings()->name('stores.edit');
        Route::put('/stores/{store}', [OrgStoreController::class, 'update'])
            ->scopeBindings()->name('stores.update');

        Route::get('/team', [TeamController::class, 'index'])->name('team.index');
        Route::post('/team/members', [TeamController::class, 'storeMember'])->name('team.store');
        Route::put('/team/members/{member}', [TeamController::class, 'updateMember'])->name('team.update');
        Route::delete('/team/members/{member}', [TeamController::class, 'removeMember'])->name('team.remove');

        // Expenses
        Route::get('/expenses', [OrgExpenseController::class, 'index'])->name('expenses.index');
        Route::get('/expenses/create', [OrgExpenseController::class, 'create'])->name('expenses.create');
        Route::post('/expenses', [OrgExpenseController::class, 'store'])->name('expenses.store');
        Route::get('/expenses/{expense}/edit', [OrgExpenseController::class, 'edit'])->name('expenses.edit');
        Route::put('/expenses/{expense}', [OrgExpenseController::class, 'update'])->name('expenses.update');
        Route::delete('/expenses/{expense}', [OrgExpenseController::class, 'destroy'])->name('expenses.destroy');
    });
});

// Store-scoped routes
Route::prefix('store/{store}')->middleware(['auth', 'verified', 'system_role:member', 'store.access'])->scopeBindings()->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Customers
    Route::get('/customers', [CustomerController::class, 'index'])
        ->middleware('store.can:customers.read')->name('customers.index'); // F1
    Route::get('/customers-export', [CustomerController::class, 'export'])
        ->middleware('store.can:customers.read')->name('customers.export'); // F1
    Route::get('/customers/create', [CustomerController::class, 'create'])
        ->middleware('store.can:customers.create')->name('customers.create');
    Route::post('/customers', [CustomerController::class, 'store'])
        ->middleware('store.can:customers.create')->name('customers.store');
    Route::get('/customers/{customer}', [CustomerController::class, 'show'])
        ->middleware('store.can:customers.read')->name('customers.show'); // F1
    Route::get('/customers/{customer}/edit', [CustomerController::class, 'edit'])
        ->middleware('store.can:customers.update')->name('customers.edit');
    Route::put('/customers/{customer}', [CustomerController::class, 'update'])
        ->middleware('store.can:customers.update')->name('customers.update');
    Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])
        ->middleware('store.can:customers.delete')->name('customers.destroy');
    // Customers review NR-3: also customers.read - coupons.update alone let a role that can't see customers issue a
    // coupon to any customer of the store (and see their name in the confirmation)
    Route::post('/customers/{customer}/issue-coupon', [CustomerController::class, 'issueCoupon'])
        ->middleware(['store.can:coupons.update', 'store.can:customers.read'])->name('customers.issue-coupon');
    // WhatsApp W4: send an issued coupon from the store's connected number - the same permissions as issuing one
    Route::post('/customers/{customer}/coupons/{issuance}/whatsapp', [WhatsappMessageController::class, 'sendCoupon'])
        ->whereNumber('issuance')
        ->middleware(['store.can:coupons.update', 'store.can:customers.read'])->name('customers.whatsapp.coupon');
    Route::get('/customers/{customer}/label', [CustomerController::class, 'printLabel'])
        ->middleware('store.can:customers.read')->name('customers.label');
    Route::post('/customers/{customer}/toggle-reviewed', [CustomerController::class, 'toggleReviewed'])
        ->middleware('store.can:customers.update')->name('customers.toggle-reviewed');

    // Products
    Route::get('/products', [ProductController::class, 'index'])
        ->middleware('store.can:products.read')->name('products.index');
    Route::get('/products/import', [ProductController::class, 'showImport'])
        ->middleware('store.can:products.create')->name('products.import');
    Route::post('/products/import', [ProductController::class, 'bulkImport'])
        ->middleware('store.can:products.create')->name('products.import.run');
    Route::get('/products/sample-csv', [ProductController::class, 'sampleCsv'])
        ->middleware('store.can:products.create')->name('products.sample-csv');
    Route::get('/products/export', [ProductExportController::class, 'export']) // P6: before /products/{product}
        ->middleware(['store.can:products.read', 'store.can:products.create'])->name('products.export');
    Route::get('/products/lookup', [ProductController::class, 'lookup'])
        ->middleware('store.can:orders.create')->name('products.lookup');
    Route::get('/products/create', [ProductController::class, 'create'])
        ->middleware('store.can:products.create')->name('products.create');
    Route::post('/products', [ProductController::class, 'store'])
        ->middleware('store.can:products.create')->name('products.store');
    Route::get('/products/{product}', [ProductController::class, 'show'])->withTrashed() // archived products have a read-only page (P3)
        ->middleware('store.can:products.read')->name('products.show');
    Route::get('/products/{product}/edit', [ProductController::class, 'edit'])
        ->middleware('store.can:products.update')->name('products.edit');
    Route::put('/products/{product}', [ProductController::class, 'update'])
        ->middleware('store.can:products.update')->name('products.update');
    Route::post('/products/{product}/duplicate', [ProductController::class, 'duplicate'])
        ->middleware('store.can:products.create')->name('products.duplicate');
    Route::delete('/products/{product}', [ProductController::class, 'destroy']) // = archive (D4)
        ->middleware('store.can:products.delete')->name('products.destroy');
    Route::post('/products/{product}/restore', [ProductController::class, 'restore'])->withTrashed() // D5
        ->middleware('store.can:products.delete')->name('products.restore');
    Route::delete('/products/{product}/permanent', [ProductController::class, 'forceDestroy'])->withTrashed() // C4 / D9
        ->middleware('store.can:products.delete')->name('products.force-destroy');
    Route::post('/products/{product}/adjust-stock', [ProductController::class, 'adjustStock'])
        ->middleware('store.can:products.update')->name('products.adjust-stock');

    // Categories
    Route::get('/categories', [CategoryController::class, 'index'])
        ->middleware('store.can:categories.read')->name('categories.index');
    Route::post('/categories', [CategoryController::class, 'store'])
        ->middleware('store.can:categories.create')->name('categories.store');
    Route::put('/categories/{category}', [CategoryController::class, 'update'])
        ->middleware('store.can:categories.update')->name('categories.update');
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])
        ->middleware('store.can:categories.delete')->name('categories.destroy');

    // Orders
    Route::get('/orders', [OrderController::class, 'index'])
        ->middleware('store.can:orders.read')->name('orders.index'); // F1 (Orders audit H5)
    Route::get('/orders/create', [OrderController::class, 'create'])
        ->middleware('store.can:orders.create')->name('orders.create');
    Route::post('/orders', [OrderController::class, 'store'])
        ->middleware('store.can:orders.create')->name('orders.store');
    Route::get('/orders/{order}', [OrderController::class, 'show'])
        ->middleware('store.can:orders.read')->name('orders.show'); // F1 (Orders audit H5)
    Route::get('/orders/{order}/edit', [OrderController::class, 'edit'])
        ->middleware('store.can:orders.update')->name('orders.edit');
    Route::put('/orders/{order}', [OrderController::class, 'update'])
        ->middleware('store.can:orders.update')->name('orders.update');
    Route::patch('/orders/{order}/quick', [OrderController::class, 'quickUpdate'])
        ->middleware('store.can:orders.update')->name('orders.quick-update');
    Route::post('/orders/{order}/duplicate', [OrderController::class, 'duplicate'])
        ->middleware('store.can:orders.create')->name('orders.duplicate');
    Route::delete('/orders/{order}', [OrderController::class, 'destroy'])
        ->middleware('store.can:orders.delete')->name('orders.destroy');
    Route::post('/orders/{order}/send-invoice', [OrderController::class, 'sendInvoice'])
        ->middleware('store.can:orders.update')->name('orders.send-invoice');
    // WhatsApp W2: send the invoice PDF from the store's connected WhatsApp number
    Route::post('/orders/{order}/whatsapp/invoice', [WhatsappMessageController::class, 'sendInvoice'])
        ->middleware('store.can:orders.update')->name('orders.whatsapp.invoice');
    // WhatsApp W3: send the Google review request (same permission as "Mark as reviewed")
    Route::post('/orders/{order}/whatsapp/review', [WhatsappMessageController::class, 'sendReview'])
        ->middleware('store.can:customers.update')->name('orders.whatsapp.review');
    // Review suggestion (2026-12-16): suggest a review text / save the edited one (same permission as the review request)
    Route::post('/orders/{order}/review-draft/suggest', [ReviewDraftController::class, 'suggest'])
        ->middleware('store.can:customers.update')->name('orders.review-draft.suggest');
    Route::put('/orders/{order}/review-draft', [ReviewDraftController::class, 'update'])
        ->middleware('store.can:customers.update')->name('orders.review-draft.update');
    Route::get('/orders/{order}/invoice-pdf', [OrderController::class, 'invoicePdf'])
        ->middleware('store.can:orders.read')->name('orders.invoice-pdf'); // F1 (Orders audit H5)
    // Offers Phase 3: the order form's offers preview (read-only JSON) - a new order's needs orders.create, an edit's
    // orders.update (no POST /orders/{order} route exists, so /orders/offers-preview can't be taken for an order)
    Route::post('/orders/offers-preview', [OrderOfferPreviewController::class, 'forNewOrder'])
        ->middleware('store.can:orders.create')->name('orders.offers-preview');
    Route::post('/orders/{order}/offers-preview', [OrderOfferPreviewController::class, 'forOrder'])
        ->middleware('store.can:orders.update')->name('orders.offers-preview.edit');

    // Coupons
    Route::get('/coupons', [CouponController::class, 'index'])
        ->middleware('store.can:coupons.read')->name('coupons.index'); // F1
    Route::get('/coupons/create', [CouponController::class, 'create'])
        ->middleware('store.can:coupons.create')->name('coupons.create');
    Route::post('/coupons', [CouponController::class, 'store'])
        ->middleware('store.can:coupons.create')->name('coupons.store');
    Route::get('/coupons/{coupon}/edit', [CouponController::class, 'edit'])
        ->middleware('store.can:coupons.update')->name('coupons.edit');
    Route::put('/coupons/{coupon}', [CouponController::class, 'update'])
        ->middleware('store.can:coupons.update')->name('coupons.update');
    Route::delete('/coupons/{coupon}', [CouponController::class, 'destroy'])
        ->middleware('store.can:coupons.delete')->name('coupons.destroy');
    Route::post('/coupons/{coupon}/toggle', [CouponController::class, 'toggle'])
        ->middleware('store.can:coupons.update')->name('coupons.toggle');
    Route::post('/coupons/validate', [CouponController::class, 'validate'])
        ->middleware('store.can:orders.create')->name('coupons.validate');

    // Offers (Offers Phase 1: managed here; Phase 3: applied to orders - see the orders' offers preview above)
    Route::get('/offers', [OfferController::class, 'index'])
        ->middleware('store.can:offers.read')->name('offers.index');
    Route::get('/offers/create', [OfferController::class, 'create'])
        ->middleware('store.can:offers.create')->name('offers.create');
    Route::post('/offers', [OfferController::class, 'store'])
        ->middleware('store.can:offers.create')->name('offers.store');
    Route::get('/offers/{offer}/edit', [OfferController::class, 'edit'])
        ->middleware('store.can:offers.update')->name('offers.edit');
    Route::put('/offers/{offer}', [OfferController::class, 'update'])
        ->middleware('store.can:offers.update')->name('offers.update');
    Route::post('/offers/{offer}/toggle', [OfferController::class, 'toggle'])
        ->middleware('store.can:offers.update')->name('offers.toggle');
    Route::delete('/offers/{offer}', [OfferController::class, 'destroy'])
        ->middleware('store.can:offers.delete')->name('offers.destroy');

    // Purchases
    Route::get('/purchases', [PurchaseController::class, 'index'])
        ->middleware('store.can:purchases.read')->name('purchases.index');
    Route::get('/purchases/create', [PurchaseController::class, 'create'])
        ->middleware('store.can:purchases.create')->name('purchases.create');
    Route::post('/purchases', [PurchaseController::class, 'store'])
        ->middleware('store.can:purchases.create')->name('purchases.store');
    // Existing-product picker; permission (purchases.create OR purchases.update) is checked in the controller
    Route::get('/purchases/product-search', [PurchaseController::class, 'productSearch'])
        ->name('purchases.product-search');
    Route::get('/purchases/product-name-match', [PurchaseController::class, 'productNameMatch'])
        ->name('purchases.product-name-match');
    Route::get('/purchases/{purchase}', [PurchaseController::class, 'show'])
        ->middleware('store.can:purchases.read')->name('purchases.show');
    Route::get('/purchases/{purchase}/edit', [PurchaseController::class, 'edit'])
        ->middleware('store.can:purchases.update')->name('purchases.edit');
    Route::put('/purchases/{purchase}', [PurchaseController::class, 'update'])
        ->middleware('store.can:purchases.update')->name('purchases.update');
    Route::delete('/purchases/{purchase}', [PurchaseController::class, 'destroy'])
        ->middleware('store.can:purchases.delete')->name('purchases.destroy');

// Reports
    Route::get('/reports/inventory', [ReportController::class, 'inventory'])
        ->middleware('store.can:reports.read')->name('reports.inventory');
    Route::get('/reports/sales', [ReportController::class, 'sales'])
        ->middleware('store.can:reports.read')->name('reports.sales');
    Route::get('/reports/sales-persons', [ReportController::class, 'salesPersons'])
        ->middleware('store.can:reports.read')->name('reports.sales-persons');
    Route::get('/reports/profit-loss', [ReportController::class, 'profitLoss'])
        ->middleware('store.can:reports.read')->name('reports.profit-loss');
    Route::get('/reports/export/{type}', [ReportController::class, 'export'])
        ->middleware('store.can:reports.read')->name('reports.export');
    // Offers P6: the Offer Report, its CSV (before the orders page, so "export" is never read as an offer id) and one offer's orders
    Route::get('/reports/offers', [OfferReportController::class, 'index'])
        ->middleware('store.can:reports.read')->name('reports.offers');
    Route::get('/reports/offers/export', [OfferReportController::class, 'export'])
        ->middleware('store.can:reports.read')->name('reports.offers.export');
    Route::get('/reports/offers/{offerId}', [OfferReportController::class, 'orders'])
        ->whereNumber('offerId')->middleware('store.can:reports.read')->name('reports.offers.orders');

    // Settings
    Route::get('/settings', [SettingController::class, 'index'])
        ->middleware('store.can:settings.read')->name('settings.index');
    Route::post('/settings', [SettingController::class, 'update'])
        ->middleware('store.can:settings.update')->name('settings.update');
    Route::post('/settings/logo', [SettingController::class, 'uploadLogo'])
        ->middleware('store.can:settings.update')->name('settings.logo');

    // WhatsApp W1: connect the store's WhatsApp Business app number (Meta Embedded Signup, coexistence)
    Route::post('/settings/whatsapp/connect', [WhatsappConnectController::class, 'store'])
        ->middleware('store.can:settings.update')->name('settings.whatsapp.connect');
    Route::post('/settings/whatsapp/retry', [WhatsappConnectController::class, 'retry'])
        ->middleware('store.can:settings.update')->name('settings.whatsapp.retry');
    Route::post('/settings/whatsapp/templates/sync', [WhatsappConnectController::class, 'syncTemplates'])
        ->middleware('store.can:settings.update')->name('settings.whatsapp.templates.sync');
    Route::post('/settings/whatsapp/auto-send', [WhatsappConnectController::class, 'autoSend'])
        ->middleware('store.can:settings.update')->name('settings.whatsapp.auto-send');
    Route::delete('/settings/whatsapp', [WhatsappConnectController::class, 'destroy'])
        ->middleware('store.can:settings.update')->name('settings.whatsapp.disconnect');
});

// Super admin
Route::prefix('admin')->name('admin.')->middleware(['auth', 'system_role:super_admin'])->group(function () {
    Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');

    Route::get('/organizations', [OrganizationController::class, 'index'])->name('organizations');
    Route::get('/organizations/create', [OrganizationController::class, 'create'])->name('organizations.create');
    Route::post('/organizations', [OrganizationController::class, 'store'])->name('organizations.store');
    Route::get('/organizations/{organization}/edit', [OrganizationController::class, 'edit'])->name('organizations.edit');
    Route::put('/organizations/{organization}', [OrganizationController::class, 'update'])->name('organizations.update');
    Route::post('/organizations/{organization}/impersonate', [OrganizationController::class, 'impersonate'])->name('organizations.impersonate');
    Route::post('/organizations/{organization}/suspend', [OrganizationController::class, 'suspend'])->name('organizations.suspend');
    Route::post('/organizations/{organization}/activate', [OrganizationController::class, 'activate'])->name('organizations.activate');
    Route::post('/organizations/{organization}/record-payment', [OrganizationController::class, 'recordPayment'])->name('organizations.record-payment');
    Route::post('/organizations/{organization}/subscription-end', [OrganizationController::class, 'setSubscriptionEnd'])->name('organizations.subscription-end');
    Route::post('/organizations/{organization}/trial', [OrganizationController::class, 'setTrial'])->name('organizations.set-trial');

    Route::get('/analytics', [AdminDashboardController::class, 'analytics'])->name('analytics');
    Route::get('/plans', [AdminDashboardController::class, 'plans'])->name('plans');
});
