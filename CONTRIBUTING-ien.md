# このフォークについて / About this fork

このリポジトリは、Friendica に絵文字リアクションとカスタム絵文字
対応を加えたフォークです。日本語コミュニティのためのフォーク
として整備しています。実際に試せるサーバーとして ien（いえのでぃか）があります。

This repository is a fork of Friendica adding emoji reactions
and custom emoji support, maintained with the Japanese community
in mind.

## Issue / PR の言語

- このフォークの Issue と PR は **日本語優先** です。日本語で
  書いていただけると助かります。
- 英語も受け入れます。読むのに少し時間がかかるだけです。
- 上流（friendica/friendica）へ提案するときは英語で出します。

Issues and pull requests on this fork are Japanese-first;
English is also welcome. Proposals to upstream are made in
English.

## ドキュメント

- 変更履歴: `CHANGELOG-ien.md`（コア側リポジトリ）
- 既知の問題（索引）: `doc-ien/KNOWN_ISSUES-ien.md`（コア側リポジトリ）
- 上流との切り替え: `doc-ien/RETURN-TO-UPSTREAM.md`（コア側リポジトリ）

## ブランチとタグ

- `ien/stable`: このフォークの統合ラインです。本番サーバー ien が
  使うのはこのブランチで、リポジトリのデフォルトブランチでも
  あります。このフォークを試す場合は、このブランチを使って
  ください。
- `ien/<機能名>`: 機能ごとの開発ブランチです（例:
  `ien/custom-emojis`、`ien/moderation-suite`）。検証が済んだ
  ものから `ien/stable` に取り込みます。
- トピックブランチは、取り込まれたら閉じます。次の作業は古い
  ブランチを使い回さず、`ien/stable` から切り直してください。
  別の経路で取り込まれて履歴がずれたブランチも同様です。
- `stable` / `develop`: 上流（friendica/friendica-addons）の
  鏡です。このフォークの変更は入れません。週次で自動的に
  上流へ追随します。
- `fix/<内容>`: 上流へ提案するための単発のブランチです。
- タグ: 本番に載せた状態には `ien-<版>.<連番>` のタグを打ちます
  （例: `ien-2026.08.1`）。バージョンの区切りはブランチではなく
  タグで管理します。
