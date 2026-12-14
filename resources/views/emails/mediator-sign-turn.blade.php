<!doctype html>
<html lang="{{ $data['locale'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('notifications.mediator_turn.subject', ['title' => $data['title']]) }}</title>
</head>
<body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:24px 12px;">
    <tr>
        <td align="center">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:16px;border:1px solid #e2e8f0;">
                <tr>
                    <td style="padding:24px 28px 8px;">
                        <p style="margin:0;font-size:18px;font-weight:bold;color:#2563eb;">E-Mediator</p>
                    </td>
                </tr>
                <tr>
                    <td style="padding:8px 28px 0;">
                        <h1 style="margin:0 0 12px;font-size:20px;line-height:1.3;">
                            {{ $data['reminder'] ? __('notifications.mediator_turn.heading_reminder') : __('notifications.mediator_turn.heading') }}
                        </h1>
                        <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">
                            {{ $data['name'] ? __('notifications.mediator_turn.hello', ['name' => $data['name']]) : __('notifications.mediator_turn.hello_anonymous') }}
                        </p>
                        <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">
                            {{ __('notifications.mediator_turn.text') }}
                        </p>

                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;margin:0 0 20px;">
                            <tr>
                                <td style="padding:14px 16px;font-size:15px;line-height:1.4;">
                                    <b>{{ $data['title'] }}</b>
                                    @if($data['created_at'])
                                        <br><span style="color:#64748b;font-size:13px;">{{ __('notifications.mediator_turn.created', ['date' => $data['created_at']]) }}</span>
                                    @endif
                                </td>
                            </tr>
                        </table>

                        @if($data['no_signatures'])
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fef2f2;border:1px solid #fecaca;border-radius:12px;margin:0 0 20px;">
                                <tr>
                                    <td style="padding:14px 16px;font-size:14px;line-height:1.5;color:#991b1b;">
                                        {{ __('notifications.mediator_turn.no_signatures') }}
                                    </td>
                                </tr>
                            </table>
                        @endif

                        <p style="margin:0 0 24px;">
                            <a href="{{ $data['url'] }}" style="display:inline-block;background:#2563eb;color:#ffffff;text-decoration:none;font-weight:bold;font-size:15px;padding:12px 22px;border-radius:10px;">
                                {{ $data['no_signatures'] ? __('notifications.mediator_turn.button_topup') : __('notifications.mediator_turn.button') }}
                            </a>
                        </p>

                        <p style="margin:0 0 24px;font-size:12px;line-height:1.5;color:#64748b;">
                            {{ __('notifications.mediator_turn.link_hint') }}<br>
                            <a href="{{ $data['url'] }}" style="color:#2563eb;word-break:break-all;">{{ $data['url'] }}</a>
                        </p>
                    </td>
                </tr>
                <tr>
                    <td style="padding:16px 28px 24px;border-top:1px solid #e2e8f0;font-size:12px;line-height:1.5;color:#94a3b8;">
                        {{ __('notifications.mediator_turn.footer') }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
