{{-- Lead detail content — shared by the full-page view (calls/leads/show.blade.php,
     kept for direct links/bookmarks) and the modal popup (opened from the Leads
     table via openLeadModal(), see calls.js). Redesigned 2026-08-25 (explicit
     request: "same UI as in the POS ... pop up like a modal") after Pancake's own
     order popup — a wide two-column layout (order/product left, customer/activity
     right) instead of the old single dl-based Details card.

     Expects $lead (with product/tsa/calledBy/activities.user already loaded) and
     $order — the matching row in the separate TSD Reports `orders` table (same
     pancake_order_id, a different local sync pipeline than Leads — see
     LeadController::show()'s own comment), used only for the product/price card
     below since Lead itself never stores an amount. Null when that order hasn't
     synced locally yet — the card just falls back to the Product catalog name
     with no price rather than erroring. --}}
@php
    // A due callback is fully manageable by ANY TSA, not just its owner
    // (explicit follow-up, 2026-09-14: "it should be like this view in
    // callbacks in all tsa" — a TSA opening a shared callback from the
    // Callbacks page should see the exact same fully-editable modal shown
    // here, able to log the call/add tags/edit delivery/Save, not a
    // stripped-down read-only version). Matches
    // LeadController::canAccess()'s own definition exactly — including its
    // 2026-09-22 extension for Unanswered Calls (a lead matching
    // UNANSWERED_CALLS_TRIGGER_KEYWORDS, shared the same way, can have no
    // callback_at at all — see that method's own doc comment) — so a lead
    // is either fully manageable here or not viewable at all via
    // show()/history(), never a confusing in-between.
    $unansweredCallsKeywords = ['unattended', 'not answering', 'invalid number'];
    $canManage = auth()->user()->isAtLeastAdmin()
        || $lead->tsa_id === auth()->user()->tsa_id
        || ($lead->callback_at !== null && $lead->callback_at->lte(now()))
        || ($lead->disposition !== null && collect($unansweredCallsKeywords)->contains(fn ($kw) => stripos($lead->disposition, $kw) !== false));
    $statusStyles = [
        'called'     => 'bg-emerald-100 dark:bg-emerald-900/40 text-emerald-700 dark:text-emerald-400',
        'assigned'   => 'bg-sky-100 dark:bg-sky-900/40 text-sky-700 dark:text-sky-400',
        'unassigned' => 'bg-slate-100 dark:bg-slate-700 text-slate-500 dark:text-slate-400',
    ];
@endphp

<div class="flex items-center justify-between gap-4 px-6 py-4 border-b border-slate-100 dark:border-slate-800 shrink-0">
    <div class="min-w-0">
        <h2 class="text-lg font-bold text-slate-800 dark:text-slate-100 truncate">{{ $lead->customer_name ?: 'Unnamed customer' }}</h2>
        <p class="text-xs font-mono text-slate-400">Order #{{ $lead->pancake_order_id }}</p>
    </div>
    <span class="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-bold uppercase tracking-wide shrink-0 {{ $statusStyles[$lead->status] ?? 'bg-slate-100 dark:bg-slate-700 text-slate-500 dark:text-slate-400' }}">
        {{ str($lead->status)->replace('_', ' ') }}
    </span>
</div>

<div class="flex-1 overflow-y-auto p-6">
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 space-y-5">
            {{-- Product card — same "photo box + name + price" shape as Pancake's
                 own order-item card, using whatever the local Order sync already
                 has (bundle_description/base_product/amount) rather than a live
                 Pancake fetch (explicit scope decision, 2026-08-25). A generic
                 package icon stands in for a real product photo — this app has
                 never stored Pancake's own product images locally. --}}
            @if(!empty($liveOrder['items']))
            {{-- Every real line item, live from Pancake (explicit follow-up
                 request, 2026-08-25: "see too the current upsell in the pos")
                 — $order's own single summarized line is deliberately just
                 the isolated upsell's own info for an upsell order (see
                 PancakeOrderTagApi::getOrderDetail()'s own doc comment), so
                 a genuine multi-item order needs the real items[] to show
                 the base product's own line/price alongside it, matching
                 what Pancake's own order popup shows.

                 Search bar pinned at the TOP of this card, not a separate
                 "+ Add upsell product" button/section below (2nd explicit
                 follow-up request, 2026-08-25: "the search products in the
                 pos is [at] the top of displaying products ... not log
                 like log outcome or upsell") — matches Pancake's own
                 Products panel layout exactly. Same search/add endpoints
                 (LeadController::searchProducts()/addUpsell()) the Leads
                 table's own per-row "+ Add Upsell" button used to use
                 before that column was removed (explicit request,
                 2026-09-17) — this is now the only Add Upsell entry point.
                 initInlineUpsellSearch() (calls.js) re-binds this on every
                 modal open, same reason initPancakeNotesPanel() does. --}}
            @if($canManage)
            <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-700 p-4">
                <p class="text-[11px] font-bold text-slate-400 uppercase tracking-wide mb-3">Products</p>
                <div class="relative mb-3" id="inlineUpsellSearchWrap" data-lead-id="{{ $lead->id }}">
                    <input type="text" id="inlineUpsellSearch" placeholder="Search products to add…" autocomplete="off"
                           class="w-full text-sm border border-slate-300 dark:border-slate-600 rounded-lg px-3 py-2 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500">
                    <div id="inlineUpsellResults" class="hidden absolute z-20 mt-1 w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg shadow-lg max-h-64 overflow-y-auto"></div>
                </div>
                {{-- Hidden until a search result is picked — see selectInlineUpsellProduct() in calls.js. --}}
                <div id="inlineUpsellConfirm" class="hidden items-center gap-2 mb-3 p-2.5 bg-slate-50 dark:bg-slate-800/60 rounded-lg">
                    <p id="inlineUpsellConfirmName" class="flex-1 min-w-0 text-sm font-semibold text-slate-700 dark:text-slate-200 truncate"></p>
                    <label class="text-xs text-slate-400 shrink-0">Qty</label>
                    <input type="number" id="inlineUpsellQuantity" value="1" min="1" max="99"
                           class="w-14 text-sm border border-slate-300 dark:border-slate-600 rounded-lg px-2 py-1.5 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500">
                    <button type="button" onclick="submitInlineUpsell()" id="inlineUpsellAddBtn"
                            class="bg-primary hover:bg-primary-dark text-white text-xs font-semibold px-3 py-2 rounded-lg cursor-pointer shrink-0">
                        Add
                    </button>
                </div>
                <p id="inlineUpsellError" class="hidden text-[11px] text-red-500 mb-3"></p>
                <div class="space-y-3">
                    @foreach($liveOrder['items'] as $item)
                    @php
                        $vi   = $item['variation_info'] ?? [];
                        $name = $vi['name'] ?? $item['product_name'] ?? '—';
                        $qty  = $item['quantity'] ?? 1;
                        $price = $vi['retail_price'] ?? 0;
                        $variationId = $item['variation_id'] ?? '';
                        // Pancake's own pink qty+variation badge (explicit
                        // request, 2026-09-03: "display the count of product
                        // like '2 Clear Sight 3.0' like in the POS") —
                        // variation_info.display_id is Pancake's own combo/qty
                        // label text (e.g. "1 Ginseng Serum + 5 Scar Cream" for
                        // a combo, or "3 Clear Sight 3.0" for a plain
                        // quantity), confirmed against SyncTodayOrders::
                        // extractUpsellProduct()'s own doc comment — this is
                        // live data already in $liveOrder, no new fetch.
                        $displayId = $vi['display_id'] ?? null;
                    @endphp
                    {{-- Delete + always-editable price/qty (explicit follow-
                         up: "make it like this UI that can edit the price
                         and also can delete", matching Pancake's own order-
                         item row — live inline number inputs, not a click-
                         to-edit toggle) — auto-saves on blur/Enter, no
                         separate Save button, same as Pancake's row. Delete
                         still confirms since it's a real write to the live
                         Pancake order. Keyed by variation_id — see
                         LeadController::removeItem()/updateItem()'s own doc
                         comments for why that's the only reliable
                         identifier here. initLineItemsPanel() (calls.js)
                         re-binds this on every modal open, same reason
                         initInlineUpsellSearch() does. --}}
                    <div class="line-item-row flex items-center gap-3 flex-wrap" data-variation-id="{{ $variationId }}" data-name="{{ $name }}" data-price="{{ $price }}" data-qty="{{ $qty }}">
                        <div class="w-12 h-12 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center shrink-0">
                            <svg class="w-6 h-6 text-slate-400" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z"/>
                            </svg>
                        </div>
                        <div class="min-w-[120px] flex-1 basis-40">
                            @if($displayId)
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-pink-50 text-pink-600 dark:bg-pink-900/20 dark:text-pink-300 mb-1">{{ $displayId }}</span>
                            @endif
                            <p class="font-semibold text-slate-800 dark:text-slate-100">{{ $name }}</p>
                            @php
                                // Pancake POS's own PER-ITEM Assignee icon
                                // (explicit request, 2026-09-18: "i want
                                // the assignee is the per product like
                                // this because it is like in the pos ...
                                // but in the call tracker the 2 product
                                // including upsell it has no assignee in
                                // that, it should be like in the pos").
                                // Confirmed live against real production
                                // orders: each items[] entry carries its
                                // OWN assigning_seller/assigning_seller_id,
                                // independent of the order-level field
                                // (PancakeOrderTagApi::updateItemAssignee()
                                // — see its own doc comment).
                                //
                                // Regression fix, 2026-09-19 ("why in the
                                // leads detail modal the assigned staff in
                                // the pos is jonjon but the displaying in
                                // the modal it is jonjon nang only... it
                                // should be like the upsell has no assign
                                // staff right like in the pos"): the
                                // 2026-09-18 fix above ALSO fell back to
                                // the order-level assignee whenever an
                                // item's own was null, based on a live test
                                // where POS happened to show that fallback
                                // for a 2-item order with BOTH items null.
                                // Confirmed live on a real order (#1369702)
                                // that this doesn't hold in general: POS
                                // showed the upsell item (Ear Relief Balm,
                                // assigning_seller null) with NO assignee
                                // at all, even though the order-level/base
                                // item's assignee (Jon Jon Ng) was set —
                                // the earlier "confirmed live" case wasn't
                                // representative. Each item's own
                                // assigning_seller is now shown as-is, with
                                // no order-level fallback.
                                $effectiveAssignee = $item['assigning_seller'] ?? null;
                            @endphp
                            <div class="relative mt-1 inline-assignee-wrap" data-lead-id="{{ $lead->id }}" data-variation-id="{{ $variationId }}">
                                <button type="button" class="inline-assignee-btn flex items-center gap-1.5 text-xs text-slate-400 hover:text-primary-dark cursor-pointer">
                                    <span class="w-4 h-4 flex items-center justify-center shrink-0">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25v3m1.5-1.5h-3"/>
                                        </svg>
                                    </span>
                                    <span class="inline-assignee-label">
                                        @if(!empty($effectiveAssignee['name']))
                                        @if($effectiveAssignee['avatar_url'] ?? null)
                                        <img src="{{ $effectiveAssignee['avatar_url'] }}" alt="" class="inline w-4 h-4 rounded-full object-cover align-middle mr-1">
                                        @endif
                                        <span class="text-slate-600 dark:text-slate-300 font-medium">{{ $effectiveAssignee['name'] }}</span>
                                        @else
                                        No assigned staff
                                        @endif
                                    </span>
                                </button>
                                <div class="inline-assignee-panel hidden absolute z-20 mt-1 w-64 max-w-[90vw] bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg shadow-lg">
                                    <input type="text" class="inline-assignee-search w-full text-xs border-b border-slate-100 dark:border-slate-700 px-3 py-2 bg-transparent text-slate-800 dark:text-slate-100 focus:outline-none" placeholder="Search staff…" autocomplete="off">
                                    <div class="inline-assignee-results max-h-48 overflow-y-auto">
                                        <div class="inline-assignee-result-row flex items-center gap-2 px-3 py-2 text-xs cursor-pointer hover:bg-yellow-50 dark:hover:bg-yellow-950/40 text-slate-500 dark:text-slate-400" data-id="" data-name="">
                                            <span class="w-5 h-5 rounded-full border border-dashed border-slate-300 dark:border-slate-600 shrink-0"></span>
                                            <span>No assigned staff</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="flex items-center gap-1.5 shrink-0">
                            <input type="number" class="line-item-price-input w-20 text-sm text-right border border-slate-300 dark:border-slate-600 rounded-lg px-2 py-1.5 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500" value="{{ $price }}" min="0" step="0.01" aria-label="Price">
                            <span class="text-xs text-slate-400 shrink-0">₱ ×</span>
                            <input type="number" class="line-item-qty-input w-14 text-sm text-right border border-slate-300 dark:border-slate-600 rounded-lg px-2 py-1.5 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500" value="{{ $qty }}" min="1" max="99" aria-label="Quantity">
                        </div>
                        <p class="line-item-total text-base font-bold text-slate-800 dark:text-slate-100 shrink-0 w-24 text-right">₱{{ number_format($price * $qty, 2) }}</p>
                        <button type="button" class="line-item-delete-btn p-1.5 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-950/40 transition-colors cursor-pointer shrink-0" title="Remove from order">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6M9 7V4a1 1 0 011-1h4a1 1 0 011 1v3M4 7h16"/>
                            </svg>
                        </button>
                    </div>
                    @endforeach
                </div>
            </div>
            @endif
            @else
            {{-- Fallback: Pancake unreachable, or nothing synced locally
                 either — same single summarized line as before this fetch
                 existed (a generic icon stands in for a real product photo,
                 this app has never stored Pancake's own images locally). --}}
            <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-700 p-4">
                <p class="text-[11px] font-bold text-slate-400 uppercase tracking-wide mb-3">Product</p>
                <div class="flex items-center gap-4">
                    <div class="w-14 h-14 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center shrink-0">
                        <svg class="w-7 h-7 text-slate-400" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z"/>
                        </svg>
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold text-slate-800 dark:text-slate-100 truncate">
                            {{ $order?->bundle_description ?? $order?->base_product ?? $lead->product?->display_name ?? '—' }}
                        </p>
                        <p class="text-xs font-mono text-slate-400 mt-0.5">{{ $lead->product?->display_name ?? 'Unmatched product' }}</p>
                    </div>
                    @if($order?->amount)
                    <p class="text-lg font-bold text-slate-800 dark:text-slate-100 shrink-0">₱{{ number_format($order->amount, 2) }}</p>
                    @endif
                </div>
            </div>
            @endif

            @php
                // $liveOrder !== null (the fetch itself succeeded, whether or
                // not this specific order happens to carry zero tags right
                // now) is what gates interactive add/remove below — a tag
                // pulled from $order->raw_tags (whatever this order's own
                // last local sync happened to see, best-effort fallback,
                // same "something beats nothing" reasoning as the Product
                // card's own fallback above) could be stale, so removing/
                // adding against it isn't offered, only plain display.
                //
                // Merged with $order->raw_tags rather than replaced by
                // $liveTags outright (fixed 2026-09-16, explicit report:
                // "sometimes it is not displaying when just add tag") — a
                // tag add's own success path (LeadController::addTag())
                // updates raw_tags LOCALLY the instant Pancake's write
                // succeeds, then this panel immediately re-fetches via
                // refreshLeadDetail(). A live re-GET from Pancake a split
                // second after writing to it can genuinely still return the
                // pre-add tag list (real eventual-consistency lag on
                // Pancake's own side, or a slow/timed-out live fetch that
                // silently fell back to something stale) — $liveTags
                // outright REPLACING $displayTags meant that race made a
                // just-confirmed-successful add look like it silently
                // vanished, even though it was already saved correctly both
                // in Pancake and locally. Unioning the two instead means the
                // freshest-known state always wins per tag, regardless of
                // which of the two sources happens to be more current at
                // this exact instant.
                $liveTags = $liveOrder !== null ? collect($liveOrder['tags'] ?? [])->pluck('name')->filter() : null;
                $displayTags = $liveTags !== null
                    ? $liveTags->merge(collect($order?->raw_tags ?? []))->unique(fn ($t) => strtolower($t))->values()
                    : collect($order?->raw_tags ?? []);
            @endphp
            @if($lead->pancake_order_id && $canManage)
            {{-- Current POS tags (2nd explicit follow-up request,
                 2026-08-25: "the display of tags too is like there's add
                 tag too like in the pos ... not log like log outcome or
                 upsell") — an inline "+ Add tag" chip right among the
                 pills, matching Pancake's own Information panel layout,
                 instead of routing through updateDisposition()'s own
                 tag-writing (that's really about logging a call OUTCOME,
                 tags are only a side effect of it — a real Pancake tag is
                 its own concept). Remove buttons reuse the exact same
                 .real-tag-remove class + already-delegated click handler
                 the Leads table's own tag panel uses (calls.js) — no new
                 JS needed for removal, only for the add side
                 (initInlineTagsPanel() in calls.js). --}}
            <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-700 p-4">
                <p class="text-[11px] font-bold text-slate-400 uppercase tracking-wide mb-3">POS Tags</p>
                <div class="flex flex-wrap items-center gap-1.5" id="inlineTagsList" data-lead-id="{{ $lead->id }}" data-writable="{{ $liveTags !== null ? '1' : '0' }}">
                    {{-- Add tag button fixed FIRST (explicit request, 2026-09-04:
                         "make it the add tag button is fixed only in the start")
                         — previously sat after every existing chip, so its
                         position visibly shifted depending on tag count. --}}
                    @if($liveTags !== null)
                    <div class="relative" id="inlineTagAddWrap">
                        <button type="button" id="inlineTagAddBtn" onclick="openInlineTagAdd()"
                                class="inline-flex items-center gap-1 text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-primary-dark border border-dashed border-slate-300 dark:border-slate-600 hover:border-primary rounded-full px-2.5 py-1 cursor-pointer">
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/>
                            </svg>
                            Add tag
                        </button>
                        <div id="inlineTagAddPanel" class="hidden absolute z-20 mt-1 w-80 max-w-[90vw] bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg shadow-lg">
                            <input type="text" id="inlineTagAddSearch" placeholder="Search tags…" autocomplete="off"
                                   class="w-full text-xs border-b border-slate-100 dark:border-slate-700 px-3 py-2 bg-transparent text-slate-800 dark:text-slate-100 focus:outline-none">
                            <div id="inlineTagAddResults" class="max-h-48 overflow-y-auto"></div>
                        </div>
                    </div>
                    @endif
                    @foreach($displayTags as $tagName)
                    <span class="real-tag-chip inline-flex items-center gap-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300 bg-slate-100 dark:bg-slate-800 rounded-full pl-2.5 pr-1.5 py-1" data-tag-name="{{ $tagName }}">
                        <span class="w-1.5 h-1.5 rounded-full bg-slate-400"></span>
                        {{ $tagName }}
                        @if($liveTags !== null)
                        <button type="button" class="real-tag-remove hover:text-red-600 cursor-pointer leading-none" data-lead-id="{{ $lead->id }}" data-tag="{{ $tagName }}" title="Remove tag from order" aria-label="Remove {{ $tagName }}">×</button>
                        @endif
                    </span>
                    @endforeach
                </div>
            </div>
            @endif

            {{-- Details --}}
            <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-700 p-4">
                <p class="text-[11px] font-bold text-slate-400 uppercase tracking-wide mb-3">Details</p>
                <dl class="grid grid-cols-2 gap-y-3 text-sm">
                    <dt class="text-slate-400">Phone</dt>
                    <dd class="text-slate-700 dark:text-slate-200">
                        @if($lead->dialable_number)
                        {{-- data-dial-host is the VIEWER's own configured phone,
                             not $lead->tsa's — same regression fix as
                             leads/_table.blade.php's own comment
                             (2026-09-15: "in the callbacks it can't call any
                             leads... sending to your phone"). --}}
                        <a href="tel:{{ $lead->dialable_number }}" data-name="{{ $lead->customer_name ?: 'this customer' }}"
                           data-dial-host="{{ auth()->user()->tsa?->dialer_host }}" data-dial-number="{{ $lead->dialable_number }}" data-lead-id="{{ $lead->id }}"
                           class="text-primary font-semibold hover:text-primary-dark">{{ $lead->phone_number }}</a>
                        @else — @endif
                    </dd>

                    {{-- Auto-text result (2026-10-23) — the history panel
                         shows Pancake's own history, so this app's own
                         sms_sent/sms_skipped log needs its own line here. --}}
                    @php $smsActivity = $lead->activities->whereIn('type', ['sms_sent', 'sms_skipped'])->sortByDesc('created_at')->first(); @endphp
                    @if($smsActivity)
                    <dt class="text-slate-400">Auto-text</dt>
                    <dd class="text-xs {{ $smsActivity->type === 'sms_sent' ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400' }}" title="{{ $smsActivity->description }}">
                        {{ $smsActivity->type === 'sms_sent' ? '✓ Sent' : 'Not sent' }} · {{ $smsActivity->created_at?->format('M j, g:i A') }}
                        <span class="block text-slate-400 truncate">{{ \Illuminate\Support\Str::after($smsActivity->description, $smsActivity->type === 'sms_sent' ? 'phone: ' : '— ') }}</span>
                    </dd>
                    @endif

                    @if($lead->conversation_link || ($lead->pancake_page_id && $lead->pancake_conversation_id))
                    <dt class="text-slate-400">Conversation</dt>
                    <dd class="text-slate-700 dark:text-slate-200 flex items-center gap-3">
                        @if($lead->pancake_page_id && $lead->pancake_conversation_id)
                        <button type="button" onclick="openConversationModal({{ $lead->id }})"
                           class="inline-flex items-center gap-1.5 text-blue-600 dark:text-blue-400 font-semibold hover:text-blue-800 dark:hover:text-blue-300 cursor-pointer">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/>
                            </svg>
                            View
                        </button>
                        @endif
                        @if($lead->conversation_link)
                        <a href="{{ $lead->conversation_link }}" target="_blank" rel="noopener" class="text-xs text-slate-400 hover:text-slate-600 dark:hover:text-slate-300">Open in Pancake ↗</a>
                        @endif
                    </dd>
                    @endif

                    <dt class="text-slate-400">TSA</dt>
                    <dd class="text-slate-700 dark:text-slate-200">{{ $lead->tsa?->display_name ?? 'Unassigned' }}
                        @php $unassignedReason = \App\Support\UnassignedReason::forLeads([$lead])[$lead->id] ?? null; @endphp
                        @if($unassignedReason)
                        @include('calls.leads._unassigned-reason', ['reason' => $unassignedReason])
                        <span class="mt-0.5 block text-xs text-slate-500 dark:text-slate-400">{{ $unassignedReason['detail'] }}</span>
                        @endif
                    </dd>

                    <dt class="text-slate-400">Assigned</dt>
                    <dd class="text-slate-700 dark:text-slate-200">{{ $lead->assigned_at?->format('M j, g:i A') ?? '—' }}</dd>

                    <dt class="text-slate-400">Called</dt>
                    <dd class="text-slate-700 dark:text-slate-200">{{ $lead->called_at?->format('M j, g:i A') ?? '—' }}</dd>

                    <dt class="text-slate-400">Disposition</dt>
                    <dd class="text-slate-700 dark:text-slate-200">{{ $lead->disposition ?? '—' }}</dd>

                    @if($lead->callback_at)
                    <dt class="text-slate-400">Callback due</dt>
                    <dd class="text-red-600 dark:text-red-400 font-semibold">{{ $lead->callback_at->format('M j, g:i A') }}</dd>
                    @endif

                    @if($lead->notes)
                    <dt class="text-slate-400">Notes</dt>
                    <dd class="text-slate-700 dark:text-slate-200">{{ $lead->notes }}</dd>
                    @endif
                </dl>
            </div>

            @if($lead->pancake_order_id && $canManage)
            <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-700 p-4" id="pancakeNotesPanel" data-lead-id="{{ $lead->id }}">
                <div class="flex items-center justify-between mb-3">
                    <p class="text-[11px] font-bold text-slate-400 uppercase tracking-wide">Pancake Notes</p>
                    <span id="pancakeNotesStatus" class="text-[11px] font-mono text-slate-400"></span>
                </div>
                <div class="flex gap-1 mb-3 border-b border-slate-100 dark:border-slate-700">
                    <button type="button" data-notes-tab="all" class="notes-tab px-3 py-1.5 text-xs font-semibold text-primary border-b-2 border-primary cursor-pointer">All</button>
                    <button type="button" data-notes-tab="note" class="notes-tab px-3 py-1.5 text-xs font-semibold text-slate-400 border-b-2 border-transparent hover:text-slate-600 dark:hover:text-slate-300 cursor-pointer">Internal</button>
                    <button type="button" data-notes-tab="note_print" class="notes-tab px-3 py-1.5 text-xs font-semibold text-slate-400 border-b-2 border-transparent hover:text-slate-600 dark:hover:text-slate-300 cursor-pointer">For printing</button>
                </div>
                <div class="space-y-3">
                    <div data-notes-block="note">
                        <textarea data-notes-field="note" rows="3" placeholder="Staff-only note…"
                                  class="w-full text-sm border border-slate-300 dark:border-slate-600 rounded-lg px-3 py-2 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500"></textarea>
                    </div>
                    <div data-notes-block="note_print">
                        <textarea data-notes-field="note_print" rows="3" placeholder="Printed on order documents…"
                                  class="w-full text-sm border border-slate-300 dark:border-slate-600 rounded-lg px-3 py-2 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500"></textarea>
                    </div>
                </div>
            </div>
            @endif

        </div>

        <div class="space-y-5">
            <div class="bg-slate-50 dark:bg-slate-950/40 rounded-2xl border border-slate-200 dark:border-slate-700 p-4">
                <p class="text-[11px] font-bold text-slate-400 uppercase tracking-wide mb-3">Customer</p>
                <p class="font-semibold text-slate-800 dark:text-slate-100">{{ $lead->customer_name ?: '—' }}</p>
                <p class="text-sm text-slate-500 dark:text-slate-400 mt-0.5">{{ $lead->phone_number ?: '—' }}</p>
                {{-- Pancake tags (2026-12-09): the conversation's Messenger
                     tags, as in Pancake POS's Customer card. Filled after
                     the modal opens (initConversationTags() in calls.js) so
                     the Pancake call never slows the modal; stays hidden
                     when there are none. --}}
                @if($lead->pancake_order_id)
                <div id="convTagsRow" data-lead-id="{{ $lead->id }}" class="hidden mt-3 flex-wrap items-center gap-1.5">
                    <span class="text-xs text-slate-500 dark:text-slate-400 mr-0.5">Pancake tags:</span>
                    <span data-conv-tags class="contents"></span>
                </div>
                @endif
            </div>

@if($liveOrder && $liveOrder['shipping_address'] && $canManage)
            {{-- Delivery (explicit follow-up request, 2026-08-25: "add
                 delivery to this like in the POS", then "make it editable
                 like in the POS") — a real editable form backed by the same
                 province -> district -> commune cascading picker Pancake's
                 own Delivery panel uses (PancakeOrderTagApi::listProvinces()/
                 listDistricts()/listCommunes(), confirmed live against the
                 real /geo/* endpoints -- country_code "63", the Philippines,
                 is every real order this shop has ever synced). Courier/
                 tracking/shipping fee stay read-only: those are set by
                 Pancake/the courier once a shipment is actually booked, not
                 something this form collects (see updateDelivery()'s own
                 doc comment). initDeliveryPanel() (calls.js) re-binds this
                 on every modal open, same reason initPancakeNotesPanel()
                 does. --}}
            @php $shipping = $liveOrder['shipping_address']; @endphp
            <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-700 p-4"
                 id="deliveryPanel" data-lead-id="{{ $lead->id }}"
                 data-province-id="{{ $shipping['province_id'] ?? '' }}"
                 data-province-name="{{ $shipping['province_name'] ?? '' }}"
                 data-district-id="{{ $shipping['district_id'] ?? '' }}"
                 data-district-name="{{ $shipping['district_name'] ?? '' }}"
                 data-commune-id="{{ $shipping['commune_id'] ?? '' }}"
                 data-commune-name="{{ $shipping['commune_name'] ?? '' }}">
                <div class="flex items-center justify-between mb-3">
                    <p class="text-[11px] font-bold text-slate-400 uppercase tracking-wide">Delivery</p>
                    <span id="deliveryStatus" class="text-[11px] font-mono text-slate-400"></span>
                </div>
                <div class="space-y-2.5">
                    <div class="grid grid-cols-2 gap-2">
                        <input type="text" id="deliveryFullName" placeholder="Recipient name" value="{{ $shipping['full_name'] ?? '' }}"
                               class="text-sm border border-slate-300 dark:border-slate-600 rounded-lg px-3 py-2 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500">
                        <input type="text" id="deliveryPhone" placeholder="Phone number" value="{{ $shipping['phone_number'] ?? '' }}"
                               class="text-sm border border-slate-300 dark:border-slate-600 rounded-lg px-3 py-2 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500">
                    </div>
                    {{-- rows=3 + no-resize min-height (not the previous rows=2)
                         so a long landmark/street line — the norm for this
                         shop's addresses, per the "Landmark: ... (beside ...)"
                         style seen live — wraps fully visible like Pancake's
                         own full-address view, instead of clipping to a
                         two-line box the admin then has to manually resize. --}}
                    <textarea id="deliveryAddress" rows="3" placeholder="Street / landmark"
                              style="min-height: 4.5rem;"
                              class="w-full text-sm border border-slate-300 dark:border-slate-600 rounded-lg px-3 py-2 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500">{{ $shipping['address'] ?? '' }}</textarea>

                    {{-- Real province -> district -> commune picker, redesigned
                         2026-08-25 (explicit follow-up: the previous 3 native
                         <select> elements didn't match Pancake's own "Select
                         address" combobox and read as broken/unclickable) to
                         match Pancake's own widget exactly: a single search
                         box that opens a tabbed dropdown (Province/City ->
                         Choose district -> Choose commune, each tab's list
                         client-filterable by typing), collapsing into a single
                         "{province}, {district}, {commune}" chip with a ×
                         once all three are picked — same real geo catalog as
                         before (initDeliveryPanel() in calls.js), just a
                         different picker UI over it. --}}
                    <div class="flex gap-2">
                        <div class="relative flex-1 min-w-0" id="deliveryAddressPicker">
                            <div class="relative" id="deliveryAddressSearchWrap">
                                <input type="text" id="deliveryAddressSearch" placeholder="Select address" autocomplete="off"
                                       class="w-full text-sm border border-slate-300 dark:border-slate-600 rounded-lg pl-3 pr-8 py-2 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500">
                                <svg class="w-4 h-4 text-slate-400 absolute right-2.5 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M18 10.5a7.5 7.5 0 11-15 0 7.5 7.5 0 0115 0z"/>
                                </svg>
                            </div>
                            {{-- The whole chip reopens the picker (click anywhere
                                 except ×, which clears instead) — matches
                                 Pancake's own populated address field, which is
                                 clickable to change the selection, not just an
                                 inert display + separate clear button. --}}
                            {{-- items-start (not items-center) + no truncate on the
                                 text span (explicit follow-up: "still not displaying
                                 the full address") — a full province/district/commune
                                 string routinely runs longer than the chip's width
                                 (e.g. "Ilocos Sur, Narvacan, Quinarayan"), so it needs
                                 to wrap onto multiple lines like Pancake's own address
                                 field does, not clip with an ellipsis. --}}
                            <button type="button" id="deliveryAddressChip"
                                    class="hidden w-full items-start justify-between gap-2 text-sm border border-slate-300 dark:border-slate-600 rounded-lg px-3 py-2 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 text-left cursor-pointer hover:border-primary">
                                <span id="deliveryAddressChipText" class="whitespace-normal break-words"></span>
                                <span id="deliveryAddressChipClear" role="button" title="Clear address" class="text-slate-400 hover:text-red-600 cursor-pointer shrink-0 ml-2">×</span>
                            </button>
                            <div id="deliveryAddressDropdown" class="hidden absolute z-20 mt-1 w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg shadow-lg">
                                <div class="flex border-b border-slate-100 dark:border-slate-700 text-xs">
                                    <button type="button" data-address-level="province" class="delivery-address-tab flex-1 px-2 py-2 font-semibold cursor-pointer">Province/City</button>
                                    <button type="button" data-address-level="district" class="delivery-address-tab flex-1 px-2 py-2 font-semibold cursor-pointer" disabled>Choose district</button>
                                    <button type="button" data-address-level="commune" class="delivery-address-tab flex-1 px-2 py-2 font-semibold cursor-pointer" disabled>Choose commune</button>
                                </div>
                                <div id="deliveryAddressList" class="max-h-56 overflow-y-auto text-sm"></div>
                            </div>
                        </div>
                        <input type="text" id="deliveryPostcode" placeholder="Postcode" value="{{ $shipping['post_code'] ?? '' }}"
                               class="w-28 shrink-0 text-sm border border-slate-300 dark:border-slate-600 rounded-lg px-3 py-2 bg-white dark:bg-slate-800 text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500">
                    </div>

                    <div class="text-xs text-slate-400 pt-1">
                        <span>Courier: {{ $liveOrder['courier_name'] ?? 'Not yet assigned' }}</span>
                        @if($liveOrder['tracking_link'] && $liveOrder['courier_name'])
                        <a href="{{ $liveOrder['tracking_link'] }}" target="_blank" rel="noopener" class="text-blue-600 dark:text-blue-400 hover:underline ml-2">Track ↗</a>
                        @endif
                    </div>
                </div>
            </div>
            @elseif($liveOrder && $liveOrder['shipping_address'])
            {{-- Read-only fallback for a viewer who can see this lead but
                 can't manage it (no $canManage) — same access split every
                 other write-capable card on this page already draws. --}}
            @php $shipping = $liveOrder['shipping_address']; @endphp
            <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-700 p-4">
                <p class="text-[11px] font-bold text-slate-400 uppercase tracking-wide mb-3">Delivery</p>
                <dl class="space-y-3 text-sm">
                    <div>
                        <dt class="text-slate-400 text-xs">Recipient</dt>
                        <dd class="text-slate-700 dark:text-slate-200 font-semibold">{{ $shipping['full_name'] ?? '—' }}</dd>
                        <dd class="text-slate-500 dark:text-slate-400">{{ $shipping['phone_number'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-slate-400 text-xs">Address</dt>
                        <dd class="text-slate-700 dark:text-slate-200">{{ $shipping['full_address'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-slate-400 text-xs">Courier</dt>
                        <dd class="text-slate-700 dark:text-slate-200">{{ $liveOrder['courier_name'] ?? 'Not yet assigned' }}</dd>
                    </div>
                </dl>
            </div>
            @endif

            @include('calls.leads._history', ['lead' => $lead, 'liveOrder' => $liveOrder])
        </div>
    </div>
</div>

@if(($lead->pancake_order_id && $canManage) || ($liveOrder && $liveOrder['shipping_address'] && $canManage))
{{-- One shared footer Save button for the whole modal (explicit request,
     2026-08-25: "make it only 1 save button like in the POS" — Pancake's
     own order popup has a single bottom-bar Save covering every card,
     not one per section). Saves whichever of Delivery/Pancake Notes is
     actually present on this lead (window.saveLeadModal() in calls.js) —
     each card's own status text still shows which part succeeded/failed
     if only one does. shrink-0, a root-level sibling of the header above
     and the scrollable content — pins to the bottom of the modal the
     same way the header pins to the top, rather than scrolling away with
     the rest of the content.

     Order Status pill trigger, right beside Save (follow-up request,
     2026-08-25: "can you make this in the side of the SAVE BUTTON?" —
     Pancake's own bottom bar clusters Status/Print/Save together on one
     side, not spread across the whole width). Not a new control — reuses
     the exact same #orderStatusPanel floating dropdown/
     openOrderStatusPill() the Leads table's own per-row Status pill
     already opens (leads/_table.blade.php), just triggered from here
     too; picking an option there already updates every element sharing
     this lead's .order-status-pill-{id} class, table row and this
     trigger alike. --}}
<div class="shrink-0 flex items-center justify-end gap-3 px-6 py-3 border-t border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-950/40">
    @php $orderStatusCode = $order?->status_code; @endphp
    @if($lead->pancake_order_id && $canManage && $orderStatusCode !== null && (\App\Models\Order::STATUS_PILL[$orderStatusCode] ?? null))
    @php $pill = \App\Models\Order::STATUS_PILL[$orderStatusCode]; @endphp
    <button type="button"
            onclick="openOrderStatusPill(event, {{ $lead->id }}, {{ $orderStatusCode }})"
            data-lead-id="{{ $lead->id }}" data-status-code="{{ $orderStatusCode }}"
            class="order-status-pill-trigger order-status-pill-{{ $lead->id }} inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-bold uppercase tracking-wide cursor-pointer hover:opacity-80 bg-{{ $pill['color'] }}-100 dark:bg-{{ $pill['color'] }}-900/40 text-{{ $pill['color'] }}-700 dark:text-{{ $pill['color'] }}-400">
        <span class="order-status-pill-label">{{ $pill['label'] }}</span>
        <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
        </svg>
    </button>
    @endif
    <button type="button" onclick="saveLeadModal(this)"
            class="bg-primary hover:bg-primary-dark text-white text-sm font-semibold px-5 py-2 rounded-lg cursor-pointer">
        Save
    </button>
</div>
@endif
