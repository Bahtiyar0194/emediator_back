{{--
    Общий вид писем платформы. $mail: locale, subject, heading, name, paragraphs[],
    box_title / box_note — плашка с документом, alert — красная плашка, button, url
--}}
<!doctype html>
<html lang="{{ $mail['locale'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $mail['subject'] }}</title>
</head>
<body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:24px 12px;">
    <tr>
        <td align="center">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:16px;border:1px solid #e2e8f0;">
                <tr>
                    <td style="padding:24px 28px 8px;">
                        {{-- Логотип вложен в письмо (cid): Gmail не показывает SVG и не нужен доступ к сайту --}}
                        <img src="{{ $message->embed(resource_path('images/email-logo.png')) }}" alt="E-Mediator" width="180" height="40" style="display:block;border:0;width:180px;height:40px;">
                    </td>
                </tr>
                <tr>
                    <td style="padding:8px 28px 0;">
                        <h1 style="margin:0 0 12px;font-size:20px;line-height:1.3;">{{ $mail['heading'] }}</h1>
                        <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">
                            {{ $mail['name'] ? __('notifications.mail.hello', ['name' => $mail['name']]) : __('notifications.mail.hello_anonymous') }}
                        </p>
                        @foreach($mail['paragraphs'] ?? [] as $paragraph)
                            <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">{{ $paragraph }}</p>
                        @endforeach

                        @if(!empty($mail['box_title']))
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;margin:0 0 20px;">
                                <tr>
                                    <td style="padding:14px 16px;font-size:15px;line-height:1.4;">
                                        <b>{{ $mail['box_title'] }}</b>
                                        @if(!empty($mail['box_note']))
                                            <br><span style="color:#64748b;font-size:13px;">{{ $mail['box_note'] }}</span>
                                        @endif
                                    </td>
                                </tr>
                            </table>
                        @endif

                        @if(!empty($mail['alert']))
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fef2f2;border:1px solid #fecaca;border-radius:12px;margin:0 0 20px;">
                                <tr>
                                    <td style="padding:14px 16px;font-size:14px;line-height:1.5;color:#991b1b;">{{ $mail['alert'] }}</td>
                                </tr>
                            </table>
                        @endif

                        <p style="margin:0 0 24px;">
                            <a href="{{ $mail['url'] }}" style="display:inline-block;background:#2563eb;color:#ffffff;text-decoration:none;font-weight:bold;font-size:15px;padding:12px 22px;border-radius:10px;">{{ $mail['button'] }}</a>
                        </p>

                        <p style="margin:0 0 24px;font-size:12px;line-height:1.5;color:#64748b;">
                            {{ __('notifications.mail.link_hint') }}<br>
                            <a href="{{ $mail['url'] }}" style="color:#2563eb;word-break:break-all;">{{ $mail['url'] }}</a>
                        </p>
                    </td>
                </tr>
                <tr>
                    <td style="padding:16px 28px 24px;border-top:1px solid #e2e8f0;font-size:12px;line-height:1.5;color:#94a3b8;">
                        {{ __('notifications.mail.footer') }}<br>
                        {{ __('notifications.mail.footer_settings') }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
