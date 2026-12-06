@extends('layouts.admin')

@section('title', 'Readiness check')
@section('width', '860px')

@php
    use App\Services\Setup\ImportStatus;
    $busy = ImportStatus::isBusy($status);
    $result = ($status['state'] ?? null) === ImportStatus::DONE ? $status['result'] : null;
    $tz = config('app.display_timezone');
    $labels = ['ok' => 'OK', 'warning' => 'Check', 'problem' => 'Fix first'];
    $pill = ['ok' => 'done', 'warning' => 'todo', 'problem' => 'problem'];
@endphp

@push('styles')
@if ($busy)
    <script>
        (function () {
            var reload = function () { if (document.visibilityState === 'visible') { location.reload(); } };
            setInterval(reload, 4000);
            document.addEventListener('visibilitychange', reload);
        })();
    </script>
    <noscript><meta http-equiv="refresh" content="4"></noscript>
@endif
<style>
    .check { margin-bottom:12px; }
    .check-head { display:flex; gap:12px; align-items:baseline; justify-content:space-between; }
    .check h2 { margin:0; font-size:16px; }
    .check p { margin:8px 0 0; }
    .check ul { margin:10px 0 0; padding-left:18px; font-size:14px; }
    .check li { margin:2px 0; }
</style>
@endpush

@section('content')
    <header class="page">
        <h1><a href="{{ route('setup') }}" style="color:inherit;text-decoration:none">Setup</a> · Readiness check</h1>
        @if ($result)<span class="muted">Checked {{ \Illuminate\Support\Carbon::parse($result['checked_at'])->timezone($tz)->format('Y-m-d H:i') }}</span>@endif
    </header>

    <p style="margin:0 0 16px">Looks at the shop and Fortnox before anything is imported, and lists what would cause trouble. It only reads: nothing is changed in WooCommerce or Fortnox.</p>

    @if (! $ready)
        <p class="card">Connect WooCommerce and log in to Fortnox on the <a href="{{ route('setup') }}">setup page</a> first.</p>
    @else
        <div class="card actions" style="margin-bottom:16px;justify-content:space-between">
            @if ($busy)
                <span><strong>{{ $status['message'] ?? 'Working' }} …</strong>
                    @if (($status['state'] ?? null) === ImportStatus::QUEUED)<span class="muted">Waiting for the queue worker.</span>@endif
                </span>
            @else
                <span>@if ($result){{ $result['summary']['products'] }} products, {{ $result['summary']['articles'] }} Fortnox articles and {{ $result['summary']['customers'] }} Fortnox customers checked.@else Takes a few seconds for a small shop, a few minutes for thousands of products.@endif</span>
                <form method="post" action="{{ route('setup.readiness.run') }}">@csrf
                    <button @class(['secondary' => $result !== null])>{{ $result ? 'Check again' : 'Run the check' }}</button>
                </form>
            @endif
        </div>

        @if (($status['state'] ?? null) === ImportStatus::FAILED)
            <p class="flash error">The check stopped: {{ $status['error'] }}</p>
        @endif

        @if ($result)
            @php($checks = $result['checks'])
            @php($problems = collect($checks)->where('state', '!=', 'ok')->count())
            <p class="flash {{ $problems ? 'error' : 'status' }}" style="{{ $problems ? '' : '' }}">
                @if ($problems === 0) Nothing found. The shop is ready to import. @else {{ $problems }} {{ Str::plural('thing', $problems) }} to look at before importing. @endif
            </p>

            @foreach ([
                'no_sku' => ['Products without a SKU', 'These are skipped by the import, so they never get Fortnox stock or B2B prices. Give each one the same SKU as its Fortnox article number.'],
                'duplicate_sku' => ['The same SKU on more than one product', 'Only one of them can be linked to the Fortnox article. Give each product its own SKU.'],
                'no_article' => ['SKUs with no matching Fortnox article', 'They are imported but not linked, so their stock stays as in the shop and orders containing them can\'t reach Fortnox. Create the article in Fortnox, or change the SKU to the article number. A suggestion is a close match you confirm during the import.'],
                'customer_no_email' => ['Fortnox customers without an e-mail', 'Customers are imported by e-mail, so these are skipped. Add an e-mail in Fortnox, or add the customer here by hand.'],
                'coming_soon' => ['Shop in Coming soon mode', 'Only admins see the products, so wholesale customers can\'t see their prices.'],
            ] as $key => [$title, $explain])
                @php($check = $checks[$key])
                <section class="card check" id="{{ $key }}">
                    <div class="check-head">
                        <h2>{{ $title }}@if ($check['count'] > 0 && $key !== 'coming_soon') <span class="muted">({{ $check['count'] }})</span>@endif</h2>
                        <span class="pill {{ $pill[$check['state']] }}">{{ $labels[$check['state']] }}</span>
                    </div>

                    @if ($key === 'coming_soon')
                        @if ($check['state'] === 'problem')
                            <p>{{ $explain }} <a href="{{ $check['fix_url'] }}" target="_blank" rel="noopener">Site visibility settings →</a></p>
                        @elseif ($check['state'] === 'warning')
                            <p class="muted">Could not tell. Check WooCommerce → Settings → Site visibility, and make sure the shop is Live before customers test their prices.</p>
                        @else
                            <p class="muted">The shop is live.</p>
                        @endif
                    @elseif ($check['state'] === 'ok')
                        <p class="muted">
                            @switch($key)
                                @case('no_sku') Every product has a SKU. @break
                                @case('duplicate_sku') Every SKU is used once. @break
                                @case('no_article') Every SKU matches a Fortnox article ({{ $check['links_automatically'] }} link automatically). @break
                                @case('customer_no_email') Every active Fortnox customer has an e-mail. @break
                            @endswitch
                        </p>
                    @else
                        <p>{{ $explain }}</p>
                        @if ($key === 'no_article')
                            <p class="muted">{{ $check['links_automatically'] }} link automatically · {{ $check['suggested'] }} with a suggestion · {{ $check['count'] - $check['suggested'] }} with no match.</p>
                        @endif
                        <ul>
                            @foreach ($check['items'] as $item)
                                <li>
                                    @switch($key)
                                        @case('no_sku')
                                            <a href="{{ $item['edit_url'] }}" target="_blank" rel="noopener">{{ $item['name'] ?: 'Unnamed product' }}</a>
                                            @break
                                        @case('duplicate_sku')
                                            <code>{{ $item['sku'] }}</code>:
                                            @foreach ($item['products'] as $product)<a href="{{ $product['edit_url'] }}" target="_blank" rel="noopener">{{ $product['name'] }}</a>@if (! $loop->last), @endif @endforeach
                                            @break
                                        @case('no_article')
                                            <code>{{ $item['sku'] }}</code> <a href="{{ $item['edit_url'] }}" target="_blank" rel="noopener">{{ $item['name'] }}</a>
                                            @if ($item['suggestion'])<span class="muted">· suggestion: <code>{{ $item['suggestion'] }}</code></span>@endif
                                            @break
                                        @case('customer_no_email')
                                            {{ $item['number'] }} {{ $item['name'] }}
                                            @break
                                    @endswitch
                                </li>
                            @endforeach
                        </ul>
                        @if ($check['count'] > count($check['items']))<p class="muted">… and {{ $check['count'] - count($check['items']) }} more.</p>@endif
                    @endif
                </section>
            @endforeach

            <p class="muted">Fix what you can, then check again. When it looks right, continue with <a href="{{ route('setup') }}#products">Bring in your products</a>.</p>
        @endif
    @endif
@endsection
