<?php

use App\Http\Controllers\Accurate\AccurateConnectionController;
use App\Http\Controllers\Admin\AccurateCustomerController as AdminAccurateCustomerController;
use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Admin\CategorySuggestionController as AdminCategorySuggestionController;
use App\Http\Controllers\Admin\BannerController as AdminBannerController;
use App\Http\Controllers\Admin\BranchController as AdminBranchController;
use App\Http\Controllers\Admin\BrandController as AdminBrandController;
use App\Http\Controllers\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\OrderReturnController as AdminOrderReturnController;
use App\Http\Controllers\Admin\PriceCategoryController as AdminPriceCategoryController;
use App\Http\Controllers\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Admin\ShippingZoneController as AdminShippingZoneController;
use App\Http\Controllers\Admin\SyncController as AdminSyncController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Auth\CustomerActivationController;
use App\Http\Controllers\Auth\CustomerAuthController;
use App\Http\Controllers\Auth\CustomerPasswordController;
use App\Http\Controllers\Catalog\BannerController;
use App\Http\Controllers\Catalog\ProductController;
use App\Http\Controllers\Customer\AddressController;
use App\Http\Controllers\Customer\OrderController;
use App\Http\Controllers\Customer\OrderReturnController;
use App\Http\Controllers\Customer\ProfileController;
use App\Http\Controllers\Webhooks\MidtransWebhookController;
use Illuminate\Support\Facades\Route;

// Public catalog — read-only, no auth required. Wrapped in optional.customer
// (not customer/auth:sanctum) so a logged-in customer's Bearer token still
// resolves $request->user() for tier pricing, without blocking guests.
Route::prefix('catalog')->middleware('optional.customer')->group(function () {
    Route::get('products', [ProductController::class, 'index']);
    Route::get('products/{product}', [ProductController::class, 'show']);
    Route::get('products/{product}/related', [ProductController::class, 'related']);
    Route::get('categories', [ProductController::class, 'categories']);
    Route::get('banners', [BannerController::class, 'index']);
    Route::get('brands', [ProductController::class, 'brands']);
    Route::get('shipping-zones', [ProductController::class, 'shippingZones']);
    Route::get('branches', [ProductController::class, 'branches']);
});

// Public customer auth.
Route::prefix('auth')->group(function () {
    Route::post('register', [CustomerAuthController::class, 'register']);
    Route::post('login', [CustomerAuthController::class, 'login'])->middleware('throttle:login');

    Route::post('activation/code', [CustomerActivationController::class, 'requestCode'])
        ->middleware(['throttle:5,1,activation-code', 'throttle:30,60,activation-code-hour']);
    Route::post('activation', [CustomerActivationController::class, 'activate'])
        ->middleware('throttle:10,1,activation');

    Route::middleware('throttle:5,1')->group(function () {
        Route::post('forgot-password', [CustomerPasswordController::class, 'forgot']);
        Route::post('reset-password', [CustomerPasswordController::class, 'reset']);
    });
});

// Public payment gateway webhooks — verified by signature, not auth.
Route::post('webhooks/midtrans', MidtransWebhookController::class)->middleware('throttle:30,1');

// Customer-only — token must belong to a Customer, not an admin User.
Route::middleware(['auth:sanctum', 'customer'])->group(function () {
    Route::post('auth/logout', [CustomerAuthController::class, 'logout']);

    Route::prefix('me')->group(function () {
        Route::get('/', [ProfileController::class, 'show']);
        Route::put('/', [ProfileController::class, 'update']);
        Route::put('password', [ProfileController::class, 'password'])->middleware('throttle:5,1');
        Route::get('addresses', [AddressController::class, 'index']);
        Route::post('addresses', [AddressController::class, 'store']);
        Route::put('addresses/{address}', [AddressController::class, 'update']);
        Route::delete('addresses/{address}', [AddressController::class, 'destroy']);
    });

    Route::prefix('orders')->group(function () {
        Route::get('/', [OrderController::class, 'index']);
        Route::post('/', [OrderController::class, 'store']);
        Route::get('{order}', [OrderController::class, 'show']);
        Route::post('{order}/pay', [OrderController::class, 'pay']);
        Route::post('{order}/cancel', [OrderController::class, 'cancel']);
        Route::post('{order}/complete', [OrderController::class, 'complete']);
        Route::post('{order}/returns', [OrderReturnController::class, 'store'])->middleware('throttle:10,1');
    });
});

