@php
    $accent = ($fullSign || $signingTurn) ? '#0d6efd' : '#dc3545';
    $tint = ($fullSign || $signingTurn) ? '#eff6ff' : '#fef2f2';
    $heading = $signingTurn ? 'Dokumen menunggu tanda tangan Anda' : ($fullSign ? 'Dokumen telah Full Sign' : 'Dokumen perlu revisi');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#1f2937;line-height:1.6">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f3f4f6">
        <tr>
            <td align="center" style="padding:32px 12px">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background-color:#ffffff;border:1px solid #e5e7eb;border-radius:12px">
                    <tr>
                        <td style="padding:24px 28px;background-color:{{ $accent }};border-radius:12px 12px 0 0;color:#ffffff">
                            <p style="margin:0 0 8px;font-size:12px;font-weight:bold;letter-spacing:1px;text-transform:uppercase">{{ config('app.name') }}</p>
                            <h1 style="margin:0;font-size:24px;line-height:1.3;color:#ffffff">{{ $heading }}</h1>
                            <p style="margin:10px 0 0;font-size:14px;color:#ffffff">{{ $signingTurn ? 'Giliran Anda untuk meninjau dan menandatangani dokumen.' : ($fullSign ? 'Seluruh proses tanda tangan telah selesai.' : 'Ada perbaikan yang perlu Anda tindak lanjuti.') }}</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px">
                            <p style="margin:0 0 16px;font-size:16px">Halo <strong>{{ $snapshot['recipient_name'] }}</strong>,</p>
                            <p style="margin:0 0 20px;font-size:14px">
                                {{ $signingTurn ? 'Giliran tanda tangan Anda diaktifkan pada' : ($fullSign ? 'Proses tanda tangan dokumen Anda telah selesai pada' : 'Dokumen Anda ditandai perlu revisi pada') }} {{ $occurredAt }}.
                            </p>
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:{{ $tint }};border-left:4px solid {{ $accent }}">
                                <tr>
                                    <td style="padding:18px 20px">
                                        <p style="margin:0 0 6px;font-size:12px;font-weight:bold;color:{{ $accent }};text-transform:uppercase">{{ $signingTurn ? 'Menunggu tindakan Anda' : ($fullSign ? 'Full Sign / ACC' : 'Need Revisi') }}</p>
                                        <p style="margin:0;font-size:17px;font-weight:bold;overflow-wrap:anywhere;word-break:break-word">{{ $snapshot['title'] }}</p>
                                    </td>
                                </tr>
                            </table>
                            @if ($signingTurn && ($snapshot['uploader_name'] ?? null))
                                <p style="margin:20px 0 0;font-size:14px"><strong>Pengunggah:</strong> {{ $snapshot['uploader_name'] }}</p>
                            @endif
                            @if (! $fullSign && ! $signingTurn && ($snapshot['actor_name'] || $snapshot['notes']))
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                                    <tr>
                                        <td style="padding-top:20px;font-size:14px">
                                            @if ($snapshot['actor_name'])
                                                <p style="margin:0 0 12px"><strong>Peminta revisi:</strong> {{ $snapshot['actor_name'] }}</p>
                                            @endif
                                            @if ($snapshot['notes'])
                                                <p style="margin:0 0 6px;font-weight:bold">Catatan revisi:</p>
                                                <p style="margin:0;padding:14px 16px;background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:6px;white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word">{{ $snapshot['notes'] }}</p>
                                            @endif
                                        </td>
                                    </tr>
                                </table>
                            @endif
                            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:26px 0 22px">
                                <tr>
                                    <td align="center" bgcolor="{{ $accent }}" style="background-color:{{ $accent }};border-radius:6px">
                                        <a href="{{ $url }}" style="display:inline-block;padding:12px 24px;border:1px solid {{ $accent }};border-radius:6px;color:#ffffff;font-size:14px;font-weight:bold;text-decoration:none">{{ $signingTurn ? 'Tinjau dan tanda tangani' : 'Buka dokumen' }}</a>
                                    </td>
                                </tr>
                            </table>
                            <p style="margin:0;font-size:12px;color:#6b7280">Silakan login untuk membuka dokumen. Email ini mencatat kejadian pada waktu di atas; kondisi terbaru dokumen dapat berubah setelah kejadian tersebut.</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:18px 28px;border-top:1px solid #e5e7eb;font-size:12px;color:#6b7280">
                            <p style="margin:0">Notifikasi otomatis dari {{ config('app.name') }}.</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
