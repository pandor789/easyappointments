<?php defined('BASEPATH') or exit('No direct script access allowed');
$accent = $cancel ? '#a33146' : '#1455c2';
$tint = $cancel ? '#fff1f3' : '#edf5ff';
?>
<!doctype html>
<html lang="<?= $fr?'fr':'en' ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $esc($subject) ?></title>
<style>
@media only screen and (max-width:520px) {
 .outer {padding:12px 6px!important}
 .main {padding:24px 18px!important}
 .heading {font-size:26px!important;line-height:32px!important}
 .slot {padding:18px 13px!important}
 .date {font-size:16px!important}
 .hour {font-size:21px!important;line-height:28px!important}
 .actions a {display:block!important;width:auto!important;text-align:center!important;padding:13px 10px!important}
 .tile {width:50px!important}
 .gap {width:12px!important}
}
</style>
</head>
<body style="margin:0;padding:0;background:#f1f6fc;font-family:Arial,Helvetica,sans-serif;color:#142e4c">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f6fc">
<tr><td class="outer" align="center" style="padding:34px 14px">
<!--[if mso]><table role="presentation" width="596"><tr><td><![endif]-->
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:596px;table-layout:fixed;border-radius:22px;border:1px solid #dfe9f4;background:#fff">
<tr><td class="main" align="left" style="padding:36px 40px;color:#142e4c;font:16px/1.55 Arial,Helvetica,sans-serif;overflow-wrap:anywhere;word-break:break-word">
<div style="color:<?= $accent ?>;font-size:12px;font-weight:bold;letter-spacing:1.6px;text-transform:uppercase"><?= $esc($brand) ?></div>
<h1 class="heading" style="margin:11px 0 22px;font-size:32px;line-height:39px;letter-spacing:-.7px;color:#102b4b"><?= $esc($title) ?></h1>
<p style="margin:0 0 22px;color:#354f69"><?= $esc($hello) ?><br><?= $esc($intro) ?></p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed;background:<?= $tint ?>;border-radius:16px">
<tr><td class="slot" style="padding:23px 24px">
<?php if ($previous): ?><div style="font:bold 13px/18px Arial,Helvetica,sans-serif;letter-spacing:1.2px;text-transform:uppercase;color:#1455c2;margin-bottom:12px"><?= $esc($changeLabel) ?></div><?php endif ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed">
<tr><td class="tile" width="64" valign="middle" style="width:64px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
<tr><td align="center" bgcolor="<?= $accent ?>" style="border-radius:10px 10px 0 0;padding:4px 0;font:bold 12px/16px Arial;color:#fff;letter-spacing:1px"><?= $abbr ?></td></tr>
<tr><td align="center" bgcolor="#ffffff" style="border-radius:0 0 10px 10px;padding:4px 0;font:bold 26px/34px Arial;color:#132e4c"><?= $start->format('j') ?></td></tr>
</table>
</td><td class="gap" width="20" style="width:20px"></td>
<td valign="middle" style="font-family:Arial,Helvetica,sans-serif;color:#102b4b">
<div class="date" style="font-size:18px;line-height:24px;font-weight:bold"><?= $esc($day) ?></div>
<div class="hour" style="margin:3px 0;color:<?= $accent ?>;font-size:25px;line-height:31px;font-weight:bold"><?= $esc($clock) ?></div>
<div style="font-size:14px;line-height:20px;color:#405b73"><?= $esc($zoneLabel) ?></div>
</td></tr></table>
<div style="margin-top:19px;border-top:1px solid #ccdaea;padding-top:16px">
<div style="font-size:19px;font-weight:bold;line-height:26px"><?= $esc($serviceTitle) ?></div>
<?php if ($with): ?><div style="font-size:16px;color:#243f5b"><?= $esc($with) ?></div><?php endif ?>
<div style="font-size:14px;color:#415e7a;margin-top:3px"><?= $esc($meta) ?></div>
</div></td></tr></table>
<?php if ($previous): ?>
<div style="margin-top:16px;color:#52677e;font-size:15px;line-height:22px">
<strong><?= $esc($oldLabel) ?></strong><br>
<del style="text-decoration:line-through"><?= $esc($previous) ?></del>
</div>
<?php endif ?>
<?php foreach ($actions as $i=>[$label,$url]): ?>
<div class="actions" style="text-align:center;margin-top:<?= $i?10:22 ?>px">
<a href="<?= $esc($url) ?>" style="font:bold 16px/22px Arial,Helvetica,sans-serif;color:<?= $i?'#1455c2':'#fff' ?>;background:<?= $i?'#fff':'#1557ca' ?>;border:1px solid <?= $i?'#a6c1ec':'#1557ca' ?>;border-radius:12px;display:inline-block;box-sizing:border-box;max-width:100%;width:340px;padding:13px 15px;text-decoration:none;mso-padding-alt:12px"><?= $esc($label) ?></a>
</div>
<?php endforeach ?>
<?php if ($details): ?>
<div style="padding-top:6px">
<?php foreach ($details as [$label,$value]): ?>
<div style="margin-top:14px;color:#4a627c;font-size:14px;font-weight:bold"><?= $esc($label) ?></div>
<div style="font-size:16px;line-height:23px;color:#193857"><?= nl2br($esc($value),false) ?></div>
<?php endforeach ?>
</div>
<?php endif ?>
<div style="margin-top:26px;border-top:1px solid #e1eaf4;padding-top:18px;font-size:13px;line-height:20px;color:#526b84">
<?php if ($notice): ?><div><?= $esc($notice) ?></div><?php endif ?>
<?php if ($website): ?><a href="<?= $esc($website) ?>" style="color:#1455c2;text-decoration:underline"><?= $esc($t('Visiter le site','Visit website')) ?></a><?php endif ?>
<?php if ($closing): ?><div style="font-size:14px;line-height:21px;margin-top:14px;font-style:italic"><?= $esc($closing) ?></div><?php endif ?>
</div>
</td></tr></table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr></table>
</body></html>
