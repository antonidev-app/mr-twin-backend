<?php

use App\Jobs\SyncAccurateCategoriesJob;
use App\Jobs\SyncAccurateCustomersJob;
use App\Jobs\SyncAccurateItemPricesJob;
use App\Jobs\SyncAccurateItemsJob;
use App\Jobs\SyncAccurateWarehousesJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Unpaid orders past their deadline are closed, which frees their stock.
Schedule::command('orders:expire')->everyMinute()->withoutOverlapping()->onOneServer();

// Categories first — items reference category_id, so keep synced_categories
// reasonably fresh before the (much larger, slower) item sync runs.
Schedule::job(new SyncAccurateCategoriesJob)->everyThirtyMinutes()->withoutOverlapping()->onOneServer();
Schedule::job(new SyncAccurateItemsJob)->everyThirtyMinutes()->withoutOverlapping()->onOneServer();

// Price tiers only exist in item/detail.do (one slow call per item), so they are
// pulled in the background, most important items first, instead of on page view.
Schedule::job(new SyncAccurateItemPricesJob)->everyThirtyMinutes()->withoutOverlapping()->onOneServer();

// Warehouses, then stock per active branch. Hourly: each branch costs a few
// hundred requests.
Schedule::job(new SyncAccurateWarehousesJob)->hourly()->withoutOverlapping()->onOneServer();

// Customers and their price category. Nightly: about 2,000 requests.
Schedule::job(new SyncAccurateCustomersJob)->dailyAt('01:00')->timezone('Asia/Makassar')->onOneServer();
