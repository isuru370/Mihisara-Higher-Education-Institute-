{{-- Offline payments: the copy of the students kept in this browser (np-offline.js) --}}
<script>
    window.NP_OFFLINE = {
        userId: @json(auth()->id()),
        swUrl: @json(parse_url(route('offline.sw'), PHP_URL_PATH)),
        // no "/" at the end: the ID page (/admin/new-payment) is in it too
        swScope: @json(rtrim(parse_url(route('admin.new-payment.index'), PHP_URL_PATH), '/')),
        pingUrl: @json(route('offline.ping')),
        packUrl: @json(route('admin.new-payment.offline.pack')),
        changesUrl: @json(route('admin.new-payment.offline.changes')),
        tokenUrl: @json(route('admin.new-payment.offline.token')),
        deviceUrl: @json(route('admin.new-payment.offline.device')),
        syncUrl: @json(route('admin.new-payment.offline.sync')),
    };
</script>
<script src="{{ asset('js/np-offline.js') }}?v={{ @filemtime(public_path('js/np-offline.js')) }}"></script>
