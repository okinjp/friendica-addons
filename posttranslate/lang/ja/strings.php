<?php

// 日本語

if (!function_exists("string_plural_select_ja")) {
function string_plural_select_ja($n) {
	$n = intval($n);
	return intval(0);
}}

$a->strings['Translate'] = '翻訳';
$a->strings['Translating…'] = '翻訳中…';
$a->strings['Translation failed.'] = '翻訳に失敗しました。';
$a->strings['Retrying in the background…'] = '再試行を待機中…';
$a->strings['Check the result'] = '結果を確認';
$a->strings['The translation service did not answer. A retry is running in the background; please reload in a little while.'] = '翻訳サービスが応答しませんでした。裏で再試行しています。少し待ってから再読み込みしてください。';
$a->strings['Translated by LibreTranslate'] = 'LibreTranslateによる翻訳';
$a->strings['Hide translation'] = '翻訳を隠す';
$a->strings['Adds a "Translate" entry to post menus. The translation is provided by this node\'s LibreTranslate service; by default only public posts are translated.'] = '投稿メニューに「翻訳」を追加します。翻訳はこのノードのLibreTranslateサービスが行い、既定では公開投稿のみが翻訳されます。';
$a->strings['Show the Translate entry'] = '「翻訳」項目を表示する';
$a->strings['Translate into'] = '翻訳先の言語';
$a->strings['Language code (e.g. ja, en, de). Leave empty to use your account language.'] = '言語コード（例: ja、en、de）。空欄の場合はアカウントの言語を使います。';
$a->strings['Post Translate'] = 'Post Translate';
$a->strings['Save Settings'] = '設定を保存';
$a->strings['Clear translation cache'] = '翻訳キャッシュを消去';
$a->strings['LibreTranslate endpoint'] = 'LibreTranslateエンドポイント';
$a->strings['Base URL of the LibreTranslate instance, without a trailing slash. Leave empty to disable the feature.'] = 'LibreTranslateインスタンスのベースURL（末尾のスラッシュなし）。空欄にすると機能を無効化します。';
$a->strings['API key'] = 'APIキー';
$a->strings['API key of the LibreTranslate instance, if it uses one. Stored in the node configuration and never displayed; leave empty to keep the current key, enter "-" to remove it.'] = 'LibreTranslateインスタンスのAPIキー（使用している場合）。ノード設定に保存され、表示されることはありません。空欄で現在のキーを維持、「-」を入力すると削除します。';
$a->strings['An API key is currently set.'] = 'APIキーは設定済みです。';
$a->strings['No API key is currently set.'] = 'APIキーは設定されていません。';
$a->strings['Timeout (seconds)'] = 'タイムアウト（秒）';
$a->strings['How long to wait for LibreTranslate to answer.'] = 'LibreTranslateの応答を待つ時間です。';
$a->strings['Characters per request'] = '1リクエストあたりの文字数';
$a->strings['Longer posts are split into chunks of at most this many characters per LibreTranslate request. Must stay within the limit of the API key in use.'] = '長い投稿は、LibreTranslateへの1リクエストあたりこの文字数以下に分割されます。使用中のAPIキーの上限以内にしてください。';
$a->strings['Posts that may be translated'] = '翻訳できる投稿';
$a->strings['The post text is sent to the translation service.'] = '投稿の本文は翻訳サービスへ送信されます。';
$a->strings['Public and unlisted posts only'] = '公開・未掲載の投稿のみ';
$a->strings['Any post the requesting user may see'] = 'リクエストしたユーザーが見られる投稿すべて';
$a->strings['Cached translations: %d'] = 'キャッシュ済み翻訳数: %d';
$a->strings['No post selected.'] = '投稿が選択されていません。';
$a->strings['Post not found.'] = '投稿が見つかりません。';
$a->strings['Translation'] = '翻訳';
$a->strings['Back to the post'] = '投稿に戻る';
$a->strings['Translated by LibreTranslate (%s → %s).'] = 'LibreTranslateによる翻訳（%s → %s）。';
$a->strings['This post is already in your language (%s).'] = 'この投稿はすでにあなたの言語（%s）で書かれています。';
$a->strings['This post has no text to translate.'] = 'この投稿には翻訳できるテキストがありません。';
$a->strings['This post cannot be translated.'] = 'この投稿は翻訳できません。';
$a->strings['Translation is not configured on this node.'] = 'このノードでは翻訳が設定されていません。';
$a->strings['The translation service did not answer. Please try again later.'] = '翻訳サービスが応答しませんでした。しばらくしてからもう一度お試しください。';
$a->strings['Original'] = '原文';
