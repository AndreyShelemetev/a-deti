<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $e($heading) ?></title></head>
<body style="margin:0;padding:0;background:#f6f8fb;color:#243c53;font-family:Arial,Helvetica,sans-serif">
<div style="display:none;max-height:0;overflow:hidden"><?= $e($heading . ' — ' . $form) ?></div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f8fb"><tr><td align="center" style="padding:24px 12px">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#fff;border:1px solid #dfe6ed;border-radius:20px;overflow:hidden">
<tr><td style="padding:26px 28px;background:#004974;border-bottom:5px solid #ffcf27"><div style="font-size:29px;font-weight:bold;letter-spacing:1px;color:#fff">А-ТУР<span style="color:#ffcf27"> ●</span></div><div style="margin-top:8px;font-size:14px;color:#dbefff">Детский отдых с заботой о каждом</div></td></tr>
<tr><td style="padding:26px 28px 12px"><div style="font-size:12px;font-weight:bold;color:#5f778a;letter-spacing:1px">ЗАЯВКИ С САЙТА</div><h1 style="margin:10px 0;font-size:26px;line-height:1.25;color:#004974"><?= $e($heading) ?></h1><p style="margin:0 0 20px;font-size:14px;line-height:1.5;color:#64798c"><?= $e($form) ?> · <?= $e((string) parse_url($siteUrl, PHP_URL_HOST)) ?></p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed">
<?php foreach ($rows as [$label, $value]): ?><tr><td style="padding:13px 16px;border-bottom:1px solid #e6edf3;background:#f7fafc;overflow-wrap:anywhere;word-break:break-word"><div style="font-size:12px;color:#5b7286;margin-bottom:6px"><?= $e($label) ?></div><div style="font-size:16px;line-height:1.6;color:#243c53"><?= nl2br($e($value)) ?></div></td></tr><?php endforeach; ?>
</table></td></tr>
<tr><td style="padding:12px 28px 26px">
<?php if ($replyUrl !== ''): ?><table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 12px;width:100%"><tr><td align="center" bgcolor="#e94b0b" style="border-radius:12px"><a href="<?= $e($replyUrl) ?>" style="display:block;padding:15px 16px;font-size:16px;font-weight:bold;text-decoration:none;color:#fff">Ответить клиенту →</a></td></tr></table><?php endif; ?>
<?php if ($phoneHref !== ''): ?><p style="margin:0 0 16px;text-align:center"><a href="tel:<?= $e($phoneHref) ?>" style="font-size:16px;font-weight:bold;color:#004974">Позвонить: <?= $e($phone) ?></a></p><?php endif; ?>
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%"><tr><td align="center" bgcolor="#e7f1f9" style="border-radius:12px"><a href="<?= $e($requestUrl) ?>" style="display:block;padding:15px 12px;font-size:15px;font-weight:bold;text-decoration:none;color:#004974">Открыть и скопировать данные</a></td></tr></table>
<p style="margin:12px 0 0;font-size:12px;line-height:1.6;color:#64798c">Откроется защищённая карточка заявки. Нажмите «Скопировать данные», чтобы перенести их в письмо или сообщение.</p>
<p style="margin:20px 0 0;font-size:14px"><a href="<?= $e($crmUrl) ?>" style="color:#004974">Все заявки в CRM →</a></p>
</td></tr></table>
<p style="margin:18px 0 0;font-size:12px;line-height:1.6;color:#64798c">Это уведомление с сайта <a href="<?= $e($siteUrl) ?>" style="color:#004974"><?= $e((string) parse_url($siteUrl, PHP_URL_HOST)) ?></a></p>
</td></tr></table></body></html>
