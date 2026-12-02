<x-platform-layout :title="__('platform-billing.payments')">
    <div class="platform-management">
        <header class="platform-management__header">
            <h1 class="font-bold">{{ __('platform-billing.payments') }}</h1>
            <p class="mt-2 text-zinc-500">{{ __('platform-billing.payment_help') }}</p>
        </header>
        <x-platform.billing-tabs current="payments" />

        <form method="GET" action="{{ route('platform.billing.payments') }}" class="platform-billing-filters platform-request-filters">
            <label>{{ __('platform-requests.search') }}<input name="search" value="{{ request('search') }}" class="rounded-lg border px-3 py-2"></label>
            <label>
                {{ __('platform.ui.common.tenant') }}
                <select name="tenant" class="rounded-lg border px-3 py-2">
                    <option value="">{{ __('platform-requests.all') }}</option>
                    @foreach($tenants as $tenant)
                        <option value="{{ $tenant->id }}" @selected((string) request('tenant') === (string) $tenant->id)>{{ $tenant->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>{{ __('platform-billing.from') }}<input type="date" name="from" value="{{ request('from') }}" class="rounded-lg border px-3 py-2"></label>
            <label>{{ __('platform-billing.to') }}<input type="date" name="to" value="{{ request('to') }}" class="rounded-lg border px-3 py-2"></label>
            <button class="rounded-lg border px-4 py-2">{{ __('platform.ui.dashboard.filter') }}</button>
            <a href="{{ route('platform.billing.payments') }}">{{ __('platform-design.reset') }}</a>
        </form>

        <section class="platform-request-queue border bg-white" aria-labelledby="platform-payments-heading">
            <div class="platform-request-heading">
                <h2 id="platform-payments-heading">{{ __('platform-billing.collected') }} <span dir="ltr">{{ number_format($collected) }} SYP</span></h2>
                <p>{{ __('platform-billing.matches', ['count' => $payments->total()]) }}</p>
            </div>
            <div class="overflow-x-auto">
                <table class="platform-request-table platform-billing-table w-full text-sm" role="table">
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col" role="columnheader">{{ __('platform.ui.common.tenant') }}</th>
                            <th scope="col" role="columnheader">{{ __('platform.ui.billing.amount') }}</th>
                            <th scope="col" role="columnheader">{{ __('platform.ui.billing.paid_at') }}</th>
                            <th scope="col" role="columnheader">{{ __('platform.ui.common.reference') }}</th>
                            <th scope="col" role="columnheader">{{ __('platform-billing.receipt') }}</th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @forelse($payments as $entry)
                            <tr role="row">
                                <td role="cell"><a class="font-semibold" href="{{ route('platform.tenants.billing', $entry->tenant) }}">{{ $entry->tenant->name }}</a><p>{{ __('platform.ui.billing.'.$entry->payment_method) }}</p></td>
                                <td role="cell" data-label="{{ __('platform.ui.billing.amount') }}"><span class="font-semibold tabular-nums" dir="ltr">{{ number_format($entry->credit_syp) }} SYP</span></td>
                                <td role="cell" data-label="{{ __('platform.ui.billing.paid_at') }}"><span dir="ltr">{{ $entry->paid_at?->format('Y-m-d H:i') ?? '—' }}</span></td>
                                <td role="cell" data-label="{{ __('platform.ui.common.reference') }}">{{ $entry->reference ?? '—' }}<p>{{ $entry->receipt_number }}</p></td>
                                <td role="cell"><x-platform.receipt-links :entry="$entry" /></td>
                            </tr>
                        @empty
                            <tr role="row"><td role="cell" colspan="5">{{ __('platform-requests.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($payments->hasPages())<div class="border-t p-5">{{ $payments->links() }}</div>@endif
        </section>
    </div>
</x-platform-layout>
