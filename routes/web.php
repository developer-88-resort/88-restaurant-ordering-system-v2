<?php

use App\Http\Controllers\StatusController;
use App\Http\Controllers\AreaController;
use App\Http\Controllers\Massage\DashboardController as MassageDashboardController;
use App\Http\Controllers\Massage\OrderController as MassageOrderController;
use App\Http\Controllers\Massage\ServiceController as MassageServiceController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\CustomerOrderController;
use App\Http\Controllers\CustomerPromotionController;
use App\Http\Controllers\CookingStyleSetController;
use App\Http\Controllers\CustomerWelcomeController;
use App\Http\Controllers\DailyMarketPriceController;
use App\Http\Controllers\KitchenController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MenuCategoryController;
use App\Http\Controllers\MenuItemController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PosDepartmentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SlipDiscountController;
use App\Http\Controllers\SpaceCategoryController;
use App\Http\Controllers\SpaceController;
use App\Http\Controllers\WeighedItemController;
use App\Http\Controllers\WeighStationController;
use App\Http\Controllers\Superadmin\AssistantController as SuperadminAssistantController;
use App\Http\Controllers\Superadmin\AuditLogController as SuperadminAuditLogController;
use App\Http\Controllers\Superadmin\DashboardController as SuperadminDashboardController;
use App\Http\Controllers\Superadmin\PromotionController as SuperadminPromotionController;
use App\Http\Controllers\Superadmin\ReportController as SuperadminReportController;
use App\Http\Controllers\Superadmin\RoomController as SuperadminRoomController;
use App\Http\Controllers\Superadmin\SettingController as SuperadminSettingController;
use App\Http\Controllers\Superadmin\UserController as SuperadminUserController;
use App\Http\Controllers\Superadmin\WeighLogController as SuperadminWeighLogController;
use App\Http\Controllers\Superadmin\WelcomeQrController as SuperadminWelcomeQrController;
use Illuminate\Support\Facades\Route;

Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update');

// The system's status page (like status.claude.com), open to anyone, any time.
Route::get('/status', [StatusController::class, 'show'])->name('status');

Route::get('/', function () {
    if (! auth()->check()) {
        return redirect()->route('login');
    }

    return redirect()->route(auth()->user()->homeRouteName());
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar'])->name('profile.avatar.update');
    Route::delete('/profile/avatar', [ProfileController::class, 'destroyAvatar'])->name('profile.avatar.destroy');
});

// Dashboard is shared with Admin and Staff; Reports is shared with Admin
// only. Everything else in the "superadmin" prefix below (Users, Settings,
// Audit Logs, Welcome QR) stays Superadmin-only.
Route::prefix('superadmin')->name('superadmin.')->middleware(['auth', 'role:superadmin,admin,staff'])->group(function () {
    Route::get('/dashboard', [SuperadminDashboardController::class, 'index'])->name('dashboard');
});

