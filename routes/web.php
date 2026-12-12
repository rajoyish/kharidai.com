<?php

use App\Enums\ProductType;
use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\BackupImportController;
use App\Http\Controllers\Admin\CatalogAuditLogController;
use App\Http\Controllers\Admin\CatalogEnrichmentController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ImportBatchController;
use App\Http\Controllers\Admin\MenuController;
use App\Http\Controllers\Admin\NewsletterController;
use App\Http\Controllers\Admin\NoticeController as AdminNoticeController;
use App\Http\Controllers\Admin\NotificationController as AdminNotificationController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\PageController as AdminPageController;
use App\Http\Controllers\Admin\PaymentMethodController;
use App\Http\Controllers\Admin\PostController as AdminPostController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ProductGuideController;
use App\Http\Controllers\Admin\ProductMergeController;
use App\Http\Controllers\Admin\ProductVariantController;
use App\Http\Controllers\Admin\ServiceEngagementController;
use App\Http\Controllers\Admin\ShippingController;
use App\Http\Controllers\Admin\SubscriptionController as AdminSubscriptionController;
use App\Http\Controllers\Admin\SupplierAutomationController;
use App\Http\Controllers\Admin\SupplierCatalogExportController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\Admin\SupplierOfferController;
use App\Http\Controllers\Admin\TermsPresetController;
use App\Http\Controllers\Admin\TitheController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VariantPricingController;
use App\Http\Controllers\Admin\WalletPurchaseController;
use App\Http\Controllers\Admin\WalletTopUpController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\GuideMediaController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\StorefrontController;
use App\Http\Controllers\User\AddressController;
use App\Http\Controllers\User\NoticeController as UserNoticeController;
use App\Http\Controllers\User\NotificationController as UserNotificationController;
use App\Http\Controllers\User\OrderController;
use App\Http\Controllers\User\ServiceController as UserServiceController;
use App\Http\Controllers\User\SubscriptionController as UserSubscriptionController;
use App\Services\Backups\BackupImporter;
use App\Services\Backups\BackupManager;
use Illuminate\Support\Facades\Route;

Route::get('auth/google', [GoogleController::class, 'redirect'])->name('google.redirect');
Route::get('auth/google/callback', [GoogleController::class, 'callback'])->name('google.callback');

Route::get('/', [StorefrontController::class, 'index'])->name('home');
Route::get('/digital-products', [StorefrontController::class, 'digitalProducts'])->name('digital-products.index');
Route::get('/physical-products', [StorefrontController::class, 'physicalProducts'])->name('physical-products.index');
Route::get('/services', [StorefrontController::class, 'services'])->name('services.index');
Route::get('/categories/{category}', [StorefrontController::class, 'category'])->name('categories.show');
Route::get('/products/{product}', [StorefrontController::class, 'show'])->name('products.show');

Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/{post}', [BlogController::class, 'show'])->name('blog.show');

Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');

/*
| Hands a guest a session and an XSRF-TOKEN cookie on demand.
|
| An edge-cached page is served with its Set-Cookie stripped, so a first-time
| visitor holds no CSRF token and their first write would be rejected with a 419.
| The client primes the token through here before any such request. Never
| cacheable: the whole point is the cookie it sets.
*/
Route::get('/csrf-cookie', fn () => response()->noContent())->name('csrf-cookie');

