<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light dark">
<title>Подтвердите подписку на письма Fiontech</title>
<style>
@media screen and (max-width: 600px) {
  .card {padding: 24px 20px !important;}
  h1 {font-size: 24px !important;}
}
@media (prefers-color-scheme: dark) {
  .canvas {background-color: #081e36 !important;}
  .card {background-color: #11283c !important;}
  .copy, h1 {color: #f7faff !important;}
  .note, .footer {color: #c5d8e7 !important;}
  .footer a {color: #7ee5ff !important;}
}
</style>
</head>
<body style="margin:0;padding:0;background-color:#f4f9fc;font-family:Arial,sans-serif">
<div style="display:none;visibility:hidden;max-height:0;overflow:hidden;opacity:0;mso-hide:all">Откройте условия подписки и подтвердите свой адрес.</div>
<table class="canvas" role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" bgcolor="#f4f9fc">
<tr><td align="center" style="padding:36px 14px">
<!--[if mso]><table role="presentation" cellpadding="0" cellspacing="0" border="0" width="600"><tr><td><![endif]-->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width:600px">
<tr><td align="center" style="padding:0 0 24px">
<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
<td style="padding-right:9px"><img src="{{ $site }}/assets/img/logo-mail.png" width="30" height="20" alt="Fiontech" style="display:block;border:0;color:#005b86;font-size:8px"></td>
<td class="copy" style="font:bold 24px/32px Arial,sans-serif;color:#11283c">Fiontech</td>
</tr></table>
</td></tr>
<tr><td class="card" bgcolor="#ffffff" align="center" style="padding:36px 24px;border:1px solid #c9dce6;border-radius:16px">
<h1 style="margin:0 0 20px;color:#11283c;font:bold 28px/1.25 Arial,sans-serif">Подтвердите подписку</h1>
<p class="copy" style="margin:0 0 14px;color:#11283c;font:16px/1.55 Arial,sans-serif">На сайте Fiontech запросили подписку на рекламные письма для этого адреса.</p>
<p class="copy" style="margin:0 0 24px;color:#11283c;font:16px/1.55 Arial,sans-serif">Чтобы ознакомиться с условиями и подтвердить подписку, перейдите на страницу по кнопке ниже.</p>
<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
<td align="center" bgcolor="#7ee5ff" style="border-radius:8px;mso-padding-alt:16px 12px">
<a href="{{ $url }}" style="display:block;padding:15px 12px;font:bold 16px/22px Arial,sans-serif;text-decoration:none;color:#081e36">Открыть условия подписки</a>
</td></tr></table>
<p class="note" style="margin:14px 0 0;color:#40596e;font:14px/1.5 Arial,sans-serif">Ссылка действует бессрочно. По ней можно проверить статус подписки.</p>
<p class="note" style="margin:24px 0 0;padding-top:20px;border-top:1px solid #c9dce6;color:#40596e;font:14px/1.5 Arial,sans-serif">Если вы не запрашивали подписку, просто проигнорируйте это письмо. Без вашего подтверждения рекламных писем не будет.</p>
</td></tr>
<tr><td class="footer" align="center" style="padding:24px 0 0;color:#40596e;font:14px/1.65 Arial,sans-serif">
© {{ $year }} Fiontech<br>
<a href="{{ $site }}/" style="color:#005b86">{{ parse_url($site, PHP_URL_HOST) }}</a><br>
<a href="mailto:{{ $email }}" style="color:#005b86">{{ $email }}</a>
</td></tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr></table>
</body>
</html>
