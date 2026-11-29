<!DOCTYPE html>
<html lang="en">
<body style="font-family: Inter, Arial, sans-serif; background-color: #F8FAFC; padding: 28px; color: #1F2937;">
    <div style="max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #DBEAFE; border-radius: 16px; overflow: hidden;">
        <div style="background: linear-gradient(135deg, #0B3A75, #0878F8); padding: 22px 28px; color: #ffffff;">
            <h2 style="margin: 0; font-size: 20px;">{{ $periodLabel }} USSD Usage &amp; Cost Statement</h2>
            <p style="margin: 6px 0 0; font-size: 13px; color: #DBEAFE;">
                {{ $client->name }} &bull; Shortcode: {{ $summary['service_code'] ?? ($client->ussd_code ?: 'Unassigned') }}
            </p>
        </div>

        <div style="padding: 26px;">
            <p style="margin-top: 0;">Hello {{ $client->name }},</p>
            <p style="font-size: 14px; line-height: 1.6; color: #374151;">
                Attached is your Excel (<code>.xlsx</code>) USSD session &amp; billing statement for <strong>{{ $periodLabel }}</strong>,
                containing both the <strong>Dashboard Summary</strong> and session-level <strong>Session Data</strong> sheets.
            </p>

            <table style="width: 100%; border-collapse: collapse; margin: 18px 0; font-size: 13px;">
                <tr style="background-color: #EFF6FF;">
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB;"><strong>Total USSD Sessions</strong></td>
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB; text-align: right;">{{ number_format((int) ($summary['total_sessions'] ?? 0)) }}</td>
                </tr>
                <tr>
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB;"><strong>Unique Subscribers</strong></td>
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB; text-align: right;">{{ number_format((int) ($summary['unique_users'] ?? 0)) }}</td>
                </tr>
                <tr style="background-color: #EFF6FF;">
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB;"><strong>Total Adjusted USSD Cost</strong></td>
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB; text-align: right; color: #0B3A75; font-weight: 700;">₦{{ number_format((float) ($summary['total_cost'] ?? 0), 2) }}</td>
                </tr>
                <tr>
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB;"><strong>AT-Verified / Reconciled Charges</strong></td>
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB; text-align: right;">{{ number_format((int) ($summary['reconciled_sessions'] ?? 0)) }} session(s) — ₦{{ number_format((float) ($summary['reconciled_cost'] ?? 0), 2) }}</td>
                </tr>
                @if (($summary['period_maintenance'] ?? 0) > 0)
                    <tr style="background-color: #EFF6FF;">
                        <td style="padding: 9px 12px; border: 1px solid #E5E7EB;"><strong>Monthly Maintenance Fee</strong></td>
                        <td style="padding: 9px 12px; border: 1px solid #E5E7EB; text-align: right;">₦{{ number_format((float) $summary['period_maintenance'], 2) }}</td>
                    </tr>
                @endif
                <tr>
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB;"><strong>Top-Ups Credited in Period</strong></td>
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB; text-align: right;">₦{{ number_format((float) ($summary['period_top_ups'] ?? 0), 2) }}</td>
                </tr>
                <tr style="background-color: #EFF6FF;">
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB;"><strong>Remaining Wallet Balance</strong></td>
                    <td style="padding: 9px 12px; border: 1px solid #E5E7EB; text-align: right; font-weight: 700;">₦{{ number_format((float) ($summary['remaining_balance'] ?? 0), 2) }}</td>
                </tr>
            </table>

            <p style="margin: 22px 0;">
                <a href="{{ route('reports.monthly') }}" style="display: inline-block; background-color: #0878F8; color: #ffffff; padding: 11px 24px; border-radius: 999px; text-decoration: none; font-weight: 700; font-size: 13px;">
                    Open Monthly Reports Portal
                </a>
            </p>
            <p style="font-size: 12px; color: #6B7280; margin-bottom: 0;">Q4I Limited (Q4 International) Automated Billing</p>
        </div>
    </div>
</body>
</html>