Route::middleware(['auth', 'verified', 'not-banned'])->group(function () {
    Route::get('cart', [CartController::class, 'index'])->name('cart.index');
    Route::post('cart', [CartController::class, 'add'])->name('cart.add');
    Route::put('cart/{cartItem}', [CartController::class, 'update'])->name('cart.update');
    Route::delete('cart/{cartItem}', [CartController::class, 'remove'])->name('cart.remove');

    Route::get('checkout', [CheckoutController::class, 'index'])->name('checkout.index');
    Route::post('checkout', [CheckoutController::class, 'process'])->name('checkout.process');
    Route::get('checkout/{order}/npr', [CheckoutController::class, 'nprPayment'])->name('checkout.npr');
    Route::post('checkout/{order}/npr', [CheckoutController::class, 'processNprPayment'])->name('checkout.npr.process');

    Route::get('orders', [OrderController::class, 'index'])->name('orders.index');

    /*
     * Images embedded in a delivery guide. Registered here rather than under
     * /admin because the buyer who paid for the guide has to load them too;
     * GuideMediaPolicy, not the URL, is what keeps everyone else out.
     */
    Route::get('guide-media/{guideMedia}', [GuideMediaController::class, 'show'])->name('guide-media.show');
    Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::get('subscriptions', [UserSubscriptionController::class, 'index'])->name('subscriptions.index');
    Route::put('subscriptions/{subscription}', [UserSubscriptionController::class, 'update'])->name('subscriptions.update');
    Route::get('account/services', [UserServiceController::class, 'index'])->name('account.services.index');
    Route::post('account/services/{serviceEngagement}/agree', [UserServiceController::class, 'agreeInvoice'])->name('account.services.agree');

    Route::get('account/addresses', [AddressController::class, 'index'])->name('account.addresses.index');
    Route::put('account/addresses/{address}', [AddressController::class, 'update'])->name('account.addresses.update');
    Route::patch('account/addresses/{address}/default', [AddressController::class, 'setDefault'])->name('account.addresses.default');
    Route::delete('account/addresses/{address}', [AddressController::class, 'destroy'])->name('account.addresses.destroy');
    Route::get('account/notices', [UserNoticeController::class, 'index'])->name('account.notices.index');
    Route::post('account/notices/{notice}/dismiss', [UserNoticeController::class, 'dismiss'])->name('account.notices.dismiss');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead'])->name('notifications.markAllAsRead');
    Route::post('/notifications/{id}/mark-read', [NotificationController::class, 'markAsRead'])->name('notifications.markAsRead');

    Route::prefix('user')->name('user.')->group(function () {
        Route::get('notifications', [UserNotificationController::class, 'index'])->name('notifications.index');
        Route::patch('notifications/mark-all-read', [UserNotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
        Route::delete('notifications', [UserNotificationController::class, 'destroyAll'])->name('notifications.destroy-all');
    });

    Route::post('/orders/{order}/messages', [OrderController::class, 'storeMessage'])->name('orders.messages.store');
    Route::post('/orders/{order}/ask-reupload-receipt', [OrderController::class, 'askForReceiptReupload'])->name('orders.ask-reupload-receipt');
});

Route::middleware(['auth', 'verified', 'not-banned', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::get('users/create', [UserController::class, 'create'])->name('users.create');
    Route::post('users', [UserController::class, 'store'])->name('users.store');
    Route::post('users/{user}/ban', [UserController::class, 'ban'])->name('users.ban');
    Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');

    /*
     * Registered before the resource routes so `newsletters/{newsletter}/send`
     * cannot be read as a `newsletters/{newsletter}` segment.
     */
    Route::post('newsletters/{newsletter}/send', [NewsletterController::class, 'send'])->name('newsletters.send');
    Route::post('newsletters/{newsletter}/duplicate', [NewsletterController::class, 'duplicate'])->name('newsletters.duplicate');
    Route::resource('newsletters', NewsletterController::class);

    Route::resource('notices', AdminNoticeController::class)->only(['index', 'store', 'update', 'destroy']);

    Route::get('services', [ServiceEngagementController::class, 'index'])->name('services.index');
    Route::get('services/create', [ServiceEngagementController::class, 'create'])->name('services.create');
    Route::post('services', [ServiceEngagementController::class, 'store'])->name('services.store');
    Route::get('services/{serviceEngagement}', [ServiceEngagementController::class, 'show'])->name('services.show');
    Route::patch('services/{serviceEngagement}/invoice', [ServiceEngagementController::class, 'saveInvoice'])->name('services.invoice.save');
    Route::post('services/{serviceEngagement}/contract', [ServiceEngagementController::class, 'signContract'])->name('services.contract.sign');
    Route::post('services/{serviceEngagement}/advance', [ServiceEngagementController::class, 'recordAdvance'])->name('services.advance.record');
    Route::post('services/{serviceEngagement}/measurement', [ServiceEngagementController::class, 'recordMeasurement'])->name('services.measurement.record');
    Route::post('services/{serviceEngagement}/negotiate', [ServiceEngagementController::class, 'negotiate'])->name('services.negotiate');
    Route::post('services/{serviceEngagement}/complete', [ServiceEngagementController::class, 'complete'])->name('services.complete');
    Route::patch('services/{serviceEngagement}/status', [ServiceEngagementController::class, 'updateStatus'])->name('services.status.update');
    Route::patch('services/{serviceEngagement}/status-override', [ServiceEngagementController::class, 'overrideStatus'])->name('services.status.override');
    Route::patch('services/{serviceEngagement}/client', [ServiceEngagementController::class, 'reassignClient'])->name('services.client.reassign');
    Route::patch('services/{serviceEngagement}/offline-financials', [ServiceEngagementController::class, 'saveOfflineFinancials'])->name('services.offline-financials.save');
    Route::patch('services/{serviceEngagement}/payment-status', [ServiceEngagementController::class, 'updatePaymentStatus'])->name('services.payment-status.update');
    Route::post('services/{serviceEngagement}/assign-order', [ServiceEngagementController::class, 'assignOrder'])->name('services.assign-order');
    Route::delete('services/{serviceEngagement}', [ServiceEngagementController::class, 'destroy'])->name('services.destroy');

    Route::resource('categories', CategoryController::class)->except(['create', 'show', 'edit']);

    Route::resource('pages', AdminPageController::class)->except(['show']);
    Route::patch('pages/{page}/toggle-nav', [AdminPageController::class, 'toggleNav'])->name('pages.toggle-nav');
    Route::patch('pages/{page}/toggle-footer', [AdminPageController::class, 'toggleFooter'])->name('pages.toggle-footer');

    // Registered before the resource so `menus/reorder` is not captured by `menus/{menu}`.
    Route::patch('menus/reorder', [MenuController::class, 'reorder'])->name('menus.reorder');
    Route::resource('menus', MenuController::class)->only(['index', 'store', 'update', 'destroy']);

    Route::resource('posts', AdminPostController::class)->except(['show']);

    Route::post('products/batch', [ProductController::class, 'batch'])->name('products.batch');
    Route::resource('products', ProductController::class)->except(['show']);
    Route::patch('products/{product}/toggle-stock', [ProductController::class, 'toggleStock'])->name('products.toggle-stock');
    Route::patch('products/{product}/toggle-visibility', [ProductController::class, 'toggleVisibility'])->name('products.toggle-visibility');
    Route::post('products/{product}/merge', ProductMergeController::class)->name('products.merge');
    Route::post('products/{product}/variants/quote', [VariantPricingController::class, 'quoteNew'])->name('products.variants.quote');
    Route::resource('products.variants', ProductVariantController::class)->except(['show']);

    // Reusable members-only terms, linked to many variants at once.
    Route::resource('terms-presets', TermsPresetController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::post('terms-presets/{terms_preset}/assign', [TermsPresetController::class, 'assign'])->name('terms-presets.assign');

    // Price calculator and price history for one variant.
    Route::scopeBindings()->group(function () {
        Route::get('products/{product}/variants/{variant}/pricing', [VariantPricingController::class, 'show'])->name('products.variants.pricing.show');
        Route::post('products/{product}/variants/{variant}/pricing/quote', [VariantPricingController::class, 'quote'])->name('products.variants.pricing.quote');
        Route::post('products/{product}/variants/{variant}/pricing', [VariantPricingController::class, 'apply'])->name('products.variants.pricing.apply');
        Route::patch('products/{product}/variants/{variant}/toggle-stock', [ProductVariantController::class, 'toggleStock'])->name('products.variants.toggle-stock');
        Route::patch('products/{product}/variants/{variant}/supplier', [VariantPricingController::class, 'assignSupplier'])->name('products.variants.supplier.update');

        // Each supplier's offer for the variant; the cheapest in stock is bought from unless one is pinned.
        Route::post('products/{product}/variants/{variant}/offers', [SupplierOfferController::class, 'store'])->name('products.variants.offers.store');
        Route::patch('products/{product}/variants/{variant}/offers/{supplierOffer}', [SupplierOfferController::class, 'update'])->name('products.variants.offers.update');
        Route::delete('products/{product}/variants/{variant}/offers/{supplierOffer}', [SupplierOfferController::class, 'destroy'])->name('products.variants.offers.destroy');
        Route::put('products/{product}/variants/{variant}/offers/{supplierOffer}/pin', [SupplierOfferController::class, 'pin'])->name('products.variants.offers.pin');
        Route::delete('products/{product}/variants/{variant}/pin', [SupplierOfferController::class, 'unpin'])->name('products.variants.offers.unpin');
    });

    // Suppliers and the prepaid wallet each holds: top-ups are cost lots,
    // purchases draw them down oldest first.
    Route::resource('suppliers', SupplierController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::patch('suppliers/{supplier}/automation', [SupplierAutomationController::class, 'update'])->name('suppliers.automation.update');
    Route::get('suppliers/{supplier}/automation/bot-username', [SupplierAutomationController::class, 'botUsername'])->name('suppliers.automation.bot-username');
    Route::post('suppliers/{supplier}/scan', [SupplierAutomationController::class, 'scanNow'])->name('suppliers.automation.scan');

    // Supplier catalogs waiting for review: uploaded JSON, scans, forwarded messages.
    Route::get('imports', [ImportBatchController::class, 'index'])->name('imports.index');
    Route::post('imports', [ImportBatchController::class, 'store'])->name('imports.store');
    Route::post('imports/check', [ImportBatchController::class, 'check'])->name('imports.check');
    Route::get('imports/categories', [ImportBatchController::class, 'categories'])->name('imports.categories');
    Route::post('imports/exports', [SupplierCatalogExportController::class, 'store'])->name('imports.exports.store');
    Route::get('imports/exports/{export}/download', [SupplierCatalogExportController::class, 'download'])->name('imports.exports.download');
    Route::post('imports/enrichments', [CatalogEnrichmentController::class, 'store'])->name('imports.enrichments.store');
    Route::post('imports/enrichments/review-waiting', [CatalogEnrichmentController::class, 'reviewWaiting'])->name('imports.enrichments.review-waiting');
    Route::get('imports/enrichments/{enrichment}/download', [CatalogEnrichmentController::class, 'download'])->name('imports.enrichments.download');
    Route::post('imports/enrichments/{enrichment}/batch', [CatalogEnrichmentController::class, 'createBatch'])->name('imports.enrichments.batch');
    Route::post('imports/enrichments/{enrichment}/dismiss', [CatalogEnrichmentController::class, 'dismiss'])->name('imports.enrichments.dismiss');
    Route::delete('imports/enrichments/{enrichment}', [CatalogEnrichmentController::class, 'destroy'])->name('imports.enrichments.destroy');
    Route::get('imports/{import}', [ImportBatchController::class, 'show'])->name('imports.show');
    Route::get('imports/{import}/download', [ImportBatchController::class, 'download'])->name('imports.download');
    Route::post('imports/{import}/apply', [ImportBatchController::class, 'apply'])->name('imports.apply');
    Route::post('imports/{import}/reject', [ImportBatchController::class, 'reject'])->name('imports.reject');
    Route::delete('imports/{import}', [ImportBatchController::class, 'destroy'])->name('imports.destroy');
    Route::patch('imports/{import}/items', [ImportBatchController::class, 'updateItems'])->name('imports.items.bulk-update');
    Route::patch('imports/{import}/items/{item}', [ImportBatchController::class, 'updateItem'])->scopeBindings()->name('imports.items.update');

    // Catalog changes made by automation and the admin bot.
    Route::get('catalog-audit', [CatalogAuditLogController::class, 'index'])->name('catalog-audit.index');
    Route::resource('suppliers.top-ups', WalletTopUpController::class)->only(['store', 'update', 'destroy'])->scoped()->parameters(['top-ups' => 'topUp']);
    Route::resource('suppliers.purchases', WalletPurchaseController::class)->only(['store', 'destroy'])->scoped();

    /*
     * Purchase-gated delivery guides. There is deliberately no show route:
     * a guide is only ever read on an order page the buyer has paid for.
     */
    Route::resource('products.guides', ProductGuideController::class)->except(['show']);

    Route::get('media', [MediaController::class, 'index'])->name('media.index');
    Route::post('media', [MediaController::class, 'store'])->name('media.store');
    Route::delete('media/{media}', [MediaController::class, 'destroy'])->name('media.destroy');

    // The private gallery behind the delivery guides. Same shape as the public
    // one above, but the files never become web-readable.
    Route::get('guide-media', [GuideMediaController::class, 'index'])->name('guide-media.index');
    Route::post('guide-media', [GuideMediaController::class, 'store'])->name('guide-media.store');
    Route::delete('guide-media/{guideMedia}', [GuideMediaController::class, 'destroy'])->name('guide-media.destroy');

    // `/admin/orders` is the digital list; the other types live under their own
    // segment, constrained so `orders/{order}` and `orders/deleted` still match.
    Route::get('orders/{productType?}', [AdminOrderController::class, 'index'])
        ->whereIn('productType', [ProductType::Physical->value, ProductType::Service->value])
        ->name('orders.index');
    // Before orders/{order}, which would otherwise read `deleted` as an order id.
    Route::get('orders/deleted', [AdminOrderController::class, 'deleted'])->name('orders.deleted');
    Route::get('orders/{order}', [AdminOrderController::class, 'show'])->name('orders.show')->withTrashed();
    Route::delete('orders/{order}', [AdminOrderController::class, 'destroy'])->name('orders.destroy');
    Route::patch('orders/{order}/restore', [AdminOrderController::class, 'restore'])->name('orders.restore')->withTrashed();
    Route::delete('orders/{order}/force', [AdminOrderController::class, 'forceDestroy'])->name('orders.force-destroy')->withTrashed();
    Route::patch('orders/{order}/status', [AdminOrderController::class, 'updateStatus'])->name('orders.status.update');
    Route::patch('orders/{order}/allow-reupload', [AdminOrderController::class, 'allowReceiptReupload'])->name('orders.allow-reupload');
    Route::patch('orders/{order}/shipment-status', [AdminOrderController::class, 'updateShipmentStatus'])->name('orders.shipment-status.update');
    Route::patch('orders/{order}/mark-balance-paid', [AdminOrderController::class, 'markBalancePaid'])->name('orders.mark-balance-paid');
    // POST rather than PUT: the receipt screenshot is a file upload.
    Route::post('orders/{order}/refund', [AdminOrderController::class, 'saveRefund'])->name('orders.refund.save');
    Route::delete('orders/{order}/refund', [AdminOrderController::class, 'destroyRefund'])->name('orders.refund.destroy');
    Route::patch('receipts/{paymentReceipt}/status', [AdminOrderController::class, 'updateReceiptStatus'])->name('receipts.status.update');
    Route::post('orders/{order}/credentials', [AdminOrderController::class, 'storeCredential'])->name('orders.credentials.store');
    Route::put('orders/{order}/credentials/{credential}', [AdminOrderController::class, 'updateCredential'])->name('orders.credentials.update');
    Route::delete('orders/{order}/credentials/{credential}', [AdminOrderController::class, 'destroyCredential'])->name('orders.credentials.destroy');
    Route::post('orders/{order}/messages', [AdminOrderController::class, 'storeMessage'])->name('orders.messages.store');

    Route::get('payment-methods', [PaymentMethodController::class, 'index'])->name('payment-methods.index');
    Route::patch('payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update'])->name('payment-methods.update');

    Route::get('shipping', [ShippingController::class, 'index'])->name('shipping.index');
    Route::post('shipping', [ShippingController::class, 'store'])->name('shipping.store');
    Route::put('shipping/{shippingZone}', [ShippingController::class, 'update'])->name('shipping.update');
    Route::delete('shipping/{shippingZone}', [ShippingController::class, 'destroy'])->name('shipping.destroy');

    Route::get('subscriptions', [AdminSubscriptionController::class, 'index'])->name('subscriptions.index');
    Route::get('tithes', [TitheController::class, 'index'])->name('tithes.index');
    Route::patch('tithes/{monthlyTithe}/toggle-status', [TitheController::class, 'toggleStatus'])->name('tithes.toggle-status');
    Route::patch('tithes/{monthlyTithe}/orders/{order}/toggle-status', [TitheController::class, 'toggleOrderStatus'])->name('tithes.orders.toggle-status');
    Route::patch('tithes/{monthlyTithe}/services/{serviceEngagement}/toggle-status', [TitheController::class, 'toggleServiceStatus'])->name('tithes.services.toggle-status');

    // Backups. Archives are addressed by kind and file name, both constrained
    // here and then looked up in the disk listing, never used as a path.
    Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
    Route::post('backups', [BackupController::class, 'store'])->name('backups.store');
    Route::post('backups/clean', [BackupController::class, 'clean'])->name('backups.clean');
    Route::get('backups/{type}/{fileName}/download', [BackupController::class, 'download'])
        ->where('fileName', BackupManager::FILE_NAME_PATTERN)
        ->name('backups.download');
    // Importing a backup into the local database. Local development only:
    // the controller answers 404 anywhere else.
    Route::post('backups/import/upload', [BackupImportController::class, 'upload'])->name('backups.import.upload');
    Route::post('backups/import/{source}/{fileName}', [BackupImportController::class, 'import'])
        ->whereIn('source', ['full', 'database', 'uploaded'])
        ->where('fileName', BackupImporter::UPLOAD_NAME_PATTERN)
        ->name('backups.import.run');
    Route::delete('backups/import/uploaded/{fileName}', [BackupImportController::class, 'destroyUpload'])
        ->where('fileName', BackupImporter::UPLOAD_NAME_PATTERN)
        ->name('backups.import.destroy-upload');
    Route::delete('backups/{type}/{fileName}', [BackupController::class, 'destroy'])
        ->where('fileName', BackupManager::FILE_NAME_PATTERN)
        ->name('backups.destroy');

    Route::get('notifications', [AdminNotificationController::class, 'index'])->name('notifications.index');
    Route::patch('notifications/mark-all-read', [AdminNotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
    Route::delete('notifications', [AdminNotificationController::class, 'destroyAll'])->name('notifications.destroy-all');
});

require __DIR__.'/settings.php';

if (app()->environment('testing')) {
    require __DIR__.'/testing.php';
}

/*
 * CMS static pages live at the root (`/privacy`, `/delivery`, ...), so this
 * catch-all is registered last and only matches slug-shaped single segments.
 * Slugs that would shadow a first-party route are rejected at write time via
 * Page::RESERVED_SLUGS.
 */
Route::get('/{page}', [PageController::class, 'show'])
    ->where('page', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('pages.show');
