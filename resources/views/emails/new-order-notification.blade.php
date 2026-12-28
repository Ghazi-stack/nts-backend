<!DOCTYPE html>
<html lang="en">

<head>
  <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
  <meta name="viewport" content="width=device-width">
  <title>New order #{{ $order->order_number }}</title>
</head>

<body style="margin:0; padding:0; background:#ffffff;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
    <tr>
      <td align="center" style="padding:24px 15px;">
        <table role="presentation" width="544" cellpadding="0" cellspacing="0" style="border-collapse:collapse; max-width:544px; width:100%; font-family:Montserrat, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; color:#333; font-size:14px; line-height:1.57;">
          <tr>
            <td align="center" style="padding-bottom:24px; border-bottom:1px solid #d0d0d0;">
              @if($logoUrl)
              <img src="{{ $logoUrl }}" alt="{{ $store?->name ?: platform_name() }}" style="display:block; margin:0 auto; max-width:300px; max-height:150px; width:auto; height:auto; border:0;">
              @else
              <span style="font-size:28px; font-weight:600; color:#333;">{{ $store?->name ?: platform_name() }}</span>
              @endif
            </td>
          </tr>

          <tr>
            <td style="padding:32px 0 16px;">
              <h1 style="margin:0 0 16px; font-size:24px; font-weight:500; line-height:1.25; color:#333;">
                New order #{{ $order->order_number }}
              </h1>
              <p style="margin:0;">
                A new order <strong>#{{ $order->order_number }}</strong> has been placed in your store.
              </p>
            </td>
          </tr>

          <tr>
            <td style="padding:16px 0; border-top:1px solid #e5e5e5;">
              <table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                <tr>
                  <td style="width:140px; padding:0 30px 8px 0; vertical-align:top;">Order:</td>
                  <td style="padding-bottom:8px;"><strong>#{{ $order->order_number }}</strong></td>
                </tr>
                @if($customerName !== '')
                <tr>
                  <td style="width:140px; padding:0 30px 8px 0; vertical-align:top;">Customer:</td>
                  <td style="padding-bottom:8px;"><strong>{{ $customerName }}</strong></td>
                </tr>
                @endif
                @if($customerEmail)
                <tr>
                  <td style="width:140px; padding:0 30px 8px 0; vertical-align:top;">Customer email:</td>
                  <td style="padding-bottom:8px;"><strong>{{ $customerEmail }}</strong></td>
                </tr>
                @endif
                @if($order->total_amount !== null)
                <tr>
                  <td style="width:140px; padding:0 30px 8px 0; vertical-align:top;">Order total:</td>
                  <td style="padding-bottom:8px;"><strong>{{ $order->currency_symbol ?: '$' }}{{ number_format((float) $order->total_amount, 2) }}</strong></td>
                </tr>
                @endif
                @if($order->status)
                <tr>
                  <td style="width:140px; padding:0 30px 8px 0; vertical-align:top;">Status:</td>
                  <td style="padding-bottom:8px;"><strong>{{ $order->status }}</strong></td>
                </tr>
                @endif
                @if($order->created_at)
                <tr>
                  <td style="width:140px; padding:0 30px 8px 0; vertical-align:top;">Order date:</td>
                  <td style="padding-bottom:8px;"><strong>{{ $order->created_at->format('M j, Y') }}</strong></td>
                </tr>
                @endif
              </table>
            </td>
          </tr>

          <tr>
            <td style="padding-top:24px; border-top:1px solid #d0d0d0; font-size:12px; color:#777;">
              You receive this email because email notifications are on in your store's order notification settings.
              <br>
              <strong style="color:#333;">{{ $store?->name ?: platform_name() }}</strong>
              @if($storePath)
              &middot; <a href="{{ $storePath }}" target="_blank" style="color:#777; text-decoration:none;">{{ str_replace(['https://', 'http://'], '', $storePath) }}</a>
              @endif
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>

</html>
