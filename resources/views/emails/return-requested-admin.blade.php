<!DOCTYPE html>
<html lang="en">
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
  <meta name="viewport" content="width=device-width">
  <title>New return request</title>
</head>
<body style="margin:0;padding:0;background:#fff;font-family:Montserrat,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;color:#333;font-size:14px;line-height:1.57">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
    <tr>
      <td align="center" style="padding:24px 15px">
        <table role="presentation" width="544" cellpadding="0" cellspacing="0" style="max-width:544px;width:100%">
          <tr>
            <td align="center" style="padding-bottom:24px">
              <a href="{{ $storePath }}" style="color:#333;text-decoration:none">
                @if ($logoUrl)
                  <img src="{{ $logoUrl }}" alt="{{ $store->name ?? '' }}" style="max-height:80px;border:0">
                @else
                  <span style="font-size:28px;font-weight:600">{{ $store->name ?? '' }}</span>
                @endif
              </a>
            </td>
          </tr>
          <tr>
            <td>
              <h1 style="font-size:24px;font-weight:500;margin:0 0 16px">New return request #{{ $returnRequest->id }}</h1>
              <p style="margin:0 0 16px">{{ $customerName }}@if ($customerEmail) ({{ $customerEmail }})@endif requested a return on order #{{ $order->order_number }}.</p>

              <table role="presentation" width="100%" cellpadding="6" cellspacing="0" style="border-top:1px solid #e5e5e5;margin-bottom:16px">
                <tr>
                  <th align="left" style="font-weight:600">Item</th>
                  <th align="left" style="font-weight:600">SKU</th>
                  <th align="right" style="font-weight:600">Quantity</th>
                </tr>
                @foreach ($lines as $line)
                  <tr style="border-top:1px solid #f0f0f0">
                    <td>{{ $line['name'] }}</td>
                    <td>{{ $line['sku'] ?? '–' }}</td>
                    <td align="right">{{ $line['quantity'] }}</td>
                  </tr>
                @endforeach
              </table>

              <p style="margin:0 0 4px"><strong>Return reason:</strong> {{ $returnRequest->reason ?: '–' }}</p>
              <p style="margin:0 0 4px"><strong>Return action:</strong> {{ $returnRequest->returnAction ?: '–' }}</p>
              <p style="margin:0 0 16px"><strong>Customer comments:</strong> {{ $returnRequest->comments ?: '–' }}</p>
              <p style="margin:0;color:#777;font-size:12px">Review it in your dashboard under Orders &rsaquo; Return requests.</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
