<?php

// 日本語

if (!function_exists("string_plural_select_ja")) {
function string_plural_select_ja($n) {
	$n = intval($n);
	return intval(0);
}}

$a->strings['Save Settings'] = '設定を保存';
$a->strings['Media proxy URL'] = 'メディアプロキシ URL';
$a->strings['Base URL of a Misskey-compatible media proxy, e.g. https://media.example.com/proxy. Must use https. Leave empty to disable the addon.'] = 'Misskey 互換メディアプロキシのベース URL（例: https://media.example.com/proxy）。https が必須です。空欄にするとアドオンは無効になります。';
$a->strings['Preview form'] = 'プレビューの形式';
$a->strings['Which proxy form timeline previews use. "Static" is the first frame at 498x422 (the Misskey thumbnail form). "Image" keeps animation and dimensions. "Hybrid" keeps animation only for animated images up to the size limit below and uses the static form for everything else.'] = 'タイムラインのプレビューに使うプロキシ形式です。「静止」は先頭フレームを 498x422 に収めた形（Misskey のサムネイル形式）、「全体」はアニメーションと寸法を保つ形、「ハイブリッド」は下の上限以下のアニメーション画像だけ動きを保ち、それ以外は静止形式にします。';
$a->strings['Hybrid (recommended)'] = 'ハイブリッド（推奨）';
$a->strings['Static thumbnails only'] = '静止サムネイルのみ';
$a->strings['Full image form only'] = '全体形式のみ';
$a->strings['Hybrid animation size limit (bytes)'] = 'ハイブリッドのアニメーション上限（バイト）';
$a->strings['In hybrid mode, animated images whose original is at most this many bytes keep their animation; larger ones become static thumbnails. 1048576 = 1 MiB.'] = 'ハイブリッドでは、原本がこのバイト数以下のアニメーション画像だけ動きを保ち、それより大きいものは静止サムネイルになります。1048576 = 1 MiB です。';
$a->strings['Also rewrite sensitive posts'] = 'センシティブな投稿も書き換える';
$a->strings['Off by default. A rewritten URL leaves a copy of the image in the proxy cache that deleting the post cannot recall.'] = '既定ではオフです。書き換えた URL は画像のコピーをプロキシのキャッシュに残し、投稿を削除しても取り消せません。';
$a->strings['Public posts only'] = '公開投稿のみ';
$a->strings['On by default. Turning this off also rewrites unlisted posts. Private (followers-only and direct) posts are never rewritten.'] = '既定ではオンです。オフにすると未収載の投稿も書き換えます。非公開（フォロワー限定・ダイレクト）の投稿は決して書き換えません。';
