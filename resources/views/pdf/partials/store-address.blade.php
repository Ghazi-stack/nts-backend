{{-- Store profile address: plain text as typed there, or the older split address (line1, city, ...). --}}
@php
$profileAddress = $store->store_address ?? null;
$addressLines = [];
if (is_array($profileAddress)) {
    $region = trim(implode(', ', array_filter([$profileAddress['city'] ?? '', $profileAddress['state'] ?? ''])) . ' ' . ($profileAddress['zip'] ?? ''));
    $addressLines = [$profileAddress['line1'] ?? '', $profileAddress['line2'] ?? '', $region];
} elseif (is_string($profileAddress)) {
    $addressLines = preg_split('/\R/u', $profileAddress) ?: [];
}
$addressLines = array_values(array_filter(array_map('trim', $addressLines), fn ($line) => $line !== ''));
if ($addressLines === []) {
    $addressLines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) ($store->store_address_full ?? '')) ?: []), fn ($line) => $line !== ''));
}
@endphp
@if($addressLines !== [])
<div class="store-address">
    <strong>Address:</strong><br>
    @foreach($addressLines as $addressLine){{ $addressLine }}<br>@endforeach
</div>
@endif
