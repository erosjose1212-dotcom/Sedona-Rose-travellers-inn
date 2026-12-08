@extends('layouts.app')
@section('title', 'Extend hours of stay')
@section('subtitle', 'Save additional hours for the occupied room')
@section('content')
<section class="mx-2 mt-2 max-w-3xl overflow-hidden rounded-sm border border-slate-200 border-t-[3px] border-t-[#3c8dbc] bg-white shadow-sm" aria-labelledby="extendHeading">
    <header class="border-b-2 border-slate-100 px-4 py-3">
        <h2 id="extendHeading" class="text-base font-bold text-[#3c8dbc]">EXTEND HOURS OF STAY</h2>
    </header>
    <div class="space-y-5 p-4 sm:p-5">
        @if($errors->any())
            <ul role="alert" class="list-inside list-disc text-red-700">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @endif
        @if($folio->isOpenTime())
            <div class="space-y-2">
                <label for="extendRoom" class="block font-bold">Room No.:</label>
                <input id="extendRoom" type="text" readonly value="{{ $folio->room->number }}" class="form-control-hms sm:max-w-xs" style="text-align: left">
                <p>Open Time bills additional hours automatically at ₱{{ number_format($hourRate, 2) }} per hour. Choose a forward package below if the guest wants a fixed checkout.</p>
                <a href="{{ route('dashboard') }}" class="inline-block py-2 font-bold underline">Back to Front Desk</a>
            </div>
        @else
            <form method="POST" action="{{ route('folios.extend', $folio) }}" class="space-y-4">
                @csrf
                <input type="hidden" name="operation_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="space-y-2">
                    <label for="extendRoom" class="block font-bold">Room No.:</label>
                    <input id="extendRoom" type="text" readonly value="{{ $folio->room->number }}" class="form-control-hms sm:max-w-xs" style="text-align: left">
                </div>
                <div class="space-y-2">
                    <label for="extensionHours" class="block font-bold">No. of Hours to Extend:</label>
                    <select id="extensionHours" name="hours" required class="form-control-hms sm:max-w-xs" aria-describedby="extensionRate">
                        @foreach([1, 2, 3, 6, 12] as $hours)
                            <option value="{{ $hours }}" @selected((int) old('hours', 3) === $hours)>{{ $hours }} {{ $hours === 1 ? 'hour' : 'hours' }} (+₱{{ number_format($hours * $hourRate, 2) }})</option>
                        @endforeach
                    </select>
                    <p id="extensionRate" class="text-sm text-slate-600">₱{{ number_format($hourRate, 2) }} per hour. Added to the scheduled checkout below.</p>
                </div>
                <div class="flex flex-wrap items-center gap-4 pt-2">
                    <button type="submit" class="min-h-11 rounded-sm border border-[#367fa9] bg-[#3c8dbc] px-4 py-2 font-bold text-white hover:bg-[#367fa9] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#367fa9]">Save Extended Hours</button>
                    <a href="{{ route('dashboard') }}" class="py-2 font-bold underline">Cancel / Back to Front Desk</a>
                </div>
            </form>
        @endif
        <div class="space-y-1 border-t border-slate-200 pt-4 text-sm text-slate-600">
            <p><strong class="text-slate-800">{{ $folio->guest?->name }}</strong> · {{ $folio->transaction_id }}</p>
            <p>Check-in: <strong>{{ $folio->checked_in_at->format('m/d/Y h:i A') }}</strong></p>
            <p>Scheduled checkout: <strong>{{ $folio->isOpenTime() ? 'Open — bills until checkout' : $folio->expected_checkout_at?->format('m/d/Y h:i A') }}</strong></p>
            <p>Current package: {{ $folio->isOpenTime() ? 'Open Time' : strtoupper($folio->rate_tier) }} · Already added: {{ $folio->extra_hours }} hours</p>
        </div>
        @if($conversions !== [])
            <details class="border-t border-slate-200 pt-4" @if($folio->isOpenTime()) open @endif>
                <summary class="cursor-pointer py-2 font-bold text-[#367fa9]">Convert to a longer package</summary>
                <div class="space-y-5 pt-3">
                    @foreach($conversions as $tier => $conversion)
                        <form method="POST" action="{{ route('folios.convert', $folio) }}" class="space-y-3 rounded-sm border border-slate-200 p-4">
                            @csrf
                            <input type="hidden" name="operation_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <input type="hidden" name="rate_tier" value="{{ $tier }}">
                            <h2 class="font-bold">Convert to {{ $tier === '12h' ? 12 : 24 }} hours</h2>
                            <p>Package base rate: <strong>₱{{ number_format($conversion['rate'], 2) }}</strong><br>New checkout: <strong>{{ $conversion['checkout']->format('m/d/Y h:i A') }}</strong></p>
                            <p class="text-sm text-slate-600">This package runs from the original check-in and replaces separate extension hours. Discounts and add-ons are recalculated under the existing rules.</p>
                            <label for="conversionReason{{ $tier }}" class="block font-bold">Reason</label>
                            <input id="conversionReason{{ $tier }}" name="reason" required maxlength="500" value="{{ old('reason', 'Guest requested a '.($tier === '12h' ? 12 : 24).'-hour package.') }}" class="form-control-hms">
                            <button type="submit" class="btn-occupied">Convert to {{ $tier === '12h' ? 12 : 24 }} hours</button>
                        </form>
                    @endforeach
                </div>
            </details>
        @endif
    </div>
</section>
@endsection
