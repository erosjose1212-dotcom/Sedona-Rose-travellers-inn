@extends('layouts.app')

@section('title', $mode === 'restock' ? 'Add Stock' : 'Edit Stock')
@section('subtitle', $item->name)

@section('content')
<section class="hms-card mx-auto max-w-lg">
    <h2 class="mb-3 font-semibold">{{ $item->name }}</h2>
    <p class="mb-4 text-sm text-slate-600">Current Recorded Count: <strong>{{ $item->stock_quantity }}</strong> units</p>
    @if($errors->any())
        <div role="alert" class="mb-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
            <p class="font-semibold">Stock was not saved.</p>
            <ul class="list-disc pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <form method="POST" action="{{ route('inventory.update-stock', $item) }}" class="space-y-4">
        @csrf
        <input type="hidden" name="operation_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
        <input type="hidden" name="reason" value="{{ $mode }}">
        <div>
            <label for="stockQuantity" class="mb-1 block text-sm font-semibold">{{ $mode === 'restock' ? 'Units to Add' : 'New Exact Physical Count' }}</label>
            <input id="stockQuantity" name="stock_quantity" type="number" min="{{ $mode === 'restock' ? 1 : 0 }}" max="100000" value="{{ old('stock_quantity', $mode === 'adjustment' ? $item->stock_quantity : '') }}" required class="form-control-hms">
            <p class="mt-2 text-xs text-slate-600">{{ $mode === 'restock' ? 'Enter only the delivery quantity. Stock 3 + delivery 30 = 33. Stock is added immediately without approval.' : 'Enter the final physical count. This replaces the current stock count immediately.' }}</p>
        </div>
        <div>
            <label for="stockNotes" class="mb-1 block text-sm font-semibold">Notes / Supplier Invoice #</label>
            <input id="stockNotes" name="notes" maxlength="255" value="{{ old('notes') }}" class="form-control-hms">
        </div>
        <div class="flex flex-wrap justify-end gap-3 border-t border-slate-200 pt-4">
            <a href="{{ route('inventory.index') }}" class="rounded bg-slate-100 px-4 py-2 text-sm font-semibold text-slate-700">Cancel</a>
            <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-semibold text-white">{{ $mode === 'restock' ? 'Add Stock' : 'Save Stock Adjustment' }}</button>
        </div>
    </form>
</section>
@endsection
