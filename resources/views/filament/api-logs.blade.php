<div style="overflow-x:auto;font-size:13px;">
    <table style="width:100%;border-collapse:collapse;">
        <thead><tr style="text-align:left;opacity:.65;">
            <th style="padding:6px 10px 6px 0;">Vaqt</th><th style="padding:6px 10px 6px 0;">So‘rov</th>
            <th style="padding:6px 10px 6px 0;">Natija</th><th style="padding:6px 10px 6px 0;text-align:right;">Qator</th>
            <th style="padding:6px 10px 6px 0;text-align:right;">ms</th><th style="padding:6px 0;">IP</th>
        </tr></thead>
        <tbody>
        @forelse ($logs as $l)
            <tr style="border-top:1px solid rgba(127,127,127,.2);">
                <td style="padding:6px 10px 6px 0;white-space:nowrap;">{{ $l->created_at?->format('d.m.Y H:i:s') }}</td>
                <td style="padding:6px 10px 6px 0;word-break:break-all;">{{ $l->method }} {{ $l->path }}@if ($l->query)?{{ $l->query }}@endif</td>
                <td style="padding:6px 10px 6px 0;color:{{ $l->status < 300 ? '#16a34a' : '#dc2626' }};font-weight:600;">{{ $l->status }}</td>
                <td style="padding:6px 10px 6px 0;text-align:right;">{{ $l->rows ?? '—' }}</td>
                <td style="padding:6px 10px 6px 0;text-align:right;">{{ $l->duration_ms }}</td>
                <td style="padding:6px 0;">{{ $l->ip }}</td>
            </tr>
        @empty
            <tr><td colspan="6" style="padding:10px 0;opacity:.65;">Hali murojaat yo‘q.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