Route::prefix('superadmin')->name('superadmin.')->middleware(['auth', 'role:superadmin,admin'])->group(function () {
    Route::get('/reports', [SuperadminReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/pdf', [SuperadminReportController::class, 'pdf'])->name('reports.pdf');

    // The Weighed Lines tab — formerly the standalone /weigh/log page.
    // /weigh/log never had a wider audience than Reports itself (both were
    // already manager-tier only: weigh.set_daily_price resolves to the same
    // [superadmin, admin] pair as this group's role:superadmin,admin), so
    // the merge needed no new staff/admin split — see routes/web.php's
    // /weigh/log redirect below for the old URL.
    Route::get('/reports/weighed-lines', [SuperadminWeighLogController::class, 'index'])->name('reports.weighed-lines');
    Route::get('/reports/weighed-lines/export.csv', [SuperadminWeighLogController::class, 'exportCsv'])->name('reports.weighed-lines.export-csv');
    Route::get('/reports/weighed-lines/export.pdf', [SuperadminWeighLogController::class, 'exportPdf'])->name('reports.weighed-lines.export-pdf');

    // Mochi, the floating assistant (Gemini). What an Admin may ask or
    // change is limited in App\Services\Assistant\AssistantTools::allowedFor().
    Route::post('/assistant/chat', [SuperadminAssistantController::class, 'chat'])->middleware('throttle:30,1')->name('assistant.chat');
    Route::post('/assistant/confirm', [SuperadminAssistantController::class, 'confirm'])->middleware('throttle:30,1')->name('assistant.confirm');
    Route::get('/assistant/alerts', [SuperadminAssistantController::class, 'alerts'])->middleware('throttle:30,1')->name('assistant.alerts');

    Route::middleware('department:restaurant')->group(function () {
        Route::resource('promotions', SuperadminPromotionController::class);
        Route::post('promotions/{promotion}/toggle-status', [SuperadminPromotionController::class, 'toggleStatus'])->name('promotions.toggle-status');
    });
});

Route::prefix('superadmin')->name('superadmin.')->middleware(['auth', 'role:superadmin'])->group(function () {
    // Just browsing the user list needs no extra proof — but the moment you
    // try to actually touch an account (invite, edit, deactivate, reset
    // someone's password), a hijacked-but-still-logged-in session has to
    // re-prove the password first. Gating "create" and "edit" (both GET
    // pages) is what makes this work cleanly: every mutating action below
    // (store/update/deactivate/send-password-reset) is only reachable by
    // first landing on one of those two gated pages, so by the time the
    // POST/PUT fires the confirmation already happened and this same
    // middleware just passes it through silently. Resend-invitation and
    // reactivate stay ungated — they're quick-actions straight off the
    // (ungated) list, and neither exposes or changes anything sensitive.
    Route::resource('users', SuperadminUserController::class)->only(['index']);
    Route::post('users/{user}/resend-invitation', [SuperadminUserController::class, 'resendInvitation'])->name('users.resend-invitation');
    Route::post('users/{user}/reactivate', [SuperadminUserController::class, 'reactivate'])->name('users.reactivate');

    Route::middleware('password.confirm')->group(function () {
        Route::resource('users', SuperadminUserController::class)->only(['create', 'store', 'edit', 'update']);
        Route::post('users/{user}/send-password-reset', [SuperadminUserController::class, 'sendPasswordReset'])->name('users.send-password-reset');
        Route::post('users/{user}/reset-pin', [SuperadminUserController::class, 'resetPin'])->name('users.reset-pin');
        Route::post('users/{user}/deactivate', [SuperadminUserController::class, 'deactivate'])->name('users.deactivate');
    });
    Route::get('/settings', [SuperadminSettingController::class, 'edit'])->name('settings.edit');
    Route::put('/settings', [SuperadminSettingController::class, 'update'])->name('settings.update');
    Route::put('/settings/maintenance', [SuperadminSettingController::class, 'updateMaintenance'])->name('settings.maintenance');
    // Timeline updates on Maintenance Mode's incident (shown on /status).
    Route::post('/settings/status/incidents/{incident}/updates', [SuperadminSettingController::class, 'postStatusUpdate'])->name('settings.status.incidents.updates');
    // Rooms a Room Charge can go on — added or switched off here, never deleted.
    Route::get('/rooms', [SuperadminRoomController::class, 'index'])->name('rooms.index');
    Route::post('/rooms', [SuperadminRoomController::class, 'store'])->name('rooms.store');
    Route::patch('/rooms/{room}', [SuperadminRoomController::class, 'update'])->name('rooms.update');
    Route::put('/rooms/front-desk-copy', [SuperadminRoomController::class, 'updateFrontDeskCopy'])->name('rooms.front-desk-copy');
    Route::get('/audit-logs', [SuperadminAuditLogController::class, 'index'])->name('audit-logs.index');
    Route::get('/welcome-qr', [SuperadminWelcomeQrController::class, 'print'])->name('welcome-qr.print');
    Route::get('/welcome-qr/image', [SuperadminWelcomeQrController::class, 'image'])->name('welcome-qr.image');
});

// Day-to-day operational actions — open to Staff too. Structural/destructive
// management (creating, editing, deleting menu items, categories, spaces,
// areas) stays in the admin-only group below. Every POS uses these same
// pages, each on its own data (App\Support\CurrentDepartment).
Route::middleware(['auth', 'role:superadmin,admin,staff'])->group(function () {
    Route::get('menu-items', [MenuItemController::class, 'index'])->name('menu-items.index');
    Route::patch('menu-items/{menuItem}/availability', [MenuItemController::class, 'setAvailability'])
        ->name('menu-items.set-availability');

    // Not on the Massage POS for now (see 'spaces' in config/navigation.php).
    // A Superadmin on the main domain sees every POS's spaces here
    // (spaces.every-pos, App\Http\Middleware\SuperadminSeesEveryPosSpaces).
    Route::get('spaces', [SpaceController::class, 'index'])->name('spaces.index')->middleware('not-department:massage,cosmetics')->middleware('spaces.every-pos');
    Route::patch('spaces/{space}/status', [SpaceController::class, 'updateStatus'])->name('spaces.update-status')->middleware('spaces.every-pos');
    Route::patch('space-categories/{spaceCategory}/sessions/{spaceSession}/end', [SpaceCategoryController::class, 'endSession'])->name('space-categories.sessions.end')->middleware('spaces.every-pos');

    Route::resource('orders', OrderController::class)->only(['index', 'create', 'store', 'show']);
    Route::patch('orders/{order}/status', [OrderController::class, 'updateStatus'])->name('orders.update-status');
    Route::patch('orders/{order}/mark-as-paid', [OrderController::class, 'markAsPaid'])->name('orders.mark-as-paid');
    // Last-minute table change: the same slip moves, instead of staff
    // opening a second one on the new table and leaving the first recorded.
    Route::patch('orders/{order}/location', [OrderController::class, 'transferLocation'])->name('orders.location.update');
    // Append a line to a slip that is already open — used when staff pick
    // an existing slip instead of starting a new one.
    Route::post('orders/{order}/items', [OrderController::class, 'appendItem'])->name('orders.items.store');
    Route::patch('orders/{order}/items/{orderItem}/weight', [OrderController::class, 'updateItemWeight'])->name('orders.items.update-weight');
    Route::post('orders/{order}/items/{orderItem}/cancel', [OrderController::class, 'cancelItem'])->name('orders.items.cancel');
    Route::post('orders/{order}/payments/{payment}/void', [OrderController::class, 'voidPaymentEntry'])->name('orders.payments.void');
    Route::patch('orders/{order}/void-payment', [OrderController::class, 'voidPayment'])->name('orders.void-payment');
    // A discount forgotten at checkout, added to a bill already paid.
    Route::post('orders/{order}/late-discount', [OrderController::class, 'applyLateDiscount'])->name('orders.late-discount');
    // Split bill: one slip paid as 2–5 bills (App\Services\SplitBill).
    Route::post('orders/{order}/split-bill', [\App\Http\Controllers\SplitBillController::class, 'store'])->name('orders.split-bill');
    Route::delete('orders/{order}/split-bill', [\App\Http\Controllers\SplitBillController::class, 'destroy'])->name('orders.split-bill.undo');
    Route::get('orders/{order}/receipt', [OrderController::class, 'receipt'])->name('orders.receipt');
    Route::get('orders/{order}/receipt/pdf', [OrderController::class, 'receiptPdf'])->name('orders.receipt.pdf');
    Route::get('orders/{order}/print', [OrderController::class, 'printReceipt'])->name('orders.print');
    Route::get('orders/{order}/kitchen-slip/print', [OrderController::class, 'printKitchenSlip'])->name('orders.kitchen-slip.print');
    Route::post('orders/{order}/kitchen-slip/print-thermal', [OrderController::class, 'queueKitchenSlipPrint'])->name('orders.kitchen-slip.print-thermal');
    // Watched by the Kitchen Display while a slip is on its way to the printer.
    Route::get('orders/{order}/kitchen-slip/print-status/{printerJob}', [OrderController::class, 'kitchenSlipPrintStatus'])->name('orders.kitchen-slip.print-status');

    // Massage and Cosmetics have no Kitchen; Massage, Minibar and Cosmetics have no Quotations.
    Route::get('/kitchen', [KitchenController::class, 'index'])->name('kitchen.index')->middleware('not-department:massage,cosmetics');
    // The kitchen can take a line (or part of one) off a slip; adding lines
    // stays an Order Management action.
    Route::post('/kitchen/orders/{order}/items/{orderItem}/cancel', [KitchenController::class, 'cancelItem'])->name('kitchen.items.cancel')->middleware('not-department:massage,cosmetics');
    // Discounts shown on the printed slip only; checkout picks the receipt's own.
    Route::put('/kitchen/orders/{order}/slip-discounts', [SlipDiscountController::class, 'update'])->name('kitchen.slip-discounts.update')->middleware('not-department:massage,cosmetics');

    Route::get('quotations', [\App\Http\Controllers\QuotationController::class, 'index'])->name('quotations.index')->middleware('not-department:massage,minibar,cosmetics');
    Route::get('quotations/create', [\App\Http\Controllers\QuotationController::class, 'create'])->name('quotations.create')->middleware('not-department:massage,minibar,cosmetics');
    Route::post('quotations', [\App\Http\Controllers\QuotationController::class, 'store'])->name('quotations.store')->middleware('not-department:massage,minibar,cosmetics');
    // Ahead of the {quotation} wildcard below — otherwise "tables" would be
    // captured as a quotation route-key and 404.
    Route::get('quotations/tables/{space}/receipts', [\App\Http\Controllers\QuotationController::class, 'tableReceipts'])->name('quotations.table-receipts')->middleware('not-department:massage,minibar,cosmetics');
    Route::get('quotations/{quotation}', [\App\Http\Controllers\QuotationController::class, 'show'])->name('quotations.show')->middleware('not-department:massage,minibar,cosmetics');
    Route::get('evidence/{mediaEvidence}', [KitchenController::class, 'showEvidence'])->name('evidence.show');
});

// Shared by every department: Chat and the online-status ping.
Route::middleware(['auth', 'role:superadmin,admin,staff'])->group(function () {
    Route::prefix('chat')->name('chat.')->group(function () {
        Route::get('/', [ChatController::class, 'index'])->name('index');
        Route::post('/start', [ChatController::class, 'start'])->name('start');
        Route::post('/groups', [ChatController::class, 'storeGroup'])->name('groups.store');
        Route::patch('/{conversation}/group', [ChatController::class, 'renameGroup'])->name('groups.rename');
        Route::post('/{conversation}/members', [ChatController::class, 'addMembers'])->name('groups.members.store');
        Route::delete('/{conversation}/members/{user}', [ChatController::class, 'removeMember'])->name('groups.members.destroy');
        Route::get('/{conversation}', [ChatController::class, 'show'])->name('show');
        Route::get('/{conversation}/messages', [ChatController::class, 'messages'])->name('messages');
        Route::post('/{conversation}/messages', [ChatController::class, 'sendMessage'])->name('messages.store');
        Route::post('/{conversation}/messages/{message}/react', [ChatController::class, 'react'])->name('messages.react');
        Route::patch('/{conversation}/messages/{message}', [ChatController::class, 'updateMessage'])->name('messages.update');
        Route::delete('/{conversation}/messages/{message}', [ChatController::class, 'unsend'])->name('messages.unsend');
        Route::post('/{conversation}/messages/{message}/pin', [ChatController::class, 'togglePin'])->name('messages.pin');
        Route::post('/{conversation}/read', [ChatController::class, 'markRead'])->name('read');
    });

    // Online-status ping — the "who's online" dots (Chat, Manage Users)
    // read straight off the sessions table's last_activity column, which
    // only updates on a real HTTP request. A user idling on a page that's
    // otherwise all-websocket (e.g. sitting in a Chat thread with nothing
    // to send) makes no such request, so after 5 minutes they'd flicker to
    // "offline" despite still being right there. AuthenticatedLayout pings
    // this on an interval to keep that column fresh for as long as the tab
    // is open, regardless of which page is active.
    Route::post('/heartbeat', fn () => response()->noContent())->name('heartbeat');
});

/*
 * Massage — the Massage POS's own pages, the same as before Massage had its
 * own POS (its own services, orders and payments; nothing shared with the
 * restaurant's menu or Kitchen). Only on the POS address, while working in
 * Massage.
 * Adding, editing and archiving services, and voiding a payment, is for an
 * Admin or Superadmin.
 */
Route::prefix('massage')->name('massage.')->middleware(['auth', 'role:superadmin,admin,staff', 'department:massage'])->group(function () {
    Route::get('/', [MassageDashboardController::class, 'index'])->name('dashboard');

    Route::get('orders', [MassageOrderController::class, 'index'])->name('orders.index');
    Route::get('orders/create', [MassageOrderController::class, 'create'])->name('orders.create');
    Route::post('orders', [MassageOrderController::class, 'store'])->name('orders.store');
    Route::get('orders/{order}', [MassageOrderController::class, 'show'])->name('orders.show');
    Route::post('orders/{order}/pay', [MassageOrderController::class, 'pay'])->name('orders.pay');
    Route::post('orders/{order}/cancel', [MassageOrderController::class, 'cancel'])->name('orders.cancel');

    Route::get('services', [MassageServiceController::class, 'index'])->name('services.index');
    Route::patch('services/{service}/availability', [MassageServiceController::class, 'setAvailability'])->name('services.availability');

    Route::middleware('role:superadmin,admin')->group(function () {
        Route::post('orders/{order}/void-payment', [MassageOrderController::class, 'voidPayment'])->name('orders.void-payment');
        Route::get('services/create', [MassageServiceController::class, 'create'])->name('services.create');
        Route::post('services', [MassageServiceController::class, 'store'])->name('services.store');
        Route::get('services/{service}/edit', [MassageServiceController::class, 'edit'])->name('services.edit');
        Route::put('services/{service}', [MassageServiceController::class, 'update'])->name('services.update');
        Route::delete('services/{service}', [MassageServiceController::class, 'destroy'])->name('services.destroy');
        Route::patch('services/{service}/restore', [MassageServiceController::class, 'restore'])->name('services.restore');
    });
});

/*
 * The second POS (Massage & Minibar): a Superadmin picks which one they are
 * working in. Its staff are always in their own.
 */
Route::post('/pos/department', [PosDepartmentController::class, 'update'])
    ->middleware(['auth', 'role:superadmin'])
    ->name('pos.department.update');

/*
 * Weigh & Order — the counter scale station and the day's market rates.
 * Each route carries its own ability: recording a weight is ordinary
 * counter work, setting the day's rate is a manager decision.
 */
Route::middleware(['auth', 'department:restaurant'])->prefix('weigh')->name('weigh.')->group(function () {
    Route::middleware('can:weigh.record')->group(function () {
        // The landing page: a start-weighing button and today's numbers.
        Route::get('/', [WeighStationController::class, 'index'])->name('station');
        // The six-step wizard itself.
        Route::get('new', [WeighStationController::class, 'wizard'])->name('wizard');
        Route::get('tables/{space}/session', [WeighStationController::class, 'tableSession'])->name('tables.session');
        Route::post('tables/{space}/session', [WeighStationController::class, 'openSession'])->name('tables.open-session');
        // The default destination: a new slip on the table's tab, opened
        // together with the weighed line it carries.
        Route::post('tables/{space}/slips', [WeighStationController::class, 'newSlipLine'])->name('tables.new-slip');
        Route::post('walk-in', [WeighStationController::class, 'walkInOrder'])->name('walk-in');
        // Read-only: the live "Expected ₱177.00 ✓" indicator asks the
        // server rather than re-implementing the variance rules on the
        // tablet, so the screen can never promise what the server refuses.
        Route::post('check-variance', [WeighStationController::class, 'checkVariance'])->name('check-variance');
    });

    Route::middleware('can:weigh.set_daily_price')->group(function () {
        Route::get('prices', [DailyMarketPriceController::class, 'index'])->name('prices.index');
        Route::post('prices', [DailyMarketPriceController::class, 'store'])->name('prices.store');

        // Weighted product setup — cooking style assignment lives here, not
        // on the item form (Menu Management stays the one place an item is
        // created/edited).
        Route::get('items', [WeighedItemController::class, 'index'])->name('items.index');
        Route::patch('items/{menuItem}', [WeighedItemController::class, 'update'])->name('items.update');

        Route::resource('cooking-styles', CookingStyleSetController::class)
            ->except('show')
            ->parameters(['cooking-styles' => 'cookingStyleSet']);
        Route::patch('cooking-styles/{cookingStyleSet}/toggle-status', [CookingStyleSetController::class, 'toggleStatus'])
            ->name('cooking-styles.toggle-status');
        Route::post('cooking-styles/master-styles', [CookingStyleSetController::class, 'storeStyle'])
            ->name('cooking-styles.styles.store');
        Route::patch('cooking-styles/master-styles/{cookingStyle}', [CookingStyleSetController::class, 'updateStyle'])
            ->name('cooking-styles.styles.update');

        // The ledger itself moved to the Weighed Lines tab of Reports (see
        // superadmin.reports.weighed-lines above) so its detail rows and
        // Reports' Weighed Items rollup can never disagree — these three
        // routes only keep old /weigh/log bookmarks and printed links
        // working, permanently, with whatever filters were in the URL.
        Route::get('log', fn (\Illuminate\Http\Request $request) => redirect()
            ->route('superadmin.reports.weighed-lines', $request->query(), 301))->name('log.index');
        Route::get('log/export.csv', fn (\Illuminate\Http\Request $request) => redirect()
            ->route('superadmin.reports.weighed-lines.export-csv', $request->query(), 301))->name('log.export-csv');
        Route::get('log/export.pdf', fn (\Illuminate\Http\Request $request) => redirect()
            ->route('superadmin.reports.weighed-lines.export-pdf', $request->query(), 301))->name('log.export-pdf');
    });
});

Route::middleware(['auth', 'role:superadmin,admin'])->group(function () {
    Route::resource('menu-categories', MenuCategoryController::class)->except('show');
    Route::patch('menu-categories/{menuCategory}/toggle-status', [MenuCategoryController::class, 'toggleStatus'])
        ->name('menu-categories.toggle-status');
    Route::patch('menu-categories/{menuCategory}/restore', [MenuCategoryController::class, 'restore'])
        ->name('menu-categories.restore')->withTrashed();
    Route::resource('menu-items', MenuItemController::class)->only(['create', 'store', 'edit', 'update', 'destroy']);
    Route::get('menu-items/check-duplicate', [MenuItemController::class, 'checkDuplicate'])
        ->name('menu-items.check-duplicate');
    Route::patch('menu-items/{menuItem}/restore', [MenuItemController::class, 'restore'])
        ->name('menu-items.restore')->withTrashed();

    Route::get('spaces/create', [SpaceController::class, 'create'])->name('spaces.create')->middleware('spaces.every-pos');
    Route::post('spaces', [SpaceController::class, 'store'])->name('spaces.store')->middleware('spaces.every-pos');
    Route::post('spaces-bulk', [SpaceController::class, 'storeBulk'])->name('spaces.store-bulk')->middleware('spaces.every-pos');
    Route::get('spaces/{space}/edit', [SpaceController::class, 'edit'])->name('spaces.edit')->middleware('spaces.every-pos');
    Route::put('spaces/{space}', [SpaceController::class, 'update'])->name('spaces.update')->middleware('spaces.every-pos');
    Route::delete('spaces/{space}', [SpaceController::class, 'destroy'])->name('spaces.destroy')->middleware('spaces.every-pos');
    Route::get('spaces/{space}/qr-code', [SpaceController::class, 'qrCode'])->name('spaces.qr-code')->middleware('spaces.every-pos');
    Route::get('spaces/{space}/print', [SpaceController::class, 'print'])->name('spaces.print')->middleware('spaces.every-pos');

    Route::resource('areas', AreaController::class)->except('show')->middleware('spaces.every-pos');

    Route::get('space-categories/create/{area}', [SpaceCategoryController::class, 'create'])->name('space-categories.create')->middleware('spaces.every-pos');
    Route::post('space-categories', [SpaceCategoryController::class, 'store'])->name('space-categories.store')->middleware('spaces.every-pos');
    Route::get('space-categories/{spaceCategory}/edit', [SpaceCategoryController::class, 'edit'])->name('space-categories.edit')->middleware('spaces.every-pos');
    Route::put('space-categories/{spaceCategory}', [SpaceCategoryController::class, 'update'])->name('space-categories.update')->middleware('spaces.every-pos');
    Route::delete('space-categories/{spaceCategory}', [SpaceCategoryController::class, 'destroy'])->name('space-categories.destroy')->middleware('spaces.every-pos');
});

// Shareable child QR of a table's active dining session — lets several
// guests at one table order independently under the same table session.
Route::middleware('customer.department:session')->group(function () {
    Route::get('/table/{token}', [CustomerOrderController::class, 'join'])->name('customer.session.join');
    Route::get('/table/{token}/qr.svg', [CustomerOrderController::class, 'joinQr'])->name('customer.session.qr');
    Route::post('/table/{token}/identify', [CustomerOrderController::class, 'identifyForSession'])
        ->middleware('throttle:20,1')
        ->name('customer.session.identify');
});

Route::get('/order/status/{token}', [CustomerOrderController::class, 'status'])->name('customer.orders.status')->middleware('customer.department:order');
Route::get('/order/receipt/{token}', [CustomerOrderController::class, 'receipt'])->name('customer.orders.receipt')->middleware('customer.department:order');
Route::post('/customer/promotions/{promotion}/view', [CustomerPromotionController::class, 'view'])
    ->middleware('throttle:60,1')
    ->name('customer.promotions.view');
Route::get('/customer/promotions/{promotion}/click', [CustomerPromotionController::class, 'click'])
    ->middleware('throttle:30,1')
    ->name('customer.promotions.click');
Route::middleware('customer.department:space')->group(function () {
    Route::get('/order/{space:qr_token}', [CustomerOrderController::class, 'show'])->name('customer.spaces.show');
    Route::post('/order/{space:qr_token}', [CustomerOrderController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('customer.orders.store');
    Route::post('/order/{space:qr_token}/identify', [CustomerOrderController::class, 'identifyForSpace'])
        ->middleware('throttle:20,1')
        ->name('customer.spaces.identify');
});

// The general "lobby QR" welcome flow — see CustomerWelcomeController's
// class doc comment for how this differs from the per-table QR flow above.
Route::middleware('customer.department:restaurant')->group(function () {
    Route::get('/welcome', [CustomerWelcomeController::class, 'show'])->name('customer.welcome.show');
    Route::get('/welcome/seats', [CustomerWelcomeController::class, 'seats'])->name('customer.welcome.seats');
    Route::get('/welcome/takeout', [CustomerWelcomeController::class, 'takeoutMenu'])->name('customer.welcome.takeout');
    Route::post('/welcome/takeout', [CustomerWelcomeController::class, 'storeTakeout'])
        ->middleware('throttle:20,1')
        ->name('customer.welcome.takeout.store');
    Route::get('/welcome/menu', [CustomerWelcomeController::class, 'menu'])->name('customer.welcome.menu');
    Route::get('/welcome/call-staff', [CustomerWelcomeController::class, 'callStaffForm'])->name('customer.welcome.call-staff.form');
    Route::post('/welcome/call-staff', [CustomerWelcomeController::class, 'callStaff'])
        ->middleware('throttle:10,1')
        ->name('customer.welcome.call-staff.send');
});

// The browser tab badge — "(3) Order Management" and a dot on the favicon
// (resources/js/lib/tab-notifier.js).
Route::get('/notifications/summary', \App\Http\Controllers\NotificationSummaryController::class)
    ->middleware('auth')
    ->name('notifications.summary');

require __DIR__.'/auth.php';