// Admin (mr-twin-backoffice) — token must belong to a User, not a Customer.
Route::prefix('admin')->group(function () {
    Route::post('login', [AdminAuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware(['auth:sanctum', 'admin'])->group(function () {
        Route::get('me', [AdminAuthController::class, 'me']);
        Route::post('logout', [AdminAuthController::class, 'logout']);

        // The only part branch staff reach, limited to their own branch.
        Route::middleware('own.branch')->group(function () {
            Route::prefix('orders')->group(function () {
                Route::get('/', [AdminOrderController::class, 'index']);
                Route::get('{order}', [AdminOrderController::class, 'show']);
                Route::patch('{order}', [AdminOrderController::class, 'update']);
                Route::put('{order}/accurate-recorded', [AdminOrderController::class, 'accurateRecorded']);
            });

            Route::prefix('returns')->group(function () {
                Route::get('/', [AdminOrderReturnController::class, 'index']);
                Route::get('{return}', [AdminOrderReturnController::class, 'show']);
                Route::patch('{return}', [AdminOrderReturnController::class, 'update']);
                Route::put('{return}/refund', [AdminOrderReturnController::class, 'refund']);
            });
        });

        // Everything else is for central admins. New admin routes belong here.
        Route::middleware('central')->group(function () {
            Route::get('dashboard', AdminDashboardController::class);

            Route::prefix('users')->group(function () {
                Route::get('/', [AdminUserController::class, 'index']);
                Route::post('/', [AdminUserController::class, 'store']);
                Route::get('{user}', [AdminUserController::class, 'show']);
                Route::put('{user}', [AdminUserController::class, 'update']);
                Route::delete('{user}', [AdminUserController::class, 'destroy']);
            });

            // connect/callback stay unauthenticated in routes/web.php — they're
            // full-page browser redirects that can't carry a Bearer token, and
            // the real gate is Accurate's own login. These three, which read or
            // change connection state, are the ones that actually need admin auth.
            Route::prefix('accurate')->group(function () {
                Route::get('databases', [AccurateConnectionController::class, 'listDatabases']);
                Route::post('databases/select', [AccurateConnectionController::class, 'selectDatabase']);
                Route::get('status', [AccurateConnectionController::class, 'status']);
            });

            Route::prefix('sync')->group(function () {
                Route::post('items', [AdminSyncController::class, 'syncItems']);
                Route::post('categories', [AdminSyncController::class, 'syncCategories']);
                Route::post('price-categories', [AdminSyncController::class, 'syncPriceCategories']);
                Route::post('customers', [AdminSyncController::class, 'syncCustomers']);
                Route::get('logs', [AdminSyncController::class, 'logs']);
                Route::get('status', [AdminSyncController::class, 'status']);
            });

            Route::get('price-categories', [AdminPriceCategoryController::class, 'index']);
            Route::get('categories/suggest', [AdminCategorySuggestionController::class, 'index']);

            Route::get('accurate-customers', [AdminAccurateCustomerController::class, 'index']);

            Route::prefix('customers')->group(function () {
                Route::get('/', [AdminCustomerController::class, 'index']);
                Route::get('{customer}', [AdminCustomerController::class, 'show']);
                Route::put('{customer}', [AdminCustomerController::class, 'update']);
            });

            Route::prefix('products')->group(function () {
                Route::get('/', [AdminProductController::class, 'index']);
                Route::get('{item}', [AdminProductController::class, 'show']);
                Route::put('{item}', [AdminProductController::class, 'update']);
                Route::post('{item}/ai-draft', [AdminProductController::class, 'aiDraft']);
                Route::post('{item}/images', [AdminProductController::class, 'uploadImage']);
                // Each suggestion call costs an OpenAI web-search run, so it's throttled harder.
                Route::post('{item}/image-suggestions', [AdminProductController::class, 'suggestImages'])
                    ->middleware('throttle:6,1');
                Route::post('{item}/images/import', [AdminProductController::class, 'importImage'])
                    ->middleware('throttle:30,1');
                Route::delete('{item}/images', [AdminProductController::class, 'deleteImage']);
            });

            Route::prefix('brands')->group(function () {
                Route::get('/', [AdminBrandController::class, 'index']);
                Route::get('names', [AdminBrandController::class, 'names']);
                // Throttled: saving may download a logo from a pasted link.
                Route::post('/', [AdminBrandController::class, 'store'])->middleware('throttle:30,1');
                Route::get('{brand}', [AdminBrandController::class, 'show'])->whereNumber('brand');
                // POST, not PUT: PHP only parses multipart bodies on POST.
                Route::post('{brand}', [AdminBrandController::class, 'update'])->whereNumber('brand')
                    ->middleware('throttle:30,1');
                Route::delete('{brand}', [AdminBrandController::class, 'destroy'])->whereNumber('brand');
            });

            Route::prefix('branches')->group(function () {
                Route::get('/', [AdminBranchController::class, 'index']);
                Route::post('sync', [AdminBranchController::class, 'sync'])->middleware('throttle:2,1');
                Route::get('price-branches', [AdminBranchController::class, 'priceBranches']);
                Route::get('{branch}', [AdminBranchController::class, 'show']);
                Route::put('{branch}', [AdminBranchController::class, 'update']);
            });

            Route::prefix('shipping-zones')->group(function () {
                Route::get('/', [AdminShippingZoneController::class, 'index']);
                Route::post('/', [AdminShippingZoneController::class, 'store']);
                Route::get('{zone}', [AdminShippingZoneController::class, 'show']);
                Route::put('{zone}', [AdminShippingZoneController::class, 'update']);
                Route::delete('{zone}', [AdminShippingZoneController::class, 'destroy']);
            });

            Route::prefix('banners')->group(function () {
                Route::get('/', [AdminBannerController::class, 'index']);
                Route::get('{banner}', [AdminBannerController::class, 'show']);
                Route::post('/', [AdminBannerController::class, 'store']);
                // PHP only parses multipart bodies on POST, so the client sends POST
                // with `_method=PUT`, which Laravel then routes as a PUT.
                Route::put('{banner}', [AdminBannerController::class, 'update']);
                Route::delete('{banner}', [AdminBannerController::class, 'destroy']);
            });
        });
    });
});
