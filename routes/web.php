<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\Dashboard\ChartController;
use App\Http\Controllers\api\SitemapController;
use App\Models\Store;
use App\Models\Logo;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

// API root landing page. It has no tenant connection, so it must not query
// tenant tables (the store logo lookup made it return 500), and it never
// shows an arbitrary store: a store is shown only when its operational ID
// (stores.legacy_store_id) is given. A registry failure never fails the page.
Route::get('/', function (Illuminate\Http\Request $request) {
    $storeId = $request->header('store-id') ?? $request->query('store_id');
    $store = null;

    if (is_string($storeId) && ctype_digit($storeId)) {
        try {
            $store = Store::on('central')
                ->where('legacy_store_id', (int) $storeId)
                ->where('provisioning_status', 'active')
                ->first();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    return view('welcome', [
        'store' => $store,
        'logoUrl' => null,
    ]);
});

Route::get('/xmlsitemap', [SitemapController::class, 'index']);