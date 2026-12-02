<x-platform-layout :title="__('platform-billing.title')">
    <div class="platform-management">
        <header class="platform-management__header">
            <h1 class="font-bold">{{ __('platform-billing.title') }}</h1>
            <p class="mt-2 text-zinc-500">{{ __('platform-billing.intro') }}</p>
        </header>
        <x-platform.billing-tabs current="subscriptions" />

        <form method="GET" action="{{ route('platform.billing.index') }}" class="platform-billing-filters platform-request-filters">
            <label>{{ __('platform-requests.search') }}<input name="search" value="{{ request('search') }}" class="rounded-lg border px-3 py-2"></label>
            <label>
                {{ __('platform.ui.common.status') }}
                <select name="status" class="rounded-lg border px-3 py-2">
                    <option value="">{{ __('platform-requests.all') }}</option>
                    @foreach($statuses as $status)
                        <option value="{{ $status }}" @selected(request('status') === $status)>{{ __('platform-tenant.statuses.'.$status) }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                {{ __('platform-billing.ending') }}
                <select name="ending" class="rounded-lg border px-3 py-2">
                    <option value="">{{ __('platform-requests.all') }}</option>
                    <option value="7d" @selected(request('ending') === '7d')>{{ __('platform-billing.next_week') }}</option>
                </select>
            </label>
            <button class="rounded-lg border px-4 py-2">{{ __('platform.ui.dashboard.filter') }}</button>
            <a href="{{ route('platform.billing.index') }}">{{ __('platform-design.reset') }}</a>
        </form>

        <section class="platform-request-queue border bg-white" aria-labelledby="platform-subscriptions-heading">
            <div class="platform-request-heading">
                <h2 id="platform-subscriptions-heading">{{ __('platform-billing.subscriptions') }}</h2>
                <p>{{ __('platform-billing.matches', ['count' => $subscriptions->total()]) }}</p>
            </div>
            <div class="overflow-x-auto">
                <table class="platform-request-table platform-billing-table w-full text-sm" role="table">
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col" role="columnheader">{{ __('platform.ui.common.tenant') }}</th>
                            <th scope="col" role="columnheader">{{ __('platform.ui.dashboard.package') }}</th>
                            <th scope="col" role="columnheader">{{ __('platform.ui.common.status') }}</th>
                            <th scope="col" role="columnheader">{{ __('platform-billing.period') }}</th>
                            <th scope="col" role="columnheader">{{ __('platform-billing.renewal') }}</th>
                            <th scope="col" role="columnheader">{{ __('platform-requests.review') }}</th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @forelse($subscriptions as $subscription)
                            <tr role="row">
                                <td role="cell"><strong>{{ $subscription->tenant->name }}</strong></td>
                                <td role="cell" data-label="{{ __('platform.ui.dashboard.package') }}">{{ $subscription->plan?->name ?? '—' }}<p>{{ $subscription->voucher?->code }}</p></td>
                                <td role="cell" data-label="{{ __('platform.ui.common.status') }}"><span class="platform-request-status" data-status="{{ $subscription->status }}">{{ __('platform-tenant.statuses.'.$subscription->status) }}</span></td>
                                <td role="cell" data-label="{{ __('platform-billing.period') }}"><span dir="ltr">{{ $subscription->starts_at?->format('Y-m-d') ?? '—' }} → {{ $subscription->ends_at?->format('Y-m-d') ?? '—' }}</span></td>
                                <td role="cell" data-label="{{ __('platform-billing.renewal') }}">{{ __('platform-billing.'.($subscription->renews_automatically ? 'automatic' : 'manual')) }}</td>
                                <td role="cell"><a href="{{ route('platform.tenants.subscription', $subscription->tenant) }}">{{ __('platform-requests.review') }} →</a></td>
                            </tr>
                        @empty
                            <tr role="row"><td role="cell" colspan="6">{{ __('platform-requests.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($subscriptions->hasPages())<div class="border-t p-5">{{ $subscriptions->links() }}</div>@endif
        </section>
    </div>
</x-platform-layout>
