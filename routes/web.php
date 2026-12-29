<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CronController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LeadsReportController;
use App\Http\Controllers\TsaPerformanceController;
use App\Http\Controllers\ChartsController;
use App\Http\Controllers\RtsReportController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TsaManagementController;
use App\Http\Controllers\ProductManagementController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\SyncHealthController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\InsightsController;
use App\Http\Controllers\MessageController;

// Guest-only: a signed-in user hitting these is bounced to the dashboard
// instead of seeing the login/register form again.
Route::middleware('guest')->group(function () {
    // Google sign-in only (2026-11-23): the email + password form is gone.
    // People not in User Management become access requests (AccessRequest).
    Route::get('/login',     [AuthController::class, 'showLogin'])->name('login');

    Route::get('/auth/google',          [AuthController::class, 'redirectToGoogle'])->name('google.redirect');
    Route::get('/auth/google/callback', [AuthController::class, 'handleGoogleCallback'])->name('google.callback');
});

Route::post('/logout', [AuthController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

// No 'auth' middleware — this is hit by an external cron pinger, not a signed-in
// user. Protected instead by a random token (CRON_SECRET, checked in the
// controller) that only Render's env vars and the pinger config know.
Route::get('/cron/run', [CronController::class, 'run'])->name('cron.run');

// Every report/config page requires a signed-in, active user — 'active' force-logs-out
// anyone deactivated mid-session (see EnsureUserIsActive). 'last-seen' stamps
// last_seen_at here too, so User Management's online indicator (User::isOnline())
// covers Call Tracker's pages as well, not just TSD Reports' own.
Route::middleware(['auth', 'active', 'last-seen', 'guest-modules', 'normal-pages'])->group(function () {
    Route::get('/hub', fn () => view('hub', \App\Http\Controllers\HubCalendarController::viewData()))->name('hub');
    // Hub calendar agendas (2026-11-17): everyone views, only admins edit.
    Route::middleware('role:super_admin,admin')->group(function () {
        Route::post('/hub/agendas', [\App\Http\Controllers\HubCalendarController::class, 'store'])->name('hub.agendas.store');
        Route::put('/hub/agendas/{agenda}', [\App\Http\Controllers\HubCalendarController::class, 'update'])->name('hub.agendas.update');
        Route::delete('/hub/agendas/{agenda}', [\App\Http\Controllers\HubCalendarController::class, 'destroy'])->name('hub.agendas.destroy');
        Route::post('/hub/announcements', [\App\Http\Controllers\AnnouncementController::class, 'store'])->name('hub.announcements.store');
        Route::delete('/hub/announcements/{announcement}', [\App\Http\Controllers\AnnouncementController::class, 'destroy'])->name('hub.announcements.destroy');
    });

    Route::get('/',                [DashboardController::class,      'index'])->name('dashboard');
    Route::post('/sync',           [DashboardController::class,      'sync'])->name('dashboard.sync')
        ->middleware('role:super_admin,admin,normal');
    Route::get('/sync/status',     [DashboardController::class,      'syncStatus'])->name('dashboard.sync.status')
        ->middleware('role:super_admin,admin,normal');
    Route::post('/telesales-summary',              [DashboardController::class, 'storeTelesalesSummary'])->name('telesales-summary.store')
        ->middleware('role:super_admin,admin,normal');
    Route::get('/telesales-summary',               [DashboardController::class, 'showTelesalesSummary'])->name('telesales-summary.show')
        ->middleware('role:super_admin,admin,normal');
    Route::delete('/telesales-summary/{telesalesSummary}', [DashboardController::class, 'destroyTelesalesSummary'])->name('telesales-summary.destroy')
        ->middleware('role:super_admin,admin,normal');
    Route::get('/leads-report',    [LeadsReportController::class,    'index'])->name('leads-report');
    Route::get('/leads-report/drilldown', [LeadsReportController::class, 'drilldown'])->name('leads-report.drilldown');
    // Old URL kept alive for bookmarks/history — permanent redirect to the new name.
    Route::redirect('/team-report', '/leads-report', 301);
    Route::get('/tsa-performance', [TsaPerformanceController::class, 'index'])->name('tsa-performance');
    Route::get('/tsa-performance/drilldown', [TsaPerformanceController::class, 'drilldown'])->name('tsa-performance.drilldown');
    Route::get('/tsa-performance/{team}/{tsaKey}', [TsaPerformanceController::class, 'showTsa'])->name('tsa-performance.individual');
    Route::get('/tsa-performance/{team}/{tsaKey}/product-drilldown', [TsaPerformanceController::class, 'productSummaryDrilldown'])->name('tsa-performance.individual.product-drilldown');
    Route::get('/charts',          [ChartsController::class,         'index'])->name('charts');
    Route::get('/rts-report/drilldown', [RtsReportController::class, 'drilldown'])->name('rts-report.drilldown');
    Route::get('/rts-report/{tab?}', [RtsReportController::class,     'index'])->whereIn('tab', ['weekly', 'funnel', 'products', 'reasons', 'heatmap', 'stuck'])->name('rts-report');
    Route::get('/search',          [SearchController::class,         'search'])->name('search');

    // Direct messaging (explicit request, 2026-09-18: "is it possible that
    // can have a feature that can message the tsa") — every signed-in user
    // (not role-gated) can message any other user, both directions. See
    // MessageController's own doc comment for the full design.
    Route::get('/messages',                    [MessageController::class, 'inbox'])->name('messages.inbox');
    Route::get('/messages/unread-count',        [MessageController::class, 'unreadCount'])->name('messages.unread-count');
    Route::get('/messages/users',               [MessageController::class, 'searchUsers'])->name('messages.users');
    Route::get('/messages/{user}',              [MessageController::class, 'thread'])->name('messages.thread');
    Route::post('/messages/{user}',             [MessageController::class, 'send'])->name('messages.send');
    Route::post('/messages/{user}/read',        [MessageController::class, 'markRead'])->name('messages.read');
    Route::delete('/messages/message/{message}', [MessageController::class, 'destroy'])->name('messages.destroy');

    // CONFIG — Super Admin and Admin only.
    // Settings is open to every role (2026-10-30) — TSAs see only their own
    // personal Appearance (see SettingsController::index()); every other
    // settings action below stays admin-only.
    Route::get('/settings',        [SettingsController::class, 'index'])->name('settings');
    Route::post('/settings/theme', [SettingsController::class, 'saveTheme'])->name('settings.theme');

    Route::middleware('role:super_admin,admin')->group(function () {
        // Insights — explicit request, 2026-08-26: "that tab is make it
        // visible only to the admins." Grouped here (not with Analytics/
        // Charts above, which every signed-in user can already reach) even
        // though it's a MAIN-nav item, not a Config one — the sidebar link
        // itself is separately wrapped in an isAtLeastAdmin() check (see
        // layouts/app.blade.php), same two-layer belt-and-suspenders
        // pattern every other admin-only page in this app already uses.
        Route::get('/insights', [InsightsController::class, 'index'])->name('insights');

        // Leads Report's Active / Inactive product checklist.
        Route::post('/leads-report/product-status', [LeadsReportController::class, 'updateProductStatus'])->name('leads-report.product-status');

        Route::get('/tsa-management',             [TsaManagementController::class, 'index'])->name('tsa-management');
        Route::get('/tsa-management/pos-users',   [TsaManagementController::class, 'searchPosUsers'])->name('tsa-management.pos-users');
        Route::get('/tsa-management/tags',        [TsaManagementController::class, 'searchTags'])->name('tsa-management.tags');
        Route::post('/tsa-management/bulk',       [TsaManagementController::class, 'bulk'])->name('tsa-management.bulk');
        Route::post('/tsa-management/months',     [TsaManagementController::class, 'storeMonth'])->name('tsa-management.months.store');
        Route::post('/tsa-management',            [TsaManagementController::class, 'store'])->name('tsa-management.store');
        Route::put('/tsa-management/{tsaShift}',  [TsaManagementController::class, 'update'])->name('tsa-management.update');
        // Eye toggle — hide/show this TSA's row on every report page
        // (display only, 2026-10-15; see add_is_hidden_to_tsa_shifts_table).
        Route::post('/tsa-management/{tsaShift}/toggle-hidden', [TsaManagementController::class, 'toggleHidden'])->name('tsa-management.toggle-hidden');
        Route::delete('/tsa-management/{tsaShift}', [TsaManagementController::class, 'destroy'])->name('tsa-management.destroy');
        Route::post('/tsa-management/{id}/restore', [TsaManagementController::class, 'restore'])->name('tsa-management.restore');
        Route::patch('/tsa-management/{id}/last-day', [TsaManagementController::class, 'updateLastDay'])->name('tsa-management.last-day');
        Route::delete('/tsa-management/{id}/force', [TsaManagementController::class, 'forceDelete'])->name('tsa-management.force-delete');
        Route::post('/tsa-management/rest-days/{date}', [TsaManagementController::class, 'saveRestDays'])->name('tsa-management.rest-days');

        // Hub-styled entry point to the SAME controller/data/rules as
        // /tsa-management above — same pattern as hub.users below.
        Route::get('/hub/tsa-management', [TsaManagementController::class, 'hubIndex'])->name('hub.tsa-management');

        Route::get('/product-management',               [ProductManagementController::class, 'index'])->name('product-management');
        Route::get('/product-management/search-pos-products', [ProductManagementController::class, 'searchPosProducts'])->name('product-management.search-pos-products');
        Route::post('/product-management/bulk',          [ProductManagementController::class, 'bulk'])->name('product-management.bulk');
        Route::post('/product-management',               [ProductManagementController::class, 'store'])->name('product-management.store');
        Route::put('/product-management/{product}',      [ProductManagementController::class, 'update'])->name('product-management.update');
        Route::delete('/product-management/{product}',   [ProductManagementController::class, 'destroy'])->name('product-management.destroy');
        Route::post('/product-management/{id}/restore', [ProductManagementController::class, 'restore'])->name('product-management.restore');
        Route::delete('/product-management/{id}/force', [ProductManagementController::class, 'forceDelete'])->name('product-management.force-delete');
        Route::patch('/product-management/{product}/toggle-hidden', [ProductManagementController::class, 'toggleHidden'])->name('product-management.toggle-hidden');

        // Hub-styled entry point to the SAME controller/data/rules as
        // /product-management above — same pattern as hub.users below.
        Route::get('/hub/product-management', [ProductManagementController::class, 'hubIndex'])->name('hub.product-management');

        Route::get('/sync-health',       [SyncHealthController::class, 'index'])->name('sync-health');
        Route::post('/sync-health/retry', [SyncHealthController::class, 'retry'])->name('sync-health.retry');
        Route::post('/sync-health/reconcile-statuses', [SyncHealthController::class, 'reconcileStatuses'])->name('sync-health.reconcile-statuses');
        Route::post('/sync-health/backfill-duplicated-logistics', [SyncHealthController::class, 'backfillDuplicatedLogistics'])->name('sync-health.backfill-duplicated-logistics');

        Route::get('/audit-log',         [ActivityLogController::class, 'index'])->name('audit-log');

        Route::post('/settings',         [SettingsController::class, 'save'])->name('settings.save');
        Route::post('/settings/detect',  [SettingsController::class, 'detect'])->name('settings.detect');
        Route::post('/settings/clear',   [SettingsController::class, 'clear'])->name('settings.clear');
        Route::post('/settings/shifts',  [SettingsController::class, 'saveShifts'])->name('settings.shifts');
        Route::post('/settings/team-names', [SettingsController::class, 'saveTeamNames'])->name('settings.team-names');
        Route::post('/settings/page-access', [SettingsController::class, 'savePageAccess'])->name('settings.page-access');
        Route::post('/settings/drive',           [SettingsController::class, 'saveDrive'])->name('settings.drive.save');
        Route::post('/settings/drive/clear',     [SettingsController::class, 'clearDrive'])->name('settings.drive.clear');
        Route::post('/settings/drive/sync-now',  [SettingsController::class, 'syncDriveNow'])->name('settings.drive.sync-now');
        Route::get('/settings/drive/sync-status', [SettingsController::class, 'driveSyncStatus'])->name('settings.drive.sync-status');
        // Ported from call-tracker (merged into one app 2026-08-12) — folded
        // onto this same Settings page rather than a second one, since both
        // would otherwise edit the same underlying Pancake connection.
        Route::post('/settings/access-token',        [SettingsController::class, 'saveAccessToken'])->name('settings.access-token.save');
        Route::post('/settings/access-token/clear',  [SettingsController::class, 'clearAccessToken'])->name('settings.access-token.clear');

        Route::get('/user-management',                    [UserManagementController::class, 'index'])->name('user-management');
        Route::post('/user-management',                    [UserManagementController::class, 'store'])->name('user-management.store');
        Route::put('/user-management/{user}',               [UserManagementController::class, 'update'])->name('user-management.update');
        Route::patch('/user-management/{user}/toggle-active', [UserManagementController::class, 'toggleActive'])->name('user-management.toggle-active');
        Route::delete('/user-management/{user}',            [UserManagementController::class, 'destroy'])->name('user-management.destroy');

        // Hub-styled entry point to the SAME controller/data/rules as
        // /user-management above (explicit request, 2026-08-12) — a
        // separate view+route pair, not a separate feature, so there's only
        // ever one place these business rules live.
        Route::get('/hub/users',                    [UserManagementController::class, 'hubIndex'])->name('hub.users');
        Route::post('/hub/users/requests/{accessRequest}/accept', [\App\Http\Controllers\AccessRequestController::class, 'accept'])->name('hub.users.requests.accept');
        Route::post('/hub/users/requests/{accessRequest}/reject', [\App\Http\Controllers\AccessRequestController::class, 'reject'])->name('hub.users.requests.reject');
        Route::post('/hub/users',                    [UserManagementController::class, 'store'])->name('hub.users.store');
        Route::put('/hub/users/{user}',               [UserManagementController::class, 'update'])->name('hub.users.update');
        Route::patch('/hub/users/{user}/toggle-active', [UserManagementController::class, 'toggleActive'])->name('hub.users.toggle-active');
        Route::delete('/hub/users/{user}',            [UserManagementController::class, 'destroy'])->name('hub.users.destroy');
    });

    // Call Tracker — ported from the standalone call-tracker app (merged into
    // one Laravel app 2026-08-12). Fully qualified class names throughout
    // this group (not `use` imports at the top of this file) — several of
    // these short class names (DashboardController, TsaManagementController,
    // SyncHealthController, ActivityLogController) already collide with this
    // file's own existing imports above, which are a DIFFERENT set of
    // classes for TSD Reports' own unrelated pages.
    Route::prefix('calls')->name('calls.')->group(function () {
        Route::get('/', [\App\Http\Controllers\CallTracker\DashboardController::class, 'index'])->name('dashboard');
        Route::post('/sync', [\App\Http\Controllers\CallTracker\DashboardController::class, 'sync'])->name('dashboard.sync');
        Route::get('/sync/status', [\App\Http\Controllers\CallTracker\DashboardController::class, 'syncStatus'])->name('dashboard.sync.status');

        Route::get('/leads', [\App\Http\Controllers\CallTracker\LeadController::class, 'index'])->name('leads.index');
        // Registered BEFORE /leads/{lead} — otherwise Laravel's route
        // matching would treat "recently-called" as a {lead} route-model-
        // binding lookup and 404 (same reasoning the block below this one
        // already documents for its own ordering).
        Route::get('/leads/recently-called', [\App\Http\Controllers\CallTracker\LeadController::class, 'recentlyCalled'])->name('leads.recently-called');
        Route::get('/leads/{lead}', [\App\Http\Controllers\CallTracker\LeadController::class, 'show'])->name('leads.show');
        Route::get('/leads/{lead}/conversation', [\App\Http\Controllers\CallTracker\LeadController::class, 'conversation'])->name('leads.conversation');
        Route::post('/leads/{lead}/conversation/reply', [\App\Http\Controllers\CallTracker\LeadController::class, 'replyConversation'])->name('leads.conversation.reply');
        Route::get('/leads/{lead}/conversation-tags', [\App\Http\Controllers\CallTracker\LeadController::class, 'conversationTags'])->name('leads.conversation-tags');
        Route::get('/leads/{lead}/tags', [\App\Http\Controllers\CallTracker\LeadController::class, 'searchTags'])->name('leads.tags');
        Route::post('/leads/{lead}/disposition', [\App\Http\Controllers\CallTracker\LeadController::class, 'updateDisposition'])->name('leads.disposition');
        Route::get('/leads/{lead}/products', [\App\Http\Controllers\CallTracker\LeadController::class, 'searchProducts'])->name('leads.products');
        Route::post('/leads/{lead}/upsell', [\App\Http\Controllers\CallTracker\LeadController::class, 'addUpsell'])->name('leads.upsell');
        Route::delete('/leads/{lead}/items', [\App\Http\Controllers\CallTracker\LeadController::class, 'removeItem'])->name('leads.items.remove');
        Route::put('/leads/{lead}/items', [\App\Http\Controllers\CallTracker\LeadController::class, 'updateItem'])->name('leads.items.update');
        Route::post('/leads/{lead}/status', [\App\Http\Controllers\CallTracker\LeadController::class, 'updateStatus'])->name('leads.status');
        Route::post('/leads/{lead}/tags/remove', [\App\Http\Controllers\CallTracker\LeadController::class, 'removeTag'])->name('leads.tags.remove');
        Route::post('/leads/{lead}/tags/add', [\App\Http\Controllers\CallTracker\LeadController::class, 'addTag'])->name('leads.tags.add');
        Route::get('/leads/{lead}/staff', [\App\Http\Controllers\CallTracker\LeadController::class, 'searchStaff'])->name('leads.staff');
        Route::post('/leads/{lead}/assignee', [\App\Http\Controllers\CallTracker\LeadController::class, 'updateAssignee'])->name('leads.assignee');
        Route::post('/leads/{lead}/call-click', [\App\Http\Controllers\CallTracker\LeadController::class, 'logCallClick'])->name('leads.call-click');
        Route::post('/leads/{lead}/end-call', [\App\Http\Controllers\CallTracker\LeadController::class, 'endCall'])->name('leads.end-call');
        // Registered BEFORE the {lead}-parameterized routes below — otherwise
        // POST /leads/bulk/pin would match /leads/{lead}/pin first (with
        // {lead} implicitly bound to the literal string "bulk") and 404 on
        // route-model-binding instead of ever reaching bulkPin().
        Route::post('/leads/bulk/pin', [\App\Http\Controllers\CallTracker\LeadController::class, 'bulkPin'])->name('leads.bulk-pin');
        Route::post('/leads/bulk/transfer', [\App\Http\Controllers\CallTracker\LeadController::class, 'bulkTransfer'])->name('leads.bulk-transfer');
        Route::post('/leads/{lead}/pin', [\App\Http\Controllers\CallTracker\LeadController::class, 'togglePin'])->name('leads.pin');
        Route::post('/leads/{lead}/transfer', [\App\Http\Controllers\CallTracker\LeadController::class, 'transfer'])->name('leads.transfer');
        Route::get('/leads/{lead}/recordings', [\App\Http\Controllers\CallTracker\LeadController::class, 'recordings'])->name('leads.recordings');
        Route::get('/leads/{lead}/recordings/{fileId}/stream', [\App\Http\Controllers\CallTracker\LeadController::class, 'streamRecording'])->name('leads.recordings.stream');
        Route::get('/leads/{lead}/notes', [\App\Http\Controllers\CallTracker\LeadController::class, 'notes'])->name('leads.notes');
        Route::get('/leads/{lead}/history', [\App\Http\Controllers\CallTracker\LeadController::class, 'history'])->name('leads.history');
        Route::post('/leads/{lead}/notes', [\App\Http\Controllers\CallTracker\LeadController::class, 'updateNotes'])->name('leads.notes.update');
        Route::get('/leads/{lead}/delivery/provinces', [\App\Http\Controllers\CallTracker\LeadController::class, 'deliveryProvinces'])->name('leads.delivery.provinces');
        Route::get('/leads/{lead}/delivery/districts', [\App\Http\Controllers\CallTracker\LeadController::class, 'deliveryDistricts'])->name('leads.delivery.districts');
        Route::get('/leads/{lead}/delivery/communes', [\App\Http\Controllers\CallTracker\LeadController::class, 'deliveryCommunes'])->name('leads.delivery.communes');
        Route::post('/leads/{lead}/delivery', [\App\Http\Controllers\CallTracker\LeadController::class, 'updateDelivery'])->name('leads.delivery.update');

        Route::get('/api/notification-counts', [\App\Http\Controllers\CallTracker\NotificationController::class, 'counts'])->name('notifications.counts');
        // Auto-call (2026-10-26): the TSA's browser asks for its next lead to dial
        Route::get('/api/auto-call/next', [\App\Http\Controllers\CallTracker\AutoCallController::class, 'next'])->name('auto-call.next');
        // Smart callback reminders (2026-10-24)
        Route::get('/api/callback-reminders', [\App\Http\Controllers\CallTracker\CallbackReminderController::class, 'index'])->name('callback-reminders');
        Route::post('/leads/{lead}/callback-snooze', [\App\Http\Controllers\CallTracker\CallbackReminderController::class, 'snooze'])->name('leads.callback-snooze');
        Route::post('/tsa-status', [\App\Http\Controllers\CallTracker\TsaStatusController::class, 'update'])->name('tsa-status.update');
        Route::get('/api/own-status', [\App\Http\Controllers\CallTracker\TsaStatusController::class, 'own'])->name('tsa-status.own');
        // Daily Target countdown (2026-11-27)
        Route::get('/api/own-target', [\App\Http\Controllers\CallTracker\TsaStatusController::class, 'ownTarget'])->name('tsa-status.own-target');
        Route::post('/api/target-reward', [\App\Http\Controllers\CallTracker\TargetRewardController::class, 'claim'])->name('target-rewards.claim');
        // Admin cheers (2026-12-03): the TSA's bubble marks a cheer seen once it has played
        Route::post('/api/cheers/seen', [\App\Http\Controllers\CallTracker\TsaCheerController::class, 'seen'])->name('cheers.seen');

        // Opened to a TSA too (explicit follow-up, 2026-09-02: "i want tsa
        // can see access this tabs — dashboard, leads, call log") — Dashboard
        // (calls.dashboard) and Leads (calls.leads.index) were already
        // outside the admin-only group below and already self-scope for a
        // non-admin; Call Log needed the same treatment (moved out of the
        // group, controller scoped — see CallLogController::index()'s own
        // comment) since it previously showed every TSA's call activity
        // with no restriction at all.
        Route::get('/call-log', [\App\Http\Controllers\CallTracker\CallLogController::class, 'index'])->name('call-log');

        // Monitor TSA opened to TSAs too (explicit request, 2026-10-14: "the
        // MONITOR TSA PAGE change to visible too to every TSA (normal
        // users)") — read-only view + CSV export of the same on-screen data.
        // monitor.end-call stays in the admin-only group below: it changes
        // ANOTHER TSA's live status, not something a TSA should do to a peer.
        Route::get('/monitor', [\App\Http\Controllers\CallTracker\MonitorController::class, 'index'])->name('monitor');
        Route::get('/monitor/export', [\App\Http\Controllers\CallTracker\MonitorController::class, 'export'])->name('monitor.export');

        // /settings — reuses the one form/data, just rendered inside Call
        // Tracker's own layout (see SettingsController::index()'s $layout
        // logic and redirectToCaller()). Open to TSAs (2026-10-30) for their
        // own Appearance.
        Route::get('/settings', [SettingsController::class, 'index'])->name('settings');

        Route::middleware('role:super_admin,admin')->group(function () {
            // Target Rewards (2026-12-02): admins set the choices a TSA picks from on hitting the target
            Route::get('/target-rewards', [\App\Http\Controllers\CallTracker\TargetRewardController::class, 'index'])->name('target-rewards');
            Route::post('/target-rewards', [\App\Http\Controllers\CallTracker\TargetRewardController::class, 'store'])->name('target-rewards.store');
            Route::post('/target-rewards/toggle', [\App\Http\Controllers\CallTracker\TargetRewardController::class, 'toggle'])->name('target-rewards.toggle');
            // Streak setup on the page (2026-12-07): add / change / remove an N-day streak
            Route::post('/target-rewards/streaks', [\App\Http\Controllers\CallTracker\TargetRewardController::class, 'addStreak'])->name('target-rewards.streaks.store');
            Route::patch('/target-rewards/streaks/{days}', [\App\Http\Controllers\CallTracker\TargetRewardController::class, 'updateStreak'])->whereNumber('days')->name('target-rewards.streaks.update');
            Route::delete('/target-rewards/streaks/{days}', [\App\Http\Controllers\CallTracker\TargetRewardController::class, 'removeStreak'])->whereNumber('days')->name('target-rewards.streaks.destroy');
            Route::patch('/target-rewards/{targetReward}', [\App\Http\Controllers\CallTracker\TargetRewardController::class, 'update'])->name('target-rewards.update');
            Route::delete('/target-rewards/{targetReward}', [\App\Http\Controllers\CallTracker\TargetRewardController::class, 'destroy'])->name('target-rewards.destroy');
            Route::post('/target-rewards/claims/{claim}/given', [\App\Http\Controllers\CallTracker\TargetRewardController::class, 'markGiven'])->name('target-rewards.given');
            // Daily Target bubble, team total for admins (2026-12-01)
            Route::get('/api/team-target', [\App\Http\Controllers\CallTracker\TsaStatusController::class, 'teamTarget'])->name('tsa-status.team-target');
            // Admin cheers (2026-12-03): cheer one TSA from the bubble's team card
            Route::post('/api/cheers', [\App\Http\Controllers\CallTracker\TsaCheerController::class, 'send'])->name('cheers.send');
            // Partner cheers (2026-12-07): cheer a partner TSA from the Partners target card
            Route::post('/api/partner-cheers', [\App\Http\Controllers\CallTracker\PartnerCheerController::class, 'send'])->name('partner-cheers.send');
            Route::get('/tsa-management', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'index'])->name('tsa-management');
            Route::post('/tsa-management', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'store'])->name('tsa-management.store');
            Route::get('/tsa-management/pos-users', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'searchPosUsers'])->name('tsa-management.pos-users');
            // Declared before the {tsaShift} wildcard route below so
            // "toggle-auto-tagging" isn't swallowed as a route-model-binding
            // id — same reason pos-users above sits ahead of it too.
            Route::post('/tsa-management/toggle-auto-tagging', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'toggleAutoTagging'])->name('tsa-management.toggle-auto-tagging');
            // Same wildcard-collision reasoning as toggle-auto-tagging above.
            Route::post('/tsa-management/toggle-midnight-auto-logout', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'toggleMidnightAutoLogout'])->name('tsa-management.toggle-midnight-auto-logout');
            Route::post('/tsa-management/toggle-auto-call', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'toggleAutoCall'])->name('tsa-management.toggle-auto-call');
            Route::post('/tsa-management/toggle-smart-distribution', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'toggleSmartDistribution'])->name('tsa-management.toggle-smart-distribution');
            Route::post('/tsa-management/wrap-up-length', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'updateWrapUpLength'])->name('tsa-management.wrap-up-length');
            Route::post('/tsa-management/toggle-auto-sms', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'toggleAutoSms'])->name('tsa-management.toggle-auto-sms');
            Route::post('/tsa-management/{tsaShift}/test-sms', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'testSms'])->name('tsa-management.test-sms');
            Route::post('/tsa-management/sms-template/{product}', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'updateSmsTemplate'])->name('tsa-management.sms-template');
            Route::post('/tsa-management/{tsaShift}', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'update'])->name('tsa-management.update');
            Route::post('/tsa-management/{tsaShift}/regenerate-token', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'regenerateApiToken'])->name('tsa-management.regenerate-token');
            Route::post('/tsa-management/{tsaShift}/link-user', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'linkUser'])->name('tsa-management.link-user');
            Route::post('/tsa-management/{tsaShift}/unlink-user', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'unlinkUser'])->name('tsa-management.unlink-user');
            Route::get('/tsa-management/{tsaShift}/pair-candidates', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'pairCandidates'])->name('tsa-management.pair-candidates');
            Route::post('/tsa-management/{tsaShift}/pair', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'pair'])->name('tsa-management.pair');
            Route::post('/tsa-management/{tsaShift}/unpair', [\App\Http\Controllers\CallTracker\TsaManagementController::class, 'unpair'])->name('tsa-management.unpair');

            Route::get('/round-robin-setup', [\App\Http\Controllers\CallTracker\RoundRobinSetupController::class, 'index'])->name('round-robin-setup');
            Route::post('/round-robin-setup/{tsaShift}', [\App\Http\Controllers\CallTracker\RoundRobinSetupController::class, 'update'])->name('round-robin-setup.update');

            Route::post('/monitor/{tsa}/end-call', [\App\Http\Controllers\CallTracker\MonitorController::class, 'endCall'])->name('monitor.end-call');

            Route::get('/sync-health', [\App\Http\Controllers\CallTracker\SyncHealthController::class, 'index'])->name('sync-health');
            Route::get('/analytics', [\App\Http\Controllers\CallTracker\AnalyticsController::class, 'index'])->name('analytics');
            Route::get('/call-recordings', [\App\Http\Controllers\CallTracker\CallRecordingController::class, 'index'])->name('call-recordings');
            // {tsa}/{fileId}, not {recording} (explicit follow-up request,
            // 2026-09-05: "display the recordings in the gdrive") — this now
            // streams a real Google Drive file directly, not a local
            // CallRecording DB row; see CallRecordingController's own doc
            // comment on why that local pipeline was replaced.
            Route::get('/call-recordings/{tsa}/{fileId}/stream', [\App\Http\Controllers\CallTracker\CallRecordingController::class, 'stream'])->name('call-recordings.stream');
            Route::get('/tsa-logs', [\App\Http\Controllers\CallTracker\TsaStatusController::class, 'index'])->name('tsa-logs');
        });
    });

    // TSD Data Management — a new, standalone module (explicit request,
    // 2026-09-23: "create new module TSD DATA MANAGEMENT") alongside TSD
    // Leads Reports and TSD Call Tracker, same "own Hub card, own
    // prefix/layout" pattern as Call Tracker's own group above. Opened up
    // to TSAs too (explicit request, 2026-10-07: "make it the data
    // management module is visible for the TSA's (NORMAL USERS)") —
    // reverses the original 2026-09-23 admin-only decision above, EXCEPT
    // Cost Breakdown (real payroll/salary data), which stays behind its
    // own nested role:super_admin,admin gate further down, same "CONFIG
    // pages only" convention as line 85's own group. Projections/DSPPR/
    // Summary Sales Report/Expected Income are all now normal-accessible.
    //
    // Registered under a {dm} prefix (2026-10-29): /data/... is TSD's own
    // data, /partners/... is Partners Data Management — the same pages on a
    // separate database of PEAK.CO / M&J / MLC data, admin-only. See
    // App\Support\DataSet and App\Http\Middleware\DataManagementDataset;
    // URL::defaults() fills {dm} in, so route('data.*') needs no change.
    Route::prefix('{dm}')->where(['dm' => 'data|partners'])->name('data.')->middleware(['role:super_admin,admin,normal,guest', \App\Http\Middleware\DataManagementDataset::class, \App\Http\Middleware\DataManagementMonthLock::class])->group(function () {
        Route::get('/', fn (\Illuminate\Http\Request $request) => redirect(
            $request->session()->get(\App\Http\Middleware\DataManagementDataset::lastPageKey())
                ?? route(\App\Support\NormalUserPages::firstVisibleDataPage())
        ))->name('home');

        // Activity Log (explicit request, 2026-10-07: "can you add another
        // page that is ACTIVITY LOG? ... all activites in every page
        // should be recorded on that") — visible to normal users too
        // (unlike Cost Breakdown below), its own controller filters out
        // Cost Breakdown's own entries for anyone who isn't at least an
        // admin. Registered early/outside any per-page concern since it
        // reads across all 5 pages at once, not scoped to one.
        Route::get('/activity-log', [\App\Http\Controllers\DataManagement\ActivityLogController::class, 'index'])->name('activity-log');
        Route::post('/sync-now', [\App\Http\Controllers\DataManagement\PartnerSyncController::class, 'store'])->name('partners-sync');

        // Tally Checker (explicit request, 2026-10-12: "add TALLY CHECKER
        // BUTTON ... show is all tally in the expected income, summary
        // sales report, leads report module") — AJAX JSON endpoint only,
        // triggered from Expected Income's own topbar button into a modal;
        // no dedicated page. See TallyCheckerController's own class doc
        // comment for exactly what it checks and why.
        Route::get('/tally-checker', [\App\Http\Controllers\DataManagement\TallyCheckerController::class, 'check'])->name('tally-checker');

        Route::get('/projections', [\App\Http\Controllers\DataManagement\ProjectionController::class, 'index'])->name('projections');
        // /rates registered BEFORE the {projectionColumn} wildcard — PATCH
        // routes match in registration order, and the wildcard would
        // otherwise swallow "rates" as a (non-existent) column id, 404ing
        // via silent route-model-binding failure instead of ever reaching
        // updateRates().
        Route::patch('/projections/rates', [\App\Http\Controllers\DataManagement\ProjectionController::class, 'updateRates'])->name('projections.update-rates');
        // Custom rows (explicit request, 2026-09-26: "add like + icon on
        // Selling And Marketing and Operating Costs") — registered before
        // the {projectionColumn} wildcard for the same reason /rates is.
        Route::post('/projections/custom-rows', [\App\Http\Controllers\DataManagement\ProjectionController::class, 'storeCustomRow'])->name('projections.custom-rows.store');
        Route::delete('/projections/custom-rows/{projectionCustomRow}', [\App\Http\Controllers\DataManagement\ProjectionController::class, 'destroyCustomRow'])->name('projections.custom-rows.destroy');
        // Shared row drag-reorder (explicit request, 2026-10-02: "can you
        // make the row can be draggable and can change the position by
        // other row") — ONE endpoint for every Selling/Operating row,
        // built-in or custom, on EITHER page (Projections and Expected
        // Income both read the same shared order, see App\Support\RowOrder)
        // — registered before the {projectionColumn} wildcard for the same
        // reason /rates and /custom-rows already are.
        Route::patch('/rows/reorder', [\App\Http\Controllers\DataManagement\ProjectionController::class, 'reorderRows'])->name('rows.reorder');
        Route::patch('/projections/{projectionColumn}', [\App\Http\Controllers\DataManagement\ProjectionController::class, 'updateColumn'])->name('projections.update-column');

        // DSPPR - TSM Report (explicit request, 2026-09-24: "create this
        // page like DSPPR - TSM REPORT ... it is next to the projections
        // page") — one row per product per day, auto-saved the same
        // debounced-PATCH-per-field convention as Projections above.
        Route::get('/dsppr', [\App\Http\Controllers\DataManagement\DsPprReportController::class, 'index'])->name('dsppr');
        // TIKTOK ORDERS row (explicit request, 2026-10-05) — manual-only,
        // no real Product behind it, see DsPprReportController's own doc
        // comment on updateTiktok(). Keyed by date alone, not product.
        // MUST be registered BEFORE dsppr.update below — {product}/{date}
        // would otherwise greedily match /dsppr/tiktok/{date} first (with
        // product="tiktok"), 404ing on implicit Product route-model
        // binding before this route is ever reached (route order, not
        // path specificity, decides the match here).
        Route::patch('/dsppr/tiktok/{date}', [\App\Http\Controllers\DataManagement\DsPprReportController::class, 'updateTiktok'])->name('dsppr.update-tiktok');
        // Per-date lock for the daily-entry table (explicit follow-up,
        // 2026-10-07: "i want to make it per date like the lock icon is
        // in the dates right side" — reverses the earlier same-day
        // "one lock for the whole table" decision) — see
        // DsPprLockedDate's own doc comment. Same "MUST be registered
        // BEFORE dsppr.update" ordering reason as update-tiktok above —
        // /dsppr/lock/{date} would otherwise greedily match
        // /dsppr/{product}/{date} first (product="lock"), 404ing on
        // implicit Product route-model binding before this route is ever
        // reached.
        Route::patch('/dsppr/lock/{date}', [\App\Http\Controllers\DataManagement\DsPprReportController::class, 'toggleLock'])->name('dsppr.toggle-lock');
        // PATCH by (product, date), not a {dsPprEntry} id — a cell with
        // nothing typed into it yet has no row to bind to at all (unlike
        // Projections' fixed, pre-seeded columns), so this upserts via
        // DsPprEntry::updateOrCreate() instead of route-model binding.
        Route::patch('/dsppr/{product}/{date}', [\App\Http\Controllers\DataManagement\DsPprReportController::class, 'update'])->name('dsppr.update');
        // Product combining (explicit request, 2026-09-26: "drag the TO-01
        // to TO-02 ... it will reflect it to the expected income") — DSPPR
        // is the only place a group is CREATED; Expected Income just
        // reflects whatever groups already exist.
        Route::post('/product-groups', [\App\Http\Controllers\DataManagement\DsPprReportController::class, 'storeGroup'])->name('product-groups.store');
        Route::delete('/product-groups/{productGroup}', [\App\Http\Controllers\DataManagement\DsPprReportController::class, 'destroyGroup'])->name('product-groups.destroy');
        // Adding a 3rd+ product to an already-combined row (explicit
        // follow-up, 2026-09-26: "what about more than 2 combine").
        Route::post('/product-groups/{productGroup}/members', [\App\Http\Controllers\DataManagement\DsPprReportController::class, 'addToGroup'])->name('product-groups.add-member');

        // Summary Sales Report (explicit request, 2026-09-24: "add page
        // summary sales report in data management ... auto based on the
        // current team and tsa") — rows are the app's own real TsaShift
        // records, grouped by team; no admin row management routes
        // anymore (that's TSA Management's job).
        Route::get('/tsa-sales', [\App\Http\Controllers\DataManagement\TsaSalesReportController::class, 'index'])->name('tsa-sales');
        // Per-date lock (explicit request, 2026-10-07: "add lock icon
        // like in the dsppr") — MUST be registered BEFORE
        // tsa-sales.update-entry below, same reason DSPPR's own
        // dsppr.toggle-lock had to move ahead of dsppr.update:
        // /tsa-sales/lock/{date} would otherwise greedily match
        // /tsa-sales/{tsaShift}/{date} first (tsaShift="lock"), 404ing on
        // implicit TsaShift route-model binding before this route is
        // ever reached.
        Route::patch('/tsa-sales/lock/{date}', [\App\Http\Controllers\DataManagement\TsaSalesReportController::class, 'toggleLock'])->name('tsa-sales.toggle-lock');
        Route::patch('/tsa-sales/{tsaShift}/{date}', [\App\Http\Controllers\DataManagement\TsaSalesReportController::class, 'updateEntry'])->name('tsa-sales.update-entry');
        // TikTok Upsell section (explicit request, 2026-10-05) — separate
        // manual-entry roster/table, see TsaSalesReportController's own
        // doc comment on updateTiktokEntry().
        Route::patch('/tsa-sales/tiktok/{tsaShift}/{date}', [\App\Http\Controllers\DataManagement\TsaSalesReportController::class, 'updateTiktokEntry'])->name('tsa-sales.update-tiktok-entry');

        // Expected Income 2026 (explicit request, 2026-09-26: "analyze this
        // expected income and add it to the data management module") — one
        // month-to-date P&L summary row per product, grouped by the app's
        // real teams. PATCH by (product, month), not a {expectedIncomeEntry}
        // id — same reasoning as DSPPR's own route above (a cell with
        // nothing typed into it yet has no row to bind to).
        Route::get('/expected-income', [\App\Http\Controllers\DataManagement\ExpectedIncomeController::class, 'index'])->name('expected-income');
        // TikTok's 2 fixed cards (explicit request, 2026-10-05) — MUST be
        // registered BEFORE expected-income.update below, same route-
        // ordering gotcha root-caused in DsPprReportController: Laravel
        // matches REGISTRATION ORDER, not path specificity, so the generic
        // {product}/{date} route would otherwise swallow /expected-income/
        // tiktok/{cardKey}/... as product="tiktok" and 404 on implicit
        // Product binding before this route is ever reached. Segment order
        // {cardKey}/{tsaShift}/{date} must also match updateTiktok()'s own
        // parameter order exactly (same positional-binding pitfall as
        // expected-income.update-tsa's own doc comment below).
        // Partners' Expected Shared Income % (2026-10-31) — before the
        // generic {product}/{date} route for the same ordering reason.
        Route::patch('/expected-income/overall-label', [\App\Http\Controllers\DataManagement\ExpectedIncomeController::class, 'updateOverallLabel'])->name('expected-income.overall-label');
        Route::patch('/expected-income/share-rate', [\App\Http\Controllers\DataManagement\ExpectedIncomeController::class, 'updateShareRate'])->name('expected-income.share-rate');
        Route::patch('/expected-income/tiktok/{cardKey}/{tsaShift}/{date}', [\App\Http\Controllers\DataManagement\ExpectedIncomeController::class, 'updateTiktok'])->name('expected-income.update-tiktok');
        Route::patch('/expected-income/{product}/{date}', [\App\Http\Controllers\DataManagement\ExpectedIncomeController::class, 'update'])->name('expected-income.update');
        // Separate endpoint for a custom row's own value (explicit request,
        // 2026-09-28: a row added via Projections' + icon "automatically
        // added to the expected income rows") — its key is dynamic (any
        // row an admin has added on Projections), unlike update()'s fixed
        // whitelisted field names above, so it's validated generically by
        // key/value instead — same "key/value PATCH, not a named field per
        // row" convention as ProjectionController::updateRates().
        Route::patch('/expected-income/{product}/{date}/custom-row', [\App\Http\Controllers\DataManagement\ExpectedIncomeController::class, 'updateCustomRow'])->name('expected-income.update-custom-row');
        // Per-TSA variants (explicit request, 2026-09-30: "change the
        // dates into per TSA and per team") — separate named routes rather
        // than an optional {tsa?} segment mixed into the two above, so a
        // product-level save (tsa_id NULL, the "ALL" view's own cards)
        // never has to reason about a route parameter it doesn't have.
        // {date} BEFORE {tsaShift} in the URL — root-caused live,
        // 2026-09-30: Laravel's ControllerDispatcher resolves a
        // controller method's arguments PURELY by ARRAY POSITION (route
        // segment order), not by matching parameter NAMES — it only skips
        // re-resolving a class type that's already present in that array,
        // it never reorders the array to match the method's own parameter
        // order. A route ordered {tsaShift}/{date} silently fed the
        // resolved TsaShift MODEL into update()'s own string $date
        // argument (and the date string into $tsaShift), a TypeError only
        // caught at runtime — the URL's own segment order must always
        // match update()/updateCustomRow()'s own (Product, string $date,
        // ?TsaShift $tsaShift) parameter order exactly.
        Route::patch('/expected-income/{product}/{date}/tsa/{tsaShift}', [\App\Http\Controllers\DataManagement\ExpectedIncomeController::class, 'update'])->name('expected-income.update-tsa');
        Route::patch('/expected-income/{product}/{date}/tsa/{tsaShift}/custom-row', [\App\Http\Controllers\DataManagement\ExpectedIncomeController::class, 'updateCustomRow'])->name('expected-income.update-custom-row-tsa');
        // Live refresh for the top "Telesales Expected Performance" row
        // (explicit request, 2026-09-30: it pools EVERY TSA/team's own
        // entries — see buildSummary()'s own doc comment — so no single
        // scroller's client-side re-sum can keep it live; the page re-asks
        // the server for fresh totals after every autosave instead).
        Route::get('/expected-income/summary', [\App\Http\Controllers\DataManagement\ExpectedIncomeController::class, 'summary'])->name('expected-income.summary');
        // Actual Income (2026-10-21) — Expected Income's page with the
        // revenue split by real Pancake order status. Read-only.
        Route::get('/actual-income', [\App\Http\Controllers\DataManagement\ActualIncomeController::class, 'index'])->name('actual-income');
        // Automated-but-editable Number of Orders / Product Cost /
        // Fulfillment Fee per TSA product card (2026-11-17).
        Route::patch('/actual-income/{product}/{date}/tsa/{tsaShift}', [\App\Http\Controllers\DataManagement\ActualIncomeController::class, 'updateOverride'])->name('actual-income.update-tsa');

        // Cost Breakdown (explicit request, 2026-09-29: "add new page in
        // data management (COST BREAKDOWN)") — admin-only within the
        // Data Management module (explicit request, 2026-10-07: "for the
        // tsa's the cost breakdown is not visible to them only
        // [projections, dsppr, summary sales report, and expected
        // income]" — real payroll/salary data, unlike those 4 pages). The
        // top salary/org section (roles) and the bottom per-TSA cost-
        // allocation table each get their own PATCH endpoint, same "one
        // row/cell at a time, debounced auto-save" convention as every
        // other page in this module. /roles/{costBreakdownRole} and
        // /pools/{costBreakdownPool} both bind to real, pre-seeded rows
        // (CostBreakdownRole::ensureSeeded()/CostBreakdownPool::
        // ensureSeeded(), called from the controller's own index()) —
        // unlike DSPPR/Expected Income's own cell routes, there's always
        // a row to bind to here, so plain route-model binding works
        // rather than an upsert-by-(product,date) pattern.
        Route::middleware('role:super_admin,admin')->group(function () {
            // TSD Overall Performance (2026-11-04): SH E-COM x Partners, TSD only.
            Route::post('/tsa-sales-month-lock', [\App\Http\Controllers\DataManagement\TsaSalesReportController::class, 'lockMonth'])->name('tsa-sales.lock-month');
            Route::delete('/tsa-sales-month-lock', [\App\Http\Controllers\DataManagement\TsaSalesReportController::class, 'unlockMonth'])->name('tsa-sales.unlock-month');
            Route::get('/overall/projections', [\App\Http\Controllers\DataManagement\OverallPerformanceController::class, 'projections'])->name('overall.projections');
            Route::get('/overall/sales-summary', [\App\Http\Controllers\DataManagement\OverallPerformanceController::class, 'salesSummary'])->name('overall.sales-summary');
            Route::get('/overall/expected-income', [\App\Http\Controllers\DataManagement\OverallPerformanceController::class, 'expectedIncome'])->name('overall.expected-income');
            Route::get('/cost-breakdown', [\App\Http\Controllers\DataManagement\CostBreakdownController::class, 'index'])->name('cost-breakdown');
            // Add Cost Breakdown for a month (copies last month) — 2026-10-15.
            Route::post('/cost-breakdown/months', [\App\Http\Controllers\DataManagement\CostBreakdownController::class, 'storeMonth'])->name('cost-breakdown.months.store');
            // Add/remove a role (explicit request, 2026-10-03: "i want you to
            // add role") — registered before the {costBreakdownRole} PATCH
            // below, same "static segment before the wildcard" convention
            // /rates and /custom-rows already follow on Projections (POST
            // here is a different HTTP verb than that PATCH anyway, but kept
            // consistent with that convention regardless).
            Route::post('/cost-breakdown/roles', [\App\Http\Controllers\DataManagement\CostBreakdownController::class, 'storeRole'])->name('cost-breakdown.roles.store');
            Route::delete('/cost-breakdown/roles/{costBreakdownRole}', [\App\Http\Controllers\DataManagement\CostBreakdownController::class, 'destroyRole'])->name('cost-breakdown.roles.destroy');
            Route::patch('/cost-breakdown/roles/{costBreakdownRole}', [\App\Http\Controllers\DataManagement\CostBreakdownController::class, 'updateRole'])->name('cost-breakdown.update-role');
            Route::patch('/cost-breakdown/pools/{costBreakdownPool}', [\App\Http\Controllers\DataManagement\CostBreakdownController::class, 'updatePool'])->name('cost-breakdown.update-pool');
            // {tsaShift}, not {costBreakdownTsaEntry} — the view keys every
            // input by the real TSA (tsa_id), never the entry row's own id,
            // since a TSA with nothing typed yet has no CostBreakdownTsaEntry
            // row at all; same upsert-by-real-key convention as DSPPR/Expected
            // Income's own {product}/{date} routes.
            Route::patch('/cost-breakdown/tsa/{tsaShift}', [\App\Http\Controllers\DataManagement\CostBreakdownController::class, 'updateTsaEntry'])->name('cost-breakdown.update-tsa-entry');
            // Per-product "has cost" checkbox on the Cost Allocation Per TSA
            // table's own column headers (explicit request, 2026-09-30: "user
            // only can identify what product that has cost") — {product}, not
            // a Cost Breakdown model, since this flag lives on the real
            // Product record itself (shared with every other page that reads
            // Product, not scoped to this page alone).
            Route::patch('/cost-breakdown/products/{product}/has-cost-allocation', [\App\Http\Controllers\DataManagement\CostBreakdownController::class, 'updateProductHasCostAllocation'])->name('cost-breakdown.update-product-has-cost-allocation');
            // Whole-table lock toggle (explicit request, 2026-10-07: "add lock
            // icon in every table ... like in the projections page") — {table}
            // is the short key (salary/pools/tsa), validated against
            // CostBreakdownController::LOCK_TABLES, not a model binding.
            Route::patch('/cost-breakdown/lock/{table}', [\App\Http\Controllers\DataManagement\CostBreakdownController::class, 'toggleLock'])->name('cost-breakdown.toggle-lock');

            // Actual Cost Breakdown (2026-11-09: "same as in the cost
            // breakdown page") — the same controller and view on its own
            // rows (CostBreakdownVariant::ACTUAL, picked by route name in
            // DataManagementDataset). Feeds no other page.
            Route::prefix('/actual-cost-breakdown')->name('actual-cost-breakdown')->controller(\App\Http\Controllers\DataManagement\CostBreakdownController::class)->group(function () {
                Route::get('/', 'index');
                Route::post('/months', 'storeMonth')->name('.months.store');
                Route::post('/copy-from-budget', 'copyFromBudget')->name('.copy-from-budget');
                Route::post('/roles', 'storeRole')->name('.roles.store');
                Route::delete('/roles/{costBreakdownRole}', 'destroyRole')->name('.roles.destroy');
                Route::patch('/roles/{costBreakdownRole}', 'updateRole')->name('.update-role');
                Route::patch('/pools/{costBreakdownPool}', 'updatePool')->name('.update-pool');
                Route::patch('/tsa/{tsaShift}', 'updateTsaEntry')->name('.update-tsa-entry');
                Route::patch('/products/{product}/has-cost-allocation', 'updateProductHasCostAllocation')->name('.update-product-has-cost-allocation');
                Route::patch('/lock/{table}', 'toggleLock')->name('.toggle-lock');
            });

            // Product Costs (explicit request, 2026-11-04): the sheet's
            // Variation id -> Product Costs list. Admin-only because it is
            // margin data, same reasoning as Cost Breakdown above.
            // Lock closed months (2026-11-23) — see DataManagementMonthLock.
            Route::get('/month-locks', [\App\Http\Controllers\DataManagement\MonthLockController::class, 'index'])->name('month-locks');
            Route::post('/month-locks', [\App\Http\Controllers\DataManagement\MonthLockController::class, 'store'])->name('month-locks.store');
            Route::delete('/month-locks', [\App\Http\Controllers\DataManagement\MonthLockController::class, 'destroy'])->name('month-locks.destroy');

            Route::get('/product-costs', [\App\Http\Controllers\DataManagement\ProductCostController::class, 'index'])->name('product-costs');
            Route::post('/product-costs', [\App\Http\Controllers\DataManagement\ProductCostController::class, 'store'])->name('product-costs.store');
            Route::patch('/product-costs/lock', [\App\Http\Controllers\DataManagement\ProductCostController::class, 'toggleLock'])->name('product-costs.toggle-lock');
            Route::patch('/product-costs/{productCost}', [\App\Http\Controllers\DataManagement\ProductCostController::class, 'update'])->name('product-costs.update');
            Route::delete('/product-costs/{productCost}', [\App\Http\Controllers\DataManagement\ProductCostController::class, 'destroy'])->name('product-costs.destroy');
        });
    });

    // TSD Archiving System (explicit request, 2026-10-19: "create another
    // module TSD ARCHIVING SYSTEM" — department structure chart, file
    // uploads, live view of TSAs running sales). Same "own Hub card, own
    // prefix/layout" pattern as Data Management above. Admin-only for now:
    // it holds HR records (contracts, IDs, phone numbers).
    Route::prefix('archive')->name('archive.')->middleware('role:super_admin,admin')->group(function () {
        Route::get('/', [\App\Http\Controllers\Archive\OverviewController::class, 'index'])->name('overview');
        Route::get('/org-chart', [\App\Http\Controllers\Archive\OrgChartController::class, 'index'])->name('org-chart');
        Route::patch('/org-chart/connect', [\App\Http\Controllers\Archive\OrgChartController::class, 'connect'])->name('org-chart.connect');
        Route::patch('/org-chart/disconnect', [\App\Http\Controllers\Archive\OrgChartController::class, 'disconnect'])->name('org-chart.disconnect');
        Route::patch('/org-chart/position', [\App\Http\Controllers\Archive\OrgChartController::class, 'position'])->name('org-chart.position');
        Route::post('/org-chart/reset-layout', [\App\Http\Controllers\Archive\OrgChartController::class, 'resetLayout'])->name('org-chart.reset');
        Route::get('/scoreboard', [\App\Http\Controllers\Archive\LiveTsaController::class, 'index'])->name('live-tsa');
        Route::get('/activity-log', [\App\Http\Controllers\Archive\ActivityLogController::class, 'index'])->name('activity-log');

        Route::post('/undo/{token}', \App\Http\Controllers\Archive\UndoController::class)->name('undo');
        Route::post('/people/bulk', [\App\Http\Controllers\Archive\PeopleBulkController::class, 'update'])->name('people.bulk');
        Route::post('/people/{employee}/merge', [\App\Http\Controllers\Archive\PeopleMergeController::class, 'merge'])->name('people.merge');
        Route::get('/teams', [\App\Http\Controllers\Archive\DepartmentController::class, 'index'])->name('departments');
        Route::post('/teams', [\App\Http\Controllers\Archive\DepartmentController::class, 'store'])->name('departments.store');
        Route::put('/teams/{department}', [\App\Http\Controllers\Archive\DepartmentController::class, 'update'])->name('departments.update');
        Route::patch('/teams/{department}/archive', [\App\Http\Controllers\Archive\DepartmentController::class, 'archive'])->name('departments.archive');
        Route::patch('/teams/{department}/restore', [\App\Http\Controllers\Archive\DepartmentController::class, 'restore'])->name('departments.restore');
        Route::post('/teams/{department}/head', [\App\Http\Controllers\Archive\OrgActionController::class, 'setHead'])->name('departments.head');
        Route::post('/teams/{department}/members', [\App\Http\Controllers\Archive\OrgActionController::class, 'addMembers'])->name('departments.members');
        Route::patch('/people/{employee}/move', [\App\Http\Controllers\Archive\OrgActionController::class, 'move'])->name('people.move');
        Route::patch('/people/{employee}/remove-from-team', [\App\Http\Controllers\Archive\OrgActionController::class, 'removeFromTeam'])->name('people.remove-from-team');

        Route::get('/people', [\App\Http\Controllers\Archive\EmployeeController::class, 'index'])->name('people');
        Route::post('/people', [\App\Http\Controllers\Archive\EmployeeController::class, 'store'])->name('people.store');
        Route::get('/people/{employee}', [\App\Http\Controllers\Archive\EmployeeController::class, 'show'])->name('people.show');
        Route::get('/people/{employee}/photo', [\App\Http\Controllers\Archive\EmployeeController::class, 'photo'])->name('people.photo');
        Route::post('/people/{employee}/photo', [\App\Http\Controllers\Archive\EmployeeController::class, 'updatePhoto'])->name('people.photo.update');
        Route::delete('/people/{employee}/photo', [\App\Http\Controllers\Archive\EmployeeController::class, 'destroyPhoto'])->name('people.photo.destroy');
        Route::put('/people/{employee}', [\App\Http\Controllers\Archive\EmployeeController::class, 'update'])->name('people.update');
        Route::patch('/people/{employee}/manpower', [\App\Http\Controllers\Archive\EmployeeController::class, 'updateManpower'])->name('people.manpower');
        Route::delete('/people/{employee}', [\App\Http\Controllers\Archive\EmployeeController::class, 'destroy'])->name('people.destroy');
        Route::patch('/people/{employee}/reinstate', [\App\Http\Controllers\Archive\RecordsController::class, 'reinstate'])->name('people.reinstate');

        Route::get('/documents', [\App\Http\Controllers\Archive\DocumentController::class, 'index'])->name('documents');
        Route::post('/documents', [\App\Http\Controllers\Archive\DocumentController::class, 'store'])->name('documents.store');
        Route::put('/documents/{document}', [\App\Http\Controllers\Archive\DocumentController::class, 'update'])->name('documents.update');
        Route::get('/documents/{document}/download', [\App\Http\Controllers\Archive\DocumentController::class, 'download'])->name('documents.download');
        Route::get('/documents/{document}/preview', [\App\Http\Controllers\Archive\DocumentController::class, 'preview'])->name('documents.preview');
        Route::delete('/documents/{document}', [\App\Http\Controllers\Archive\DocumentController::class, 'destroy'])->name('documents.destroy');
        Route::patch('/documents/{id}/restore', [\App\Http\Controllers\Archive\DocumentController::class, 'restore'])->whereNumber('id')->name('documents.restore');
        Route::delete('/documents/{id}/force', [\App\Http\Controllers\Archive\DocumentController::class, 'forceDestroy'])->whereNumber('id')->name('documents.force-destroy');

        Route::get('/records', [\App\Http\Controllers\Archive\RecordsController::class, 'index'])->name('records');

        Route::post('/people/sync', [\App\Http\Controllers\Archive\EmployeeController::class, 'sync'])->name('people.sync');

        Route::post('/coaching', [\App\Http\Controllers\Archive\CoachingController::class, 'store'])->name('coaching.store');
        Route::put('/coaching/{record}', [\App\Http\Controllers\Archive\CoachingController::class, 'update'])->name('coaching.update');
        Route::patch('/coaching/{record}/acknowledge', [\App\Http\Controllers\Archive\CoachingController::class, 'acknowledge'])->name('coaching.acknowledge');
        Route::delete('/coaching/{record}', [\App\Http\Controllers\Archive\CoachingController::class, 'destroy'])->name('coaching.destroy');

        Route::get('/performance', [\App\Http\Controllers\Archive\PerformanceController::class, 'index'])->name('performance');

        Route::post('/people/{employee}/events', [\App\Http\Controllers\Archive\EmployeeController::class, 'storeEvent'])->name('people.events.store');
        Route::delete('/people/{employee}/events/{event}', [\App\Http\Controllers\Archive\EmployeeController::class, 'destroyEvent'])->name('people.events.destroy');


        Route::get('/incidents', [\App\Http\Controllers\Archive\IncidentController::class, 'index'])->name('incidents');
        Route::post('/incidents', [\App\Http\Controllers\Archive\IncidentController::class, 'store'])->name('incidents.store');
        Route::put('/incidents/{incident}', [\App\Http\Controllers\Archive\IncidentController::class, 'update'])->name('incidents.update');
        Route::delete('/incidents/{incident}', [\App\Http\Controllers\Archive\IncidentController::class, 'destroy'])->name('incidents.destroy');

        Route::get('/documented-process', [\App\Http\Controllers\Archive\LibraryController::class, 'index'])->name('library');
        Route::get('/documented-process/{folder}', [\App\Http\Controllers\Archive\LibraryController::class, 'folder'])->name('library.folder');
        Route::get('/documented-process/{folder}/f/{subfolder}', [\App\Http\Controllers\Archive\LibraryController::class, 'folder'])->name('library.subfolder');
        Route::post('/documented-process/{folder}/subfolders', [\App\Http\Controllers\Archive\LibraryController::class, 'storeSubfolder'])->name('library.subfolders.store');
        Route::patch('/documented-process/subfolders/{subfolder}', [\App\Http\Controllers\Archive\LibraryController::class, 'renameSubfolder'])->name('library.subfolders.rename');
        Route::delete('/documented-process/subfolders/{subfolder}', [\App\Http\Controllers\Archive\LibraryController::class, 'destroySubfolder'])->name('library.subfolders.destroy');
        Route::post('/documented-process', [\App\Http\Controllers\Archive\LibraryController::class, 'store'])->name('library.store');
        Route::get('/documented-process/page/{item}', [\App\Http\Controllers\Archive\LibraryController::class, 'show'])->name('library.show');
        Route::put('/documented-process/page/{item}', [\App\Http\Controllers\Archive\LibraryController::class, 'update'])->name('library.update');
        Route::patch('/documented-process/page/{item}/restore/{version}', [\App\Http\Controllers\Archive\LibraryController::class, 'restore'])->whereNumber('version')->name('library.restore');
        Route::patch('/documented-process/page/{item}/archive', [\App\Http\Controllers\Archive\LibraryController::class, 'archive'])->name('library.archive');
        Route::patch('/documented-process/page/{item}/unarchive', [\App\Http\Controllers\Archive\LibraryController::class, 'unarchive'])->name('library.unarchive');
        Route::delete('/documented-process/page/{item}', [\App\Http\Controllers\Archive\LibraryController::class, 'destroy'])->name('library.destroy');
        Route::post('/performance/generate', [\App\Http\Controllers\Archive\PerformanceController::class, 'generate'])->name('performance.generate');
    });
});
