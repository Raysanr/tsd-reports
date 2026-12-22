{{-- Admin checklist: ticked = Active, unticked = Inactive. Pushed outside <main> so
     the 2-minute softRefresh can't wipe unsaved ticks. Expects: $statusProducts. --}}
@if(auth()->user()?->isAtLeastAdmin())
@push('scripts')
<div id="productStatusModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 px-4" role="dialog" aria-modal="true" aria-labelledby="productStatusTitle">
    <form method="POST" action="{{ route('leads-report.product-status') }}" class="bg-white dark:bg-slate-900 rounded-xl shadow-2xl border border-slate-200 dark:border-slate-700 w-full max-w-md">
        @csrf
        <div class="px-5 py-3.5 border-b border-slate-100 dark:border-slate-700">
            <h3 id="productStatusTitle" class="text-sm font-bold text-slate-800 dark:text-slate-100">Active products</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">Untick a product to make it inactive. Only the Leads Report changes.</p>
        </div>
        <div class="overflow-y-auto px-5 py-3" style="max-height:55vh">
            @foreach($statusProducts as $product)
            <label class="flex items-center gap-3 py-1.5 text-xs font-mono text-slate-700 dark:text-slate-200 cursor-pointer">
                <input type="checkbox" name="active[]" value="{{ $product->id }}" @checked($product->is_active)>
                <span data-product-name data-product-real="{{ $product->display_name }}" data-product-index="{{ $loop->index + 1 }}">{{ $product->display_name }}</span>
            </label>
            @endforeach
        </div>
        <div class="px-5 py-3.5 border-t border-slate-100 dark:border-slate-700 flex items-center justify-end gap-3">
            <button type="button" data-product-status-close class="px-3 py-2 text-xs font-mono text-slate-600 dark:text-slate-400 cursor-pointer">Cancel</button>
            {{-- The listed ids ride on the button, not a hidden input: softRefresh
                 overwrites hidden inputs, which could add a product this list never showed. --}}
            <button type="submit" name="product_ids" value="{{ $statusProducts->pluck('id')->implode(',') }}"
                    class="px-3 py-2 text-xs font-semibold font-mono rounded-lg bg-primary text-white cursor-pointer">Save</button>
        </div>
    </form>
</div>
<script>
(function () {
    const modal = document.getElementById('productStatusModal');
    const close = () => { modal.classList.add('hidden'); modal.querySelector('form').reset(); };
    document.addEventListener('click', (e) => {
        if (e.target.closest('[data-product-status-open]')) modal.classList.remove('hidden');
        else if (e.target === modal || e.target.closest('[data-product-status-close]')) close();
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') close(); });
})();
</script>
@endpush
@endif
