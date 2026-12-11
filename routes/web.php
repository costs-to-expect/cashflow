<?php

use App\Http\Controllers\Action\AuthenticationController as AuthenticationAction;
use App\Http\Controllers\Action\ExpenseController as ExpenseAction;
use App\Http\Controllers\Action\RecurringController as RecurringAction;
use App\Http\Controllers\Action\ResourceController as ResourceAction;
use App\Http\Controllers\Action\ResourceTypeController as ResourceTypeAction;
use App\Http\Controllers\Action\SettingsController as SettingsAction;
use App\Http\Controllers\View\AuthenticationController as AuthenticationView;
use App\Http\Controllers\View\DashboardController;
use App\Http\Controllers\View\ExpenseController as ExpenseView;
use App\Http\Controllers\View\RecurringController as RecurringView;
use App\Http\Controllers\View\ResourceController as ResourceView;
use App\Http\Controllers\View\ResourceTypeController as ResourceTypeView;
use App\Http\Controllers\View\SeoController;
use App\Http\Controllers\View\SettingsController as SettingsView;
use App\Http\Middleware\EnsureCategoriesEnabled;
use App\Http\Middleware\EnsureExpenseResourceType;
use App\Http\Middleware\QueueRecurringExpensesDaily;
use App\Http\Middleware\ResolveResourceType;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('welcome');

Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('sitemap');
Route::get('/robots.txt', [SeoController::class, 'robots'])->name('robots');

Route::middleware('guest')->group(function () {
    Route::get('/sign-in', [AuthenticationView::class, 'signIn'])->name('auth.sign-in');
    Route::post('/sign-in', [AuthenticationAction::class, 'signIn'])->name('auth.sign-in.action');
});

Route::middleware(['auth', QueueRecurringExpensesDaily::class])->group(function () {
    Route::get('/sign-out', [AuthenticationAction::class, 'signOut'])->name('auth.sign-out.action');

    Route::get('/resource-types', [ResourceTypeView::class, 'index'])->name('resource-types.index');
    Route::get('/resource-types/create', [ResourceTypeView::class, 'create'])->name('resource-types.create');
    Route::post('/resource-types', [ResourceTypeAction::class, 'store'])->name('resource-types.store');

    // Everything below operates within a single, chosen resource type - see
    // the resource-types.* routes above for switching between them or
    // creating a new one.
    Route::prefix('resource-types/{resourceType}')->middleware(ResolveResourceType::class)->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('/resources/create', [ResourceView::class, 'create'])->name('resources.create');
        Route::post('/resources', [ResourceAction::class, 'store'])->name('resources.create.action');
        Route::get('/resources/{resource_id}', [ResourceView::class, 'show'])->name('resources.show');

        Route::get('/expenses/create', [ExpenseView::class, 'create'])->name('expenses.create');
        Route::post('/expenses', [ExpenseAction::class, 'store'])->name('expenses.store');
        Route::get('/resources/{resource_id}/expenses/{item_id}/edit', [ExpenseView::class, 'edit'])->name('expenses.edit');
        Route::get('/resources/{resource_id}/expenses/{item_id}/copy', [ExpenseView::class, 'copy'])->name('expenses.copy');
        Route::post('/resources/{resource_id}/expenses/{item_id}/copy-to', [ExpenseAction::class, 'copyTo'])->name('expenses.copy-to');
        Route::post('/resources/{resource_id}/expenses/{item_id}/update', [ExpenseAction::class, 'update'])->name('expenses.update');
        Route::post('/resources/{resource_id}/expenses/{item_id}/delete', [ExpenseAction::class, 'destroy'])->name('expenses.delete');

        // Recurring expenses only exist for resource types that track expenses.
        Route::middleware(EnsureExpenseResourceType::class)->group(function () {
            Route::get('/recurring', [RecurringView::class, 'index'])->name('recurring.index');
            Route::get('/recurring/create', [RecurringView::class, 'create'])->name('recurring.create');
            Route::post('/recurring', [RecurringAction::class, 'store'])->name('recurring.store');
            Route::get('/recurring/{recurringExpense}/edit', [RecurringView::class, 'edit'])->name('recurring.edit');
            Route::post('/recurring/{recurringExpense}/update', [RecurringAction::class, 'update'])->name('recurring.update');
            Route::post('/recurring/{recurringExpense}/disable', [RecurringAction::class, 'disable'])->name('recurring.disable');
            // A disabled one is soft-deleted, so only this route looks for those.
            Route::post('/recurring/{recurringExpense}/restore', [RecurringAction::class, 'restore'])->name('recurring.restore')->withTrashed();
        });

        Route::get('/settings', [SettingsView::class, 'index'])->name('settings.index');

        Route::get('/settings/default-split', [SettingsView::class, 'defaultSplit'])->name('settings.default-split');
        Route::post('/settings/default-split', [SettingsAction::class, 'saveDefaultSplit'])->name('settings.default-split.action');

        Route::get('/settings/resource-naming', [SettingsView::class, 'resourceNaming'])->name('settings.resource-naming');
        Route::post('/settings/resource-naming', [SettingsAction::class, 'saveResourceNaming'])->name('settings.resource-naming.action');

        Route::get('/settings/use-categories', [SettingsView::class, 'useCategories'])->name('settings.use-categories');
        Route::post('/settings/use-categories', [SettingsAction::class, 'saveUseCategories'])->name('settings.use-categories.action');

        // Managing categories only makes sense while they're turned on.
        Route::middleware(EnsureCategoriesEnabled::class)->group(function () {
            Route::get('/settings/categories', [SettingsView::class, 'categories'])->name('settings.categories');
            Route::post('/settings/categories', [SettingsAction::class, 'storeCategory'])->name('settings.categories.store');
            Route::post('/settings/categories/{category_id}/update', [SettingsAction::class, 'updateCategory'])->name('settings.categories.update');
            Route::post('/settings/categories/{category_id}/subcategories', [SettingsAction::class, 'storeSubcategory'])->name('settings.categories.subcategories.store');
            Route::post('/settings/categories/{category_id}/subcategories/{subcategory_id}/update', [SettingsAction::class, 'updateSubcategory'])->name('settings.categories.subcategories.update');
        });

        Route::get('/settings/periods', [SettingsView::class, 'periods'])->name('settings.periods');
        Route::post('/settings/periods', [SettingsAction::class, 'storePeriod'])->name('settings.periods.store');
        Route::post('/settings/periods/{reportingPeriod}/update', [SettingsAction::class, 'updatePeriod'])->name('settings.periods.update');
        Route::post('/settings/periods/{reportingPeriod}/delete', [SettingsAction::class, 'destroyPeriod'])->name('settings.periods.delete');
    });
});
