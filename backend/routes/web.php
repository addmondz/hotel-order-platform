<?php

use App\Http\Controllers\HotelPortalAccountController;
use App\Http\Controllers\HotelPortalController;
use App\Http\Controllers\OrderDeskController;
use App\Http\Controllers\PackingLinkController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PublicOrderController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StaffAuthController;
use App\Http\Controllers\TransactionController;
use Illuminate\Support\Facades\Route;

$spa = function () {
    $path = public_path('dist/index.html');
    abort_unless(is_file($path), 503, 'Build the Vue workspace with npm run build before opening the app.');

    // Served as a string (not a file response) so SecurityHeaders can hash its inline script for the CSP.
    return response((string) file_get_contents($path), 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-cache']);
};
foreach ([
    '/',
    '/customer',
    '/customer/catalog',
    '/customer/orders',
    '/customer/transactions',
    '/customer/cart',
    '/customer/account',
    '/customer/invoices',
    '/admin',
    '/admin/orders',
    '/admin/hotels',
    '/admin/products',
    '/admin/prices',
    '/admin/invoices',
    '/admin/more',
] as $path) {
    Route::get($path, $spa);
}
// Public order page from a share link (no sign-in). The id is random, not the order number.
Route::get('/o/{token}', fn () => $spa()->withHeaders(['X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer']))
    ->where('token', '[A-Za-z0-9]{8,16}')->middleware('throttle:60,1');
Route::redirect('/login', '/');
// Brand icons are generated into public/dist by the frontend build; browsers ask for them at the root.
foreach (['/favicon.ico' => 'favicon.ico', '/apple-touch-icon.png' => 'apple-touch-icon.png', '/apple-touch-icon-precomposed.png' => 'apple-touch-icon.png'] as $url => $file) {
    Route::get($url, function () use ($file) {
        $path = public_path('dist/'.$file);
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Cache-Control' => 'public, max-age=86400']);
    });
}

Route::prefix('api')->group(function () {
    Route::get('/csrf', [StaffAuthController::class, 'csrf']);
    Route::post('/login', [StaffAuthController::class, 'login']);
    Route::post('/portal/login', [StaffAuthController::class, 'hotelLogin']);

    // Public share link: read and tick packed items. Limited per IP.
    Route::get('/public/orders/{token}', [PublicOrderController::class, 'show'])->middleware('throttle:60,1');
    Route::post('/public/orders/{token}/items/{position}/pack', [PublicOrderController::class, 'pack'])->middleware('throttle:30,1');

    Route::middleware('auth')->group(function () {
        Route::get('/me', [StaffAuthController::class, 'me']);
        Route::get('/settings', [SettingsController::class, 'show']);
        Route::post('/logout', [StaffAuthController::class, 'logout']);
    });

    Route::middleware(['auth', 'account.role:hotel'])->prefix('portal')->group(function () {
        Route::get('/catalog', [HotelPortalController::class, 'catalog']);
        Route::get('/orders', [HotelPortalController::class, 'index']);
        Route::post('/orders', [HotelPortalController::class, 'store']);
        Route::get('/orders/{id}', [HotelPortalController::class, 'show'])->whereNumber('id');
        Route::put('/orders/{id}', [HotelPortalController::class, 'update'])->whereNumber('id');
        Route::get('/transactions', [TransactionController::class, 'portal']);
        Route::get('/summary', [HotelPortalController::class, 'summary']);
        Route::get('/invoices', [HotelPortalController::class, 'invoices']);
        Route::get('/invoices/{id}', [HotelPortalController::class, 'invoice'])->whereNumber('id');
    });

    Route::middleware(['auth', 'account.role:staff'])->group(function () {
        Route::get('/customers', [OrderDeskController::class, 'listCustomers']);
        Route::post('/customers', [OrderDeskController::class, 'createCustomer']);
        Route::get('/customers/username-suggestion', [OrderDeskController::class, 'suggestUsername']);
        Route::put('/customers/{id}', [OrderDeskController::class, 'updateCustomer'])->whereNumber('id');
        Route::get('/customers/{id}/portal-account', [HotelPortalAccountController::class, 'show'])->whereNumber('id');
        Route::put('/customers/{id}/portal-account', [HotelPortalAccountController::class, 'save'])->whereNumber('id');
        Route::get('/customers/{id}/transactions', [TransactionController::class, 'staff'])->whereNumber('id');

        Route::get('/products', [OrderDeskController::class, 'listProducts']);
        Route::post('/products', [OrderDeskController::class, 'createProduct']);
        Route::put('/products/{id}', [OrderDeskController::class, 'updateProduct'])->whereNumber('id');

        Route::get('/prices', [OrderDeskController::class, 'listPrices']);
        Route::put('/prices', [OrderDeskController::class, 'savePrice']);
        Route::delete('/prices', [OrderDeskController::class, 'deletePrice']);

        Route::put('/settings', [SettingsController::class, 'update']);

        Route::get('/orders', [OrderDeskController::class, 'listOrders']);
        Route::get('/orders/summary', [OrderDeskController::class, 'orderSummary']);
        Route::post('/orders', [OrderDeskController::class, 'createOrder']);
        Route::get('/orders/{id}', [OrderDeskController::class, 'showOrder'])->whereNumber('id');
        Route::put('/orders/{id}', [OrderDeskController::class, 'updateOrder'])->whereNumber('id');
        Route::get('/orders/{id}/history', [OrderDeskController::class, 'orderHistory'])->whereNumber('id');
        Route::get('/orders/{id}/packing-link', [PackingLinkController::class, 'show'])->whereNumber('id');
        Route::post('/orders/{id}/packing-link', [PackingLinkController::class, 'store'])->whereNumber('id');
        Route::delete('/orders/{id}/packing-link', [PackingLinkController::class, 'destroy'])->whereNumber('id');
        Route::post('/orders/{id}/invoice', [OrderDeskController::class, 'invoiceOrder'])->whereNumber('id');
        Route::post('/orders/{id}/cancel', [OrderDeskController::class, 'cancelOrder'])->whereNumber('id');
        Route::post('/orders/{id}/ship', [OrderDeskController::class, 'shipOrder'])->whereNumber('id');
        Route::post('/orders/{id}/refund', [OrderDeskController::class, 'refundOrder'])->whereNumber('id');
        Route::post('/orders/{id}/void', [OrderDeskController::class, 'voidInvoice'])->whereNumber('id');
        Route::get('/orders/{id}/payments', [PaymentController::class, 'index'])->whereNumber('id');
        Route::post('/orders/{id}/payments', [PaymentController::class, 'store'])->whereNumber('id');
        Route::post('/orders/{id}/payments/{payment}/void', [PaymentController::class, 'void'])->whereNumber('id');
        Route::get('/orders/{id}/payments/{payment}/receipt', [PaymentController::class, 'receipt'])
            ->whereNumber(['id', 'payment'])->name('invoice-payments.receipt');
    });
});
