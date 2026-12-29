---
name: update-mindmap
description: >-
  ctg_1 プロジェクトのコード変更後に docs/ctg1_mindmap.md と docs/ctg1_mindmap.html を
  最新のソースコード・行番号・関連 Blade リンクで自動再生成・検証するスキル。
  「マインドマップを更新」「mindmap を最新化」などの依頼や、新画面・新関数追加後に使用する。
---

# ctg_1 マインドマップ更新手順

## 実行コマンド

WSL（`/home/user/ctg_1`）で Artisan コマンドを実行して、`docs/ctg1_mindmap.md` と `docs/ctg1_mindmap.html` を最新のソースコードから自動再生成する。

```bash
./vendor/bin/sail artisan ctg:generate-mindmap
```

オプション:
- `--md-only`: `docs/ctg1_mindmap.md` のみ更新
- `--html-only`: `docs/ctg1_mindmap.html` のみ更新
- `--dir=<path>`: 別ディレクトリへ出力

## 検証チェック

再生成後、以下を確認する:

1. `docs/ctg1_mindmap.md` のリンク切れ・行番号超過がないこと
2. `docs/ctg1_mindmap.html` の JavaScript 構文エラーがなく、全ノードの `file` が実在すること
3. テストが通ること:

```bash
./vendor/bin/sail test tests/Feature/GenerateMindmapCommandTest.php
```
