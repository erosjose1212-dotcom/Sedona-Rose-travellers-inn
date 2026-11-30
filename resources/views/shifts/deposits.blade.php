@extends('layouts.app')

@section('title', 'Guest Deposits')
@section('subtitle', 'Guest deposit balances and handover for your current shift.')

@section('top_action')
    <a href="{{ route('dashboard') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700">Back to Front Desk</a>
@endsection

@section('content')
    <p class="mb-4 text-sm text-slate-600">{{ $reportPeriod['label'] }} · {{ $reportPeriod['start']->format('m/d/Y h:i A') }}–{{ $reportPeriod['end']->format('m/d/Y h:i A') }}</p>
    @include('shifts.partials.deposit-reconciliation', ['expandDeposits' => true, 'showEmptyState' => true])
@endsection
