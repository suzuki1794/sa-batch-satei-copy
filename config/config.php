<?php
// アプリケーションの設定
namespace Wm;

const SITE_NAME = 'STYLEACTバッチ査定';

// エンコード
const APP_ENC = 'UTF-8'; // PHPソース、HTTP入出力、DBのエンコードタイプ
const CLI_ENC = APP_ENC; // コンソールのエンコードタイプ

// コントローラ＆ビュー
const AUTO_TRAILING_SLASH = true; // URL末尾のスラッシュ有無を補完するか
const VIEW_USE_MULTI_PKG = false; // マルチパッケージを利用するか
const VIEW_USE_DEFAULT_PKG = true; // 指定パッケージにテンプレートが無い場合にデフォルトパッケージのテンプレートで代用するか
const VIEW_EXT = 'twig'; // テンプレートファイルの拡張子
const ERROR_VIEW_DIR = 'error/'; // 異常系テンプレートの設置パス (VIEW_PATHからの相対) (ファイル名は"{$status_code}.{VIEW_EXT}}"として設置)

// ↑ここまではフレームワーク用
// ↓ここからはアプリ独自
